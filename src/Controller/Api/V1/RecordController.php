<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Exception\PowerDnsException;
use App\Exception\RecordDuplicateException;
use App\Exception\RecordValidationException;
use App\Security\Voter\ZoneVoter;
use App\Service\Dns\IdnNormalizer;
use App\Service\RecordService;
use App\Service\ZoneService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST v1 records endpoint, nested under a zone:
 * `/api/v1/zones/{zoneId}/records` list/show/create/update/delete. The `{zoneId}`
 * is an opaque public id resolved to a zone the caller may access ({@see ZoneVoter},
 * read for GET, edit for writes); a miss returns 404. Record content is exchanged
 * in a flat API shape (`content` plus type-specific fields like `priority`,
 * `port`, `tag`) and translated to {@see RecordService}'s internal fields by
 * `apiPayloadToFields()`. Scopes: `records.read` / `records.write`. The
 * response/scope contract lives in {@see AbstractApiController}.
 *
 * @see RecordService record validation, build, and PowerDNS persistence
 * @see ZoneVoter per-zone ownership check
 */
#[Route('/api/v1/zones/{zoneId}/records', requirements: ['zoneId' => '[a-zA-Z0-9]+'])]
class RecordController extends AbstractApiController
{
    public function __construct(
        private ZoneService $zoneService,
        private RecordService $recordService,
    ) {
    }

    /**
     * List a zone's records (scope `records.read`), optionally filtered by `type`,
     * `name`, or `search` (name/content substring) query params. `name` matches a
     * short name exactly or as a substring, `@` for the apex, and an FQDN only as
     * a whole name, all ignoring case. Each item carries the stored ACE `name`
     * and its Unicode `unicode_name`.
     */
    #[Route('', name: 'api_record_list', methods: ['GET'])]
    public function list(Request $request, string $zoneId): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'records.read')) {
            return $denied;
        }

        $resolvedId = $this->resolveZoneIdParam($zoneId);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->resolveZone($resolvedId);
        if ($zone instanceof JsonResponse) {
            return $zone;
        }

        $pdnsName = $zone['domain_name'] . '.';

        try {
            $records = $this->recordService->getRecordsForZone($pdnsName);
        } catch (PowerDnsException $e) {
            return $this->error('server_error', 'Failed to load records.', 500);
        }

        // Apply filters
        $typeFilter = $request->query->get('type');
        $nameFilter = $request->query->get('name');
        $searchFilter = $request->query->get('search');

        if ($typeFilter !== null) {
            $records = array_filter($records, fn(array $r): bool => strcasecmp($r['type'], $typeFilter) === 0);
        }
        if ($nameFilter !== null) {
            // Match the name as the response presents it (the short name, `@` at
            // the apex) as well as the FQDN. Filtering on the FQDN alone made
            // `?name=@` match nothing, so a client could not address apex records
            // at all – which is how OctoDNS looks up what it is about to replace.
            //
            // The FQDN is matched only as a whole: substring-matching it meant
            // any needle that happens to occur in the zone name selected every
            // record in the zone (`?name=ns` under `example.com`), which is the
            // opposite of filtering. Substring matching stays on the short name,
            // where the caller is naming a label rather than a zone.
            //
            // Names compare case-insensitively (RFC 4343): records are stored in
            // lower case, so `?name=_acme-challenge.WWW` must still find
            // `_acme-challenge.www`.
            $needle = mb_strtolower($this->normalizeRecordName($nameFilter));
            $substring = mb_strtolower($nameFilter);
            $fqdnNeedle = rtrim(mb_strtolower(trim($nameFilter)), '.');
            $records = array_filter($records, function (array $r) use ($needle, $substring, $fqdnNeedle): bool {
                $shortName = mb_strtolower($r['short_name'] ?? $r['name']);

                return $shortName === $needle
                    || str_contains($shortName, $substring)
                    || rtrim(mb_strtolower($r['name']), '.') === $fqdnNeedle;
            });
        }
        if ($searchFilter !== null) {
            $search = mb_strtolower($searchFilter);
            $records = array_filter($records, fn(array $r): bool => str_contains(mb_strtolower($r['name']), $search) || str_contains(mb_strtolower($r['content']), $search));
        }

        $records = array_values($records);
        $formatted = array_map(fn(array $r): array => $this->formatRecord($r, $zone['domain_name']), $records);

        return $this->success($formatted);
    }

    /**
     * Single record by its content-derived id (scope `records.read`); 404 if absent.
     */
    #[Route('/{recordId}', name: 'api_record_show', methods: ['GET'])]
    public function show(Request $request, string $zoneId, string $recordId): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'records.read')) {
            return $denied;
        }

        $resolvedId = $this->resolveZoneIdParam($zoneId);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->resolveZone($resolvedId);
        if ($zone instanceof JsonResponse) {
            return $zone;
        }

        $pdnsName = $zone['domain_name'] . '.';

        try {
            $record = $this->recordService->getRecordById($pdnsName, $recordId);
        } catch (PowerDnsException $e) {
            return $this->error('server_error', 'Failed to load record.', 500);
        }

        if ($record === null) {
            return $this->notFound('Record not found.');
        }

        return $this->success($this->formatRecord($record, $zone['domain_name']));
    }

    /**
     * Create a record (scope `records.write`). Payload: `type`, `name` (`@` or an
     * empty string for the apex), `ttl`, `content` and any type-specific fields.
     * The record quota is enforced here too; managing `NS` records
     * requires an admin key. Validation failures return a 400 `validation_error`
     * with English messages; a value the rrset already holds returns 409
     * `conflict`. The response carries the stored record, whose id reflects the
     * content as the backend normalised it.
     */
    #[Route('', name: 'api_record_create', methods: ['POST'])]
    public function create(Request $request, string $zoneId): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'records.write')) {
            return $denied;
        }

        $resolvedId = $this->resolveZoneIdParam($zoneId);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->resolveZoneForEdit($resolvedId);
        if ($zone instanceof JsonResponse) {
            return $zone;
        }

        $payload = $this->getJsonPayload($request);
        $pdnsName = $zone['domain_name'] . '.';

        $type = strtoupper(trim($payload['type'] ?? ''));
        $name = $this->normalizeRecordName($payload['name'] ?? '@');
        // Absent TTL stays absent: RecordService then keeps the TTL the rrset
        // already has instead of retiming every value at that name.
        $ttl = isset($payload['ttl']) ? (int) $payload['ttl'] : null;

        // Build content from API format
        $fields = $this->apiPayloadToFields($type, $payload);

        $canManageNs = $this->isGranted('ROLE_ADMIN');

        $errors = $this->recordService->validateRecord($type, $name, $ttl, $fields, $pdnsName, $canManageNs);
        if ($errors !== []) {
            return $this->validationError($this->englishErrors($errors));
        }

        $content = $this->recordService->buildContent($type, $fields);

        try {
            // Pass the user id so the record quota is enforced on the API path too.
            $this->recordService->createRecord($pdnsName, $type, $name, $ttl, $content, $this->apiUser()->getId(), $canManageNs);
        } catch (RecordValidationException $e) {
            return $this->validationError($this->englishErrors($e->getErrors()));
        } catch (RecordDuplicateException $e) {
            return $this->conflict('Record already exists.');
        } catch (PowerDnsException $e) {
            return $this->recordBackendError($e, 'Failed to create record.');
        }

        $fqdn = $this->recordService->buildFqdn($name, $pdnsName);
        $record = $this->recordService->findStoredRecord($pdnsName, $fqdn, $type, $content);

        return $this->created($record !== null
            ? $this->formatRecord($record, $zone['domain_name'])
            : ['id' => $this->recordService->computeRecordId($fqdn, $type, $content)]);
    }

    /**
     * Update a record (scope `records.write`). Each field falls back to the
     * existing record when omitted. Because the id is content-derived, a
     * successful edit returns the record under its new id, resolved from the
     * stored value rather than from the submitted content.
     */
    #[Route('/{recordId}', name: 'api_record_update', methods: ['PUT'])]
    public function update(Request $request, string $zoneId, string $recordId): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'records.write')) {
            return $denied;
        }

        $resolvedId = $this->resolveZoneIdParam($zoneId);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->resolveZoneForEdit($resolvedId);
        if ($zone instanceof JsonResponse) {
            return $zone;
        }

        $pdnsName = $zone['domain_name'] . '.';

        $existing = $this->recordService->getRecordById($pdnsName, $recordId);
        if ($existing === null) {
            return $this->notFound('Record not found.');
        }

        $payload = $this->getJsonPayload($request);

        $type = strtoupper(trim($payload['type'] ?? $existing['type']));
        $name = $this->normalizeRecordName($payload['name'] ?? $existing['short_name']);
        $ttl = (int) ($payload['ttl'] ?? $existing['ttl']);

        $fields = $this->apiPayloadToFields($type, $payload, $existing['fields']);

        $canManageNs = $this->isGranted('ROLE_ADMIN');

        $errors = $this->recordService->validateRecord($type, $name, $ttl, $fields, $pdnsName, $canManageNs);
        if ($errors !== []) {
            return $this->validationError($this->englishErrors($errors));
        }

        $content = $this->recordService->buildContent($type, $fields);

        try {
            $this->recordService->updateRecord($pdnsName, $recordId, $name, $type, $ttl, $content, $canManageNs);
        } catch (RecordValidationException $e) {
            return $this->validationError($this->englishErrors($e->getErrors()));
        } catch (PowerDnsException $e) {
            return $this->recordBackendError($e, 'Failed to update record.');
        }

        $fqdn = $this->recordService->buildFqdn($name, $pdnsName);
        $record = $this->recordService->findStoredRecord($pdnsName, $fqdn, $type, $content);

        return $this->success($record !== null
            ? $this->formatRecord($record, $zone['domain_name'])
            : ['id' => $this->recordService->computeRecordId($fqdn, $type, $content)]);
    }

    /**
     * Delete a record (scope `records.write`); 204 on success, 404 if absent.
     * Deleting an `NS` record requires an admin key (a 400 `validation_error`
     * otherwise).
     */
    #[Route('/{recordId}', name: 'api_record_delete', methods: ['DELETE'])]
    public function delete(Request $request, string $zoneId, string $recordId): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'records.write')) {
            return $denied;
        }

        $resolvedId = $this->resolveZoneIdParam($zoneId);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->resolveZoneForEdit($resolvedId);
        if ($zone instanceof JsonResponse) {
            return $zone;
        }

        $pdnsName = $zone['domain_name'] . '.';

        $existing = $this->recordService->getRecordById($pdnsName, $recordId);
        if ($existing === null) {
            return $this->notFound('Record not found.');
        }

        try {
            $this->recordService->deleteRecord($pdnsName, $recordId, $this->isGranted('ROLE_ADMIN'));
        } catch (RecordValidationException $e) {
            return $this->validationError($this->englishErrors($e->getErrors()));
        } catch (PowerDnsException $e) {
            return $this->error('server_error', 'Failed to delete record.', 500);
        }

        return $this->noContent();
    }

    /**
     * Resolve a zone's numeric ID from a public ID or a numeric ID.
     */
    private function resolveZoneIdParam(string $zoneId): ?int
    {
        return $this->resolveEntityId('zone', $zoneId);
    }

    /**
     * Normalize an incoming record name to the panel's apex marker. Zone-file
     * tooling addresses the apex as `@`, while DNS-as-Code tooling (OctoDNS,
     * among others) uses the empty string; both are accepted here so the same
     * payload works from either ecosystem.
     */
    private function normalizeRecordName(mixed $name): string
    {
        $name = trim((string) $name);

        return $name === '' ? '@' : $name;
    }

    /**
     * Turn a nameserver-backend failure into the right class of error. A 4xx from
     * the backend means it refused the record we assembled from the caller's
     * payload – rdata it cannot parse, for instance – so it is the caller's
     * request that is wrong, not the server: it answers 400 `validation_error`
     * carrying the backend's own reason. Anything else (5xx, transport failure)
     * stays a 500 `server_error` with the generic message.
     *
     * Before this split, a CAA value with spaces or a TLSA digest that is not hex
     * came back as `server_error`, which tells a client to retry a request that
     * can never succeed.
     */
    private function recordBackendError(PowerDnsException $e, string $fallbackMessage): JsonResponse
    {
        $status = $e->getStatusCode();

        if ($status < 400 || $status >= 500) {
            return $this->error('server_error', $fallbackMessage, 500);
        }

        $reason = trim($e->getPdnsError());

        return $this->validationError([
            'content' => [$reason !== '' ? $reason : 'The nameserver rejected this record.'],
        ]);
    }

    /**
     * @return array<string, mixed>|JsonResponse Zone array on success, JsonResponse on failure
     */
    private function resolveZone(int $zoneId): array|JsonResponse
    {
        $zone = $this->zoneService->getZoneById($zoneId);

        if ($zone === null || !$this->isGranted(ZoneVoter::ACCESS, $zone)) {
            return $this->notFound('Zone not found.');
        }

        return $zone;
    }

    /**
     * @return array<string, mixed>|JsonResponse Zone array on success, JsonResponse on failure
     */
    private function resolveZoneForEdit(int $zoneId): array|JsonResponse
    {
        $zone = $this->zoneService->getZoneById($zoneId);

        if ($zone === null || !$this->isGranted(ZoneVoter::EDIT, $zone)) {
            return $this->notFound('Zone not found.');
        }

        return $zone;
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private function formatRecord(array $record, string $zoneName): array
    {
        $name = $record['short_name'] ?? $record['name'];

        return [
            'id' => $record['id'],
            'name' => $name,
            // Labels are stored in ACE, like zone names, so an internationalized
            // record reads as `xn--80a1acny` to every client. Zones have carried
            // their `unicode_name` since IDN support shipped; records now do too,
            // so a client has something to display.
            'unicode_name' => IdnNormalizer::toUnicode($name),
            'type' => $record['type'],
            'content' => $record['content'],
            'ttl' => $record['ttl'],
            'disabled' => $record['disabled'] ?? false,
            'fields' => $record['fields'] ?? [],
        ];
    }

    /**
     * Convert API JSON payload to internal fields format used by RecordService.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $defaults
     *
     * @return array<string, mixed>
     */
    private function apiPayloadToFields(string $type, array $payload, array $defaults = []): array
    {
        return match ($type) {
            'A', 'AAAA' => [
                'address' => $payload['content'] ?? $defaults['address'] ?? '',
            ],
            'CNAME', 'NS', 'PTR', 'ALIAS', 'DNAME' => [
                'hostname' => $payload['content'] ?? $defaults['hostname'] ?? '',
            ],
            'MX' => [
                'priority' => $payload['priority'] ?? $defaults['priority'] ?? 10,
                'host' => $payload['content'] ?? $defaults['host'] ?? '',
            ],
            'SRV' => [
                'priority' => $payload['priority'] ?? $defaults['priority'] ?? 0,
                'weight' => $payload['weight'] ?? $defaults['weight'] ?? 0,
                'port' => $payload['port'] ?? $defaults['port'] ?? 0,
                'target' => $payload['content'] ?? $defaults['target'] ?? '',
            ],
            'CAA' => [
                'flags' => $payload['flags'] ?? $defaults['flags'] ?? 0,
                'tag' => $payload['tag'] ?? $defaults['tag'] ?? 'issue',
                'value' => $payload['content'] ?? $defaults['value'] ?? '',
            ],
            'TXT' => [
                'value' => $payload['content'] ?? $defaults['value'] ?? '',
            ],
            'DS' => [
                'keytag' => $payload['keytag'] ?? $defaults['keytag'] ?? 0,
                'algorithm' => $payload['algorithm'] ?? $defaults['algorithm'] ?? 0,
                'digest_type' => $payload['digest_type'] ?? $defaults['digest_type'] ?? 0,
                'digest' => $payload['content'] ?? $defaults['digest'] ?? '',
            ],
            'TLSA' => [
                'usage' => $payload['usage'] ?? $defaults['usage'] ?? 0,
                'selector' => $payload['selector'] ?? $defaults['selector'] ?? 0,
                'matching_type' => $payload['matching_type'] ?? $defaults['matching_type'] ?? 0,
                'certificate' => $payload['content'] ?? $defaults['certificate'] ?? '',
            ],
            default => [
                'content' => $payload['content'] ?? $defaults['content'] ?? '',
            ],
        };
    }
}
