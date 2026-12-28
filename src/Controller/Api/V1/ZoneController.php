<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Exception\DomainConflictException;
use App\Exception\NsGroupUnavailableException;
use App\Exception\FeatureNotAvailableException;
use App\Exception\PowerDnsException;
use App\Exception\ZoneAlreadyExistsException;
use App\Exception\ZoneExistsOnServerException;
use App\Security\Voter\ZoneVoter;
use App\Service\Dns\IdnNormalizer;
use App\Service\NsGroupService;
use App\Service\PowerDnsClient;
use App\Service\RecordService;
use App\Service\ZoneService;
use App\Validator\DomainNameValidator;
use App\Validator\ValidationHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST v1 zones endpoint: `/api/v1/zones` list/show/create/update/delete plus
 * `/{id}/export`. Delegates to {@see ZoneService} for zone lifecycle and
 * {@see RecordService} for the record counts/SOA/nameservers folded into the
 * detail view. Scopes: `zones.read` for reads, `zones.write` for create/delete.
 * Per-zone authorization is enforced with {@see ZoneVoter} (a non-owner gets a
 * 404, not a 403, so foreign ids are not confirmed). The response/scope contract
 * lives in {@see AbstractApiController}.
 *
 * @see ZoneService zone create/list/delete
 * @see ZoneVoter per-zone ownership check
 */
#[Route('/api/v1/zones')]
class ZoneController extends AbstractApiController
{
    public function __construct(
        private ZoneService $zoneService,
        private RecordService $recordService,
        private PowerDnsClient $powerDnsClient,
        private NsGroupService $nsGroupService,
        private LoggerInterface $logger,
        private RateLimiterFactory $zoneNsGroupLimiter,
    ) {
    }

    /**
     * Paginated zone list (scope `zones.read`). Reads `page` / `per_page` /
     * `search`; an admin key sees all zones, a regular key only the caller's.
     * Each item carries a `records_count`, a canonical ACE `name`, and its
     * Unicode `unicode_name`.
     */
    #[Route('', name: 'api_zone_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'zones.read')) {
            return $denied;
        }

        $user = $this->apiUser();
        [$page, $perPage] = $this->paginationParams($request);
        $search = $request->query->get('search');

        if ($this->isGranted('ROLE_ADMIN')) {
            $result = $this->zoneService->getAllZones($page, $perPage, $search);
        } else {
            $result = $this->zoneService->getZonesForUser($user->getId(), $page, $perPage, $search);
        }

        $zones = array_map(fn(array $z): array => $this->formatZoneWithRecordsCount($z), $result['zones']);

        return $this->successList($zones, [
            'total' => $result['total'],
            'page' => $result['page'],
            'per_page' => $result['per_page'],
            'last_page' => $result['total_pages'],
        ]);
    }

    /**
     * Zone detail by public id (scope `zones.read`): base fields plus parsed SOA,
     * nameservers, and `records_count`. Unknown id or a zone the caller cannot
     * access both return 404.
     */
    #[Route('/{id}', name: 'api_zone_show', methods: ['GET'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function show(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'zones.read')) {
            return $denied;
        }

        $resolvedId = $this->resolveEntityId('zone', $id);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->zoneService->getZoneById($resolvedId);

        if ($zone === null || !$this->isGranted(ZoneVoter::ACCESS, $zone)) {
            return $this->notFound('Zone not found.');
        }

        $data = $this->formatZoneDetail($zone);

        return $this->success($data);
    }

    /**
     * Create a master or slave zone (scope `zones.write`). Payload: `name`
     * (required, validated with {@see DomainNameValidator}), `type`
     * (`master`/`slave`), `master_ip` (required for slave, and must be a public
     * address – private/reserved ranges are refused), and `ns_group` (the
     * group's public slug only – raw numeric ids are rejected). An unknown slug
     * and a slug that exists but is not available to this account are both 400
     * `validation_error` responses with an `ns_group` key; omitting `ns_group`
     * uses the account's first available group. A slave zone additionally
     * requires the `slave_zones` feature (admins exempt) and is otherwise
     * refused with 403 `forbidden`. An
     * internationalized (national) `name` may be sent in Unicode – it is stored
     * canonically as ACE (punycode), and the response echoes the ACE `name`
     * plus its Unicode form as `unicode_name`. Duplicate names return 409; a
     * PowerDNS sync failure returns a 500 `server_error`.
     */
    #[Route('', name: 'api_zone_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'zones.write')) {
            return $denied;
        }

        $payload = $this->getJsonPayload($request);
        $name = trim($payload['name'] ?? '');
        $type = $payload['type'] ?? 'master';
        $masterIp = trim($payload['master_ip'] ?? '');

        // Nameserver groups are referenced by their public slug only; raw numeric
        // ns_group_id is never accepted over the API.
        $nsGroupId = null;
        $nsGroupSlug = trim((string) ($payload['ns_group'] ?? ''));
        if ($nsGroupSlug !== '') {
            $group = $this->nsGroupService->getGroupBySlug($nsGroupSlug);
            if ($group === null) {
                return $this->validationError(['ns_group' => ['Unknown nameserver group.']]);
            }
            $nsGroupId = (int) $group['id'];
        }

        if ($name === '') {
            return $this->validationError(['name' => ['Domain name is required.']]);
        }

        // Validate the value that ZoneService::create() will actually persist (a trailing
        // dot is stripped there). The web path validates via DomainNameValidator; the API
        // path previously did not, so syntactically invalid names reached PowerDNS sync.
        if (!DomainNameValidator::isValid(rtrim($name, '.'))) {
            return $this->validationError(['name' => ['Domain name is not a valid domain name.']]);
        }

        // Private/reserved ranges are refused, exactly as on the panel form: the
        // master IP becomes an AXFR target for our nameservers. This
        // path had a bare FILTER_VALIDATE_IP and re-opened that hole for API
        // clients.
        if ($type === 'slave' && ($masterIp === '' || !ValidationHelper::isPublicIpAddress($masterIp))) {
            return $this->validationError(['master_ip' => ['A valid public master IP address is required for slave zones.']]);
        }

        try {
            if ($type === 'slave') {
                $id = $this->zoneService->createSlaveZone($this->apiUser(), $name, $masterIp, $nsGroupId);
            } else {
                $id = $this->zoneService->create($this->apiUser(), $name, $nsGroupId);
            }
        } catch (FeatureNotAvailableException) {
            // Secondary DNS is an optional feature; the key and its scopes are fine,
            // so this is an authorization refusal, not a validation error.
            return $this->forbidden('Secondary (slave) DNS is not enabled for this account.');
        } catch (ZoneAlreadyExistsException) {
            return $this->conflict('Zone "' . $name . '" already exists.');
        } catch (DomainConflictException) {
            return $this->conflict('Zone "' . $name . '" overlaps an existing zone.');
        } catch (ZoneExistsOnServerException $e) {
            return $this->conflict('Zone "' . $name . '" already exists on DNS server "' . $e->getServerHostname() . '".');
        } catch (NsGroupUnavailableException) {
            // The slug resolved, but the group is not one this account may use.
            // Kept distinct from "Unknown nameserver group." above, which is the
            // no-such-slug case; GET /api/v1/ns-groups already tells the same
            // key which groups it can pick, so this leaks nothing new.
            return $this->validationError(['ns_group' => ['Nameserver group is not available for this account.']]);
        } catch (PowerDnsException $e) {
            $this->logger->error('Failed to create zone: {error}', ['error' => $e->getMessage(), 'zone' => $name]);

            return $this->error('server_error', 'An internal error occurred', 500);
        }

        $zone = $this->zoneService->getZoneById($id);

        return $this->created($this->formatZone($zone ?? []));
    }

    /**
     * Move a zone into another nameserver group (scope `zones.write`,
     * {@see ZoneVoter::EDIT}). Payload: `ns_group`, the group's public slug only –
     * raw numeric ids are never accepted here, matching create. An unknown slug,
     * a slug the account may not use, and a payload with no recognised field are
     * all 400 `validation_error` responses with an `ns_group` key
     * ({@see AbstractApiController::validationError()} answers **400**, not 422).
     * Unknown or inaccessible id 404s. Responds with the same detail payload as
     * `show()`, so a client can read the new group straight back.
     *
     * The **first PATCH on this surface**: `ns_group` is the only mutable field,
     * and a PUT would imply replace semantics for a whole zone. Throttled per
     * zone by the same limiter as the panel action - the abuse vector is
     * identical, and `ApiRateLimitSubscriber` only enforces the generic per-user
     * minute window.
     *
     * Availability is resolved against the zone's **owner** inside
     * {@see ZoneService::changeNsGroup()}, so an admin key cannot park a
     * customer's zone in a group that customer is not entitled to.
     */
    #[Route('/{id}', name: 'api_zone_update', methods: ['PATCH'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function update(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'zones.write')) {
            return $denied;
        }

        $resolvedId = $this->resolveEntityId('zone', $id);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->zoneService->getZoneById($resolvedId);

        if ($zone === null || !$this->isGranted(ZoneVoter::EDIT, $zone)) {
            return $this->notFound('Zone not found.');
        }

        $payload = $this->getJsonPayload($request);
        $nsGroupSlug = trim((string) ($payload['ns_group'] ?? ''));

        if ($nsGroupSlug === '') {
            return $this->validationError(['ns_group' => ['No supported fields to update.']]);
        }

        $group = $this->nsGroupService->getGroupBySlug($nsGroupSlug);
        if ($group === null) {
            return $this->validationError(['ns_group' => ['Unknown nameserver group.']]);
        }

        if (!$this->zoneNsGroupLimiter->create('zone_ns_group_' . $resolvedId)->consume()->isAccepted()) {
            return $this->error('rate_limit_exceeded', 'Too many NS group changes for this zone.', 429);
        }

        try {
            $this->zoneService->changeNsGroup($resolvedId, (int) $group['id'], $this->apiUser());
        } catch (NsGroupUnavailableException) {
            // Absent from ExceptionSubscriber's map, whose default arm is a 500,
            // so the explicit catch is what keeps this a validation error.
            return $this->validationError(['ns_group' => ['Nameserver group is not available for this account.']]);
        } catch (\InvalidArgumentException $e) {
            return $this->validationError(['ns_group' => [$e->getMessage()]]);
        } catch (PowerDnsException | \RuntimeException $e) {
            $this->logger->error('Failed to change a zone NS group: {error}', ['error' => $e->getMessage(), 'zone_id' => $resolvedId]);

            return $this->error('server_error', 'An internal error occurred', 500);
        }

        $updated = $this->zoneService->getZoneById($resolvedId);

        return $this->success($this->formatZoneDetail($updated ?? $zone));
    }

    /**
     * Delete a zone (scope `zones.write`, {@see ZoneVoter::EDIT}). 204 on success;""
     * unknown/inaccessible id 404s; a PowerDNS failure returns a 500 `server_error`.
     */
    #[Route('/{id}', name: 'api_zone_delete', methods: ['DELETE'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function delete(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'zones.write')) {
            return $denied;
        }

        $resolvedId = $this->resolveEntityId('zone', $id);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->zoneService->getZoneById($resolvedId);

        if ($zone === null || !$this->isGranted(ZoneVoter::EDIT, $zone)) {
            return $this->notFound('Zone not found.');
        }

        try {
            $this->zoneService->delete($resolvedId);
        } catch (PowerDnsException $e) {
            $this->logger->error('Failed to delete zone: {error}', ['error' => $e->getMessage(), 'zone_id' => $resolvedId]);

            return $this->error('server_error', 'An internal error occurred', 500);
        }

        return $this->noContent();
    }

    /**
     * Export a zone (scope `zones.read`). `format=json` returns a structured
     * record list; any other value returns the BIND-format text from PowerDNS.
     */
    #[Route('/{id}/export', name: 'api_zone_export', methods: ['GET'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function export(Request $request, string $id): JsonResponse
    {
        if ($denied = $this->requirePermission($request, 'zones.read')) {
            return $denied;
        }

        $resolvedId = $this->resolveEntityId('zone', $id);
        if ($resolvedId === null) {
            return $this->notFound('Zone not found.');
        }

        $zone = $this->zoneService->getZoneById($resolvedId);

        if ($zone === null || !$this->isGranted(ZoneVoter::ACCESS, $zone)) {
            return $this->notFound('Zone not found.');
        }

        $pdnsName = $zone['domain_name'] . '.';

        try {
            $bindExport = $this->powerDnsClient->exportZone($pdnsName);
        } catch (PowerDnsException $e) {
            $this->logger->error('Failed to export zone: {error}', ['error' => $e->getMessage(), 'zone_id' => $resolvedId]);

            return $this->error('server_error', 'An internal error occurred', 500);
        }

        $format = $request->query->get('format', 'bind');

        if ($format === 'json') {
            $records = $this->recordService->getRecordsForZone($pdnsName);

            return $this->success([
                'zone' => $zone['domain_name'],
                'records' => array_map(fn(array $r): array => [
                    'name' => $r['short_name'],
                    'type' => $r['type'],
                    'content' => $r['content'],
                    'ttl' => $r['ttl'],
                ], $records),
            ]);
        }

        return $this->success($bindExport);
    }

    /**
     * @param array<string, mixed> $zone
     *
     * @return array<string, mixed> the zone resource: `name` is the canonical
     *         ACE (punycode) domain – the stable, DNS-valid identifier that
     *         create accepts and lookups key on – and `unicode_name` is the
     *         same name in its human/national-script form for display (equal to
     *         `name` for ASCII domains)
     */
    private function formatZone(array $zone): array
    {
        $id = (int) ($zone['id'] ?? 0);
        $name = (string) ($zone['domain_name'] ?? '');

        return [
            'id' => $id > 0 ? $this->encodePublicId('zone', $id) : null,
            'name' => $name,
            'unicode_name' => IdnNormalizer::toUnicode($name),
            'type' => $zone['type'] ?? 'master',
            'status' => $zone['status'] ?? 'active',
            'ns_group' => $zone['ns_group_name'] ?? null,
            'created_at' => $zone['created_at'] ?? null,
            'updated_at' => $zone['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $zone
     *
     * @return array<string, mixed>
     */
    private function formatZoneWithRecordsCount(array $zone): array
    {
        $data = $this->formatZone($zone);

        $pdnsName = ($zone['domain_name'] ?? '') . '.';
        try {
            $records = $this->recordService->getRecordsForZone($pdnsName);
            $data['records_count'] = count($records);
        } catch (PowerDnsException) {
            $data['records_count'] = 0;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $zone
     *
     * @return array<string, mixed>
     */
    private function formatZoneDetail(array $zone): array
    {
        $base = $this->formatZone($zone);

        $pdnsName = $zone['domain_name'] . '.';
        $records = [];
        $nameservers = [];
        $soa = null;

        try {
            $allRecords = $this->recordService->getRecordsForZone($pdnsName);
            $base['records_count'] = count($allRecords);

            foreach ($allRecords as $record) {
                if ($record['type'] === 'NS' && $record['name'] === $pdnsName) {
                    $nameservers[] = rtrim($record['content'], '.');
                }
                if ($record['type'] === 'SOA') {
                    $parts = explode(' ', $record['content']);
                    $soa = [
                        'primary_ns' => rtrim($parts[0] ?? '', '.'),
                        'admin_email' => preg_replace('/\./', '@', rtrim($parts[1] ?? '', '.'), 1),
                        'serial' => (int) ($parts[2] ?? 0),
                        'refresh' => (int) ($parts[3] ?? 0),
                        'retry' => (int) ($parts[4] ?? 0),
                        'expire' => (int) ($parts[5] ?? 0),
                        'minimum' => (int) ($parts[6] ?? 0),
                    ];
                }
            }
        } catch (PowerDnsException) {
            $base['records_count'] = 0;
        }

        $base['soa'] = $soa;
        $base['nameservers'] = $nameservers;

        if (isset($zone['ns_group_slug'])) {
            $base['ns_group'] = [
                'id' => $zone['ns_group_slug'],
                'slug' => $zone['ns_group_slug'],
                'name' => $zone['ns_group_name'] ?? '',
            ];
        }

        return $base;
    }
}
