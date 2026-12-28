<?php

declare(strict_types=1);

namespace App\Controller\Dns;

use App\Entity\User;
use App\Exception\PowerDnsException;
use App\Exception\QuotaExceededException;
use App\Exception\RecordDuplicateException;
use App\Exception\RecordValidationException;
use App\Security\Voter\ZoneVoter;
use App\Service\PublicIdService;
use App\Service\RecordService;
use App\Service\ZoneService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panel UI for the DNS records inside a zone: create, edit/update, delete, and
 * bulk delete, under `/zones/{zonePublicId}/records`. Resolves the zone from
 * its public id, enforces ZoneVoter (ACCESS to load, EDIT to mutate), rate-
 * limits mutations, validates input via RecordService, and answers both
 * full-page and XHR (JSON) requests. Apex-NS records require ROLE_ADMIN.
 *
 * @see RecordService record validation and PowerDNS mutations
 * @see \App\Security\Voter\ZoneVoter per-zone access / edit authorization
 * @see ZoneController the zone-level UI
 */
class RecordController extends AbstractController
{
    public function __construct(
        private RecordService $recordService,
        private ZoneService $zoneService,
        private PublicIdService $publicIdService,
        private TranslatorInterface $translator,
        private RateLimiterFactory $dnsOperationsLimiter,
    ) {
    }

    /**
     * Render the add-record form for a zone. Decodes `zonePublicId`, loads the
     * zone (ZoneVoter::ACCESS) and requires ZoneVoter::EDIT.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not access / edit the zone
     */
    #[Route('/zones/{zonePublicId}/records/create', name: 'record_create', methods: ['GET'], requirements: ['zonePublicId' => '[a-zA-Z0-9]+'])]
    public function create(string $zonePublicId): Response
    {
        $zoneId = $this->publicIdService->decode('zone', $zonePublicId);
        if ($zoneId === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->loadZoneOrFail($zoneId);
        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);
        $canManageNs = $this->isGranted('ROLE_ADMIN');

        return $this->render('dns/record_create.html.twig', [
            'zone' => $zone,
            'record_types' => $this->recordService->getSupportedTypes(),
            'errors' => [],
            'form' => ['type' => 'A', 'ttl' => 3600],
        ]);
    }

    /**
     * Handle the add-record submission. Loads the zone (ACCESS + EDIT),
     * rate-limits, validates CSRF (`record_create`) and the type/name/ttl/fields
     * payload, then delegates to RecordService::createRecord(). Quota /
     * validation / PowerDNS errors re-render the form, or return a JSON error
     * (422/500) for an XHR request; success redirects to `zone_show`, or returns
     * a JSON success for XHR.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not access / edit the zone
     */
    #[Route('/zones/{zonePublicId}/records', name: 'record_store', methods: ['POST'], requirements: ['zonePublicId' => '[a-zA-Z0-9]+'])]
    public function store(string $zonePublicId, Request $request): Response
    {
        $zoneId = $this->publicIdService->decode('zone', $zonePublicId);
        if ($zoneId === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->loadZoneOrFail($zoneId);
        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);
        $canManageNs = $this->isGranted('ROLE_ADMIN');
        $isAjax = $request->isXmlHttpRequest();

        if ($denied = $this->checkDnsRateLimit($request, $isAjax)) {
            return $denied;
        }

        if (!$this->isCsrfTokenValid('record_create', $request->getPayload()->getString('_csrf_token'))) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => ['general' => $this->translator->trans('auth.invalid_csrf')]], 422);
            }
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('record_create', ['zonePublicId' => $zonePublicId]);
        }

        $type = $request->getPayload()->getString('type');
        $name = $request->getPayload()->getString('name');
        $ttl = $request->getPayload()->getInt('ttl', 3600);
        $fields = $this->extractRecordFields($request);

        $errors = $this->recordService->validateRecord($type, $name, $ttl, $fields, $zone['domain_name'] . '.', $canManageNs);

        if ($errors !== []) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => $this->translateErrors($errors)], 422);
            }
            return $this->render('dns/record_create.html.twig', [
                'zone' => $zone,
                'record_types' => $this->recordService->getSupportedTypes(),
                'errors' => $errors,
                'form' => array_merge($fields, ['type' => $type, 'name' => $name, 'ttl' => $ttl]),
            ]);
        }

        $content = $this->recordService->buildContent($type, $fields);
        $pdnsZoneName = $zone['domain_name'] . '.';

        /** @var User $user */
        $user = $this->getUser();

        try {
            $this->recordService->createRecord($pdnsZoneName, $type, $name, $ttl, $content, $user->getId(), $canManageNs);
        } catch (QuotaExceededException $e) {
            $errorMessage = $this->translator->trans('error.quota_exceeded', [
                '%limit%' => $e->getLimit(),
                '%resource%' => $e->getResource(),
            ]);
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => ['general' => $errorMessage]], 422);
            }
            return $this->render('dns/record_create.html.twig', [
                'zone' => $zone,
                'record_types' => $this->recordService->getSupportedTypes(),
                'errors' => ['general' => $errorMessage],
                'form' => array_merge($fields, ['type' => $type, 'name' => $name, 'ttl' => $ttl]),
            ]);
        } catch (RecordValidationException $e) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => $this->translateErrors($e->getErrors())], 422);
            }
            return $this->render('dns/record_create.html.twig', [
                'zone' => $zone,
                'record_types' => $this->recordService->getSupportedTypes(),
                'errors' => $e->getErrors(),
                'form' => array_merge($fields, ['type' => $type, 'name' => $name, 'ttl' => $ttl]),
            ]);
        } catch (RecordDuplicateException) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => ['general' => $this->translator->trans('record.error.duplicate')]], 422);
            }
            return $this->render('dns/record_create.html.twig', [
                'zone' => $zone,
                'record_types' => $this->recordService->getSupportedTypes(),
                'errors' => ['general' => $this->translator->trans('record.error.duplicate')],
                'form' => array_merge($fields, ['type' => $type, 'name' => $name, 'ttl' => $ttl]),
            ]);
        } catch (PowerDnsException) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => ['general' => $this->translator->trans('record.error.creation_failed')]], 500);
            }
            $this->addFlash('error', 'record.error.creation_failed');

            return $this->render('dns/record_create.html.twig', [
                'zone' => $zone,
                'record_types' => $this->recordService->getSupportedTypes(),
                'errors' => [],
                'form' => array_merge($fields, ['type' => $type, 'name' => $name, 'ttl' => $ttl]),
            ]);
        }

        if ($isAjax) {
            return new JsonResponse(['success' => true, 'message' => $this->translator->trans('record.created')]);
        }

        $this->addFlash('success', $this->translator->trans('record.created'));

        return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
    }

    /**
     * Render the edit-record form. Loads the zone (ACCESS + EDIT) and the record
     * by id; apex-NS records require ROLE_ADMIN. 404 if the record is absent.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id / record is invalid or missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone or the apex NS
     */
    #[Route('/zones/{zonePublicId}/records/{recordId}/edit', name: 'record_edit', methods: ['GET'], requirements: ['zonePublicId' => '[a-zA-Z0-9]+'])]
    public function edit(string $zonePublicId, string $recordId): Response
    {
        $zoneId = $this->publicIdService->decode('zone', $zonePublicId);
        if ($zoneId === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->loadZoneOrFail($zoneId);
        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);
        $pdnsZoneName = $zone['domain_name'] . '.';

        $record = $this->recordService->getRecordById($pdnsZoneName, $recordId);

        if ($record === null) {
            throw $this->createNotFoundException();
        }

        // Apex NS records are the zone's delegation, managed by the NS group –
        // only admins may edit them. Subdomain NS delegation stays user-editable.
        if ($record['type'] === 'NS' && $record['name'] === $pdnsZoneName && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        return $this->render('dns/record_edit.html.twig', [
            'zone' => $zone,
            'record' => $record,
            'errors' => [],
            'form' => array_merge($record['fields'], [
                'type' => $record['type'],
                'name' => $record['short_name'],
                'ttl' => $record['ttl'],
            ]),
        ]);
    }

    /**
     * Handle the edit-record submission. Like store() but updates an existing
     * record (its type is immutable); rate-limited, CSRF `record_edit`.
     * Validation / PowerDNS errors re-render the form or return JSON (422/500);
     * success redirects to `zone_show`, or returns a JSON success for XHR.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{zonePublicId}/records/{recordId}', name: 'record_update', methods: ['POST'], requirements: ['zonePublicId' => '[a-zA-Z0-9]+'])]
    public function update(string $zonePublicId, string $recordId, Request $request): Response
    {
        $zoneId = $this->publicIdService->decode('zone', $zonePublicId);
        if ($zoneId === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->loadZoneOrFail($zoneId);
        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);
        $pdnsZoneName = $zone['domain_name'] . '.';
        $canManageNs = $this->isGranted('ROLE_ADMIN');
        $isAjax = $request->isXmlHttpRequest();

        if ($denied = $this->checkDnsRateLimit($request, $isAjax)) {
            return $denied;
        }

        $record = $this->recordService->getRecordById($pdnsZoneName, $recordId);

        if ($record === null) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => ['general' => 'Record not found']], 404);
            }
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('record_edit', $request->getPayload()->getString('_csrf_token'))) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => ['general' => $this->translator->trans('auth.invalid_csrf')]], 422);
            }
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('record_edit', ['zonePublicId' => $zonePublicId, 'recordId' => $recordId]);
        }

        $type = $record['type']; // Type cannot be changed
        $name = $request->getPayload()->getString('name');
        $ttl = $request->getPayload()->getInt('ttl', 3600);
        $fields = $this->extractRecordFields($request);

        $errors = $this->recordService->validateRecord($type, $name, $ttl, $fields, $pdnsZoneName, $canManageNs);

        if ($errors !== []) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => $this->translateErrors($errors)], 422);
            }
            return $this->render('dns/record_edit.html.twig', [
                'zone' => $zone,
                'record' => $record,
                'errors' => $errors,
                'form' => array_merge($fields, ['type' => $type, 'name' => $name, 'ttl' => $ttl]),
            ]);
        }

        $content = $this->recordService->buildContent($type, $fields);

        try {
            $this->recordService->updateRecord($pdnsZoneName, $recordId, $name, $type, $ttl, $content, $canManageNs);
        } catch (RecordValidationException $e) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => $this->translateErrors($e->getErrors())], 422);
            }
            return $this->render('dns/record_edit.html.twig', [
                'zone' => $zone,
                'record' => $record,
                'errors' => $e->getErrors(),
                'form' => array_merge($fields, ['type' => $type, 'name' => $name, 'ttl' => $ttl]),
            ]);
        } catch (PowerDnsException) {
            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => ['general' => $this->translator->trans('record.error.update_failed')]], 500);
            }
            $this->addFlash('error', 'record.error.update_failed');

            return $this->render('dns/record_edit.html.twig', [
                'zone' => $zone,
                'record' => $record,
                'errors' => [],
                'form' => array_merge($fields, ['type' => $type, 'name' => $name, 'ttl' => $ttl]),
            ]);
        }

        if ($isAjax) {
            return new JsonResponse(['success' => true, 'message' => $this->translator->trans('record.updated')]);
        }

        $this->addFlash('success', $this->translator->trans('record.updated'));

        return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
    }

    /**
     * Delete several records of a zone at once. Loads the zone (ACCESS + EDIT),
     * rate-limits, validates CSRF `record_bulk_delete`, reads `record_ids`, and
     * delegates to RecordService::deleteRecords() (apex-NS removal needs admin).
     * Always redirects to `zone_show`. Route priority 1 so it beats `{recordId}`.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{zonePublicId}/records/bulk-delete', name: 'record_bulk_delete', methods: ['POST'], requirements: ['zonePublicId' => '[a-zA-Z0-9]+'], priority: 1)]
    public function bulkDelete(string $zonePublicId, Request $request): Response
    {
        $zoneId = $this->publicIdService->decode('zone', $zonePublicId);
        if ($zoneId === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->loadZoneOrFail($zoneId);
        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);
        $pdnsZoneName = $zone['domain_name'] . '.';

        if ($denied = $this->checkDnsRateLimit($request, false)) {
            return $denied;
        }

        if (!$this->isCsrfTokenValid('record_bulk_delete', $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
        }

        /** @var list<string> $recordIds */
        $recordIds = $request->request->all('record_ids');

        if ($recordIds === []) {
            $this->addFlash('warning', $this->translator->trans('record.bulk.none_selected'));

            return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
        }

        try {
            $count = $this->recordService->deleteRecords($pdnsZoneName, $recordIds, $this->isGranted('ROLE_ADMIN'));
        } catch (RecordValidationException) {
            $this->addFlash('error', 'record.error.ns_at_apex_not_allowed');

            return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
        } catch (PowerDnsException) {
            $this->addFlash('error', 'record.error.deletion_failed');

            return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
        }

        $this->addFlash('success', $this->translator->trans('record.bulk.deleted', ['%count%' => $count]));

        return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
    }

    /**
     * Delete one record. Loads the zone (ACCESS + EDIT), rate-limits, blocks
     * apex-NS removal for non-admins, validates CSRF `record_delete` (one token for all
     * records: every token id is kept in the session, and a large zone would overflow it),
     * and delegates to RecordService::deleteRecord(). Redirects to `zone_show`.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id / record is invalid or missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{zonePublicId}/records/{recordId}/delete', name: 'record_delete', methods: ['POST'], requirements: ['zonePublicId' => '[a-zA-Z0-9]+'])]
    public function delete(string $zonePublicId, string $recordId, Request $request): Response
    {
        $zoneId = $this->publicIdService->decode('zone', $zonePublicId);
        if ($zoneId === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->loadZoneOrFail($zoneId);
        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);
        $pdnsZoneName = $zone['domain_name'] . '.';

        if ($denied = $this->checkDnsRateLimit($request, false)) {
            return $denied;
        }

        $record = $this->recordService->getRecordById($pdnsZoneName, $recordId);

        if ($record === null) {
            throw $this->createNotFoundException();
        }

        // Apex NS records are the zone's delegation, managed by the NS group –
        // only admins may delete them. Subdomain NS delegation stays deletable.
        if ($record['type'] === 'NS' && $record['name'] === $pdnsZoneName && !$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('error', 'record.error.ns_at_apex_not_allowed');

            return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
        }

        if (!$this->isCsrfTokenValid('record_delete', $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
        }

        try {
            $this->recordService->deleteRecord($pdnsZoneName, $recordId, $this->isGranted('ROLE_ADMIN'));
        } catch (PowerDnsException) {
            $this->addFlash('error', 'record.error.deletion_failed');

            return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
        }

        $this->addFlash('success', $this->translator->trans('record.deleted'));

        return $this->redirectToRoute('zone_show', ['publicId' => $zonePublicId]);
    }

    /**
     * Enforce the per-IP DNS-operation rate limit. Returns a 429 response (JSON
     * for XHR, else a safe same-origin redirect) when the limit is exceeded, or
     * null to proceed.
     */
    private function checkDnsRateLimit(Request $request, bool $isAjax): ?Response
    {
        $limiter = $this->dnsOperationsLimiter->create($request->getClientIp() ?? '0.0.0.0');

        if (!$limiter->consume()->isAccepted()) {
            $message = $this->translator->trans('common.rate_limit_exceeded');

            if ($isAjax) {
                return new JsonResponse(['success' => false, 'errors' => ['general' => $message]], 429);
            }

            $this->addFlash('error', $message);

            // Only honour a same-origin Referer to avoid an open redirect.
            $referer = $request->headers->get('referer', '');
            $safe = $referer !== '' && str_starts_with($referer, $request->getSchemeAndHttpHost() . '/');

            return $this->redirect($safe ? $referer : '/');
        }

        return null;
    }

    /**
     * Load a zone by internal id, enforcing ZoneVoter::ACCESS, or 404.
     *
     * @return array<string, mixed> a `user_domains` row – see ZoneService::getZoneById()
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not access the zone
     */
    private function loadZoneOrFail(int $zoneId): array
    {
        $zone = $this->zoneService->getZoneById($zoneId);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::ACCESS, $zone);

        return $zone;
    }

    /**
     * Collect the known record-content fields from the request payload.
     *
     * @return array<string, string> field => raw string value
     */
    private function extractRecordFields(Request $request): array
    {
        $fields = [];
        $fieldNames = [
            'address', 'hostname', 'priority', 'host', 'value', 'weight',
            'port', 'target', 'flags', 'tag', 'keytag', 'algorithm',
            'digest_type', 'digest', 'usage', 'selector', 'matching_type',
            'certificate', 'content',
        ];

        foreach ($fieldNames as $field) {
            $val = $request->getPayload()->get($field);
            if ($val !== null) {
                $fields[$field] = (string) $val;
            }
        }

        return $fields;
    }

    /**
     * Translate error messages for JSON response.
     *
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    private function translateErrors(array $errors): array
    {
        $translated = [];
        foreach ($errors as $field => $message) {
            $translated[$field] = $this->translator->trans($message);
        }

        return $translated;
    }
}
