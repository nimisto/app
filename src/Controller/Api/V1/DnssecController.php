<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Exception\DnssecStateException;
use App\Exception\PowerDnsException;
use App\Security\Voter\ZoneVoter;
use App\Service\DnssecService;
use App\Service\UserGroupService;
use App\Service\ZoneService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST v1 DNSSEC endpoint, nested under a zone:
 * `/api/v1/zones/{id}/dnssec` status, `/enable`, `/disable`. Delegates to
 * {@see DnssecService}. Reads use scope `zones.read`, enable/disable use
 * `zones.write`; per-zone access is checked with {@see ZoneVoter}. The internal
 * PowerDNS cryptokey id is stripped from every response (see `publicDnssecStatus()`).
 *
 * @see DnssecService DNSSEC enable/disable + key/DS status
 */
#[Route('/api/v1/zones/{id}/dnssec', requirements: ['id' => '[a-zA-Z0-9]+'])]
class DnssecController extends AbstractApiController
{
    public function __construct(
        private ZoneService $zoneService,
        private DnssecService $dnssecService,
        private UserGroupService $userGroupService,
    ) {
    }

    /**
     * DNSSEC status for the zone (scope `zones.read`): `enabled`, `keys`, `ds_records`.
     */
    #[Route('', name: 'api_dnssec_status', methods: ['GET'])]
    public function status(Request $request, string $id): JsonResponse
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

        try {
            $status = $this->dnssecService->getDnssecStatus($zone['domain_name'] . '.');
        } catch (PowerDnsException $e) {
            return $this->error('server_error', 'Failed to get DNSSEC status.', 500);
        }

        return $this->success($this->publicDnssecStatus($status));
    }

    /**
     * Enable DNSSEC and return the resulting status (scope `zones.write`).
     * Requires the `dnssec` feature; without it the call is
     * a 403 `forbidden`. Reading the status and disabling stay open, so a zone
     * signed while the feature was granted is never stranded. A zone with ALIAS
     * records is a 409 `conflict`.
     */
    #[Route('/enable', name: 'api_dnssec_enable', methods: ['POST'])]
    public function enable(Request $request, string $id): JsonResponse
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

        $apiUser = $this->apiUser();
        if (!$apiUser->isAdmin() && !$this->userGroupService->hasFeature($apiUser->getId(), 'dnssec')) {
            return $this->forbidden('DNSSEC is not enabled for this account.');
        }

        try {
            $this->dnssecService->enableDnssec($resolvedId, $zone['domain_name'] . '.');
            $status = $this->dnssecService->getDnssecStatus($zone['domain_name'] . '.');
        } catch (DnssecStateException $e) {
            return $this->conflict($e->getMessage());
        } catch (PowerDnsException $e) {
            return $this->error('server_error', 'Failed to enable DNSSEC.', 500);
        }

        return $this->success($this->publicDnssecStatus($status));
    }

    /**
     * Disable DNSSEC (scope `zones.write`); responds with the emptied status.
     */
    #[Route('/disable', name: 'api_dnssec_disable', methods: ['POST'])]
    public function disable(Request $request, string $id): JsonResponse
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
            $this->dnssecService->disableDnssec($resolvedId, $zone['domain_name'] . '.');
        } catch (PowerDnsException $e) {
            return $this->error('server_error', 'Failed to disable DNSSEC.', 500);
        }

        return $this->success(['enabled' => false, 'keys' => [], 'ds_records' => []]);
    }

    /**
     * Strip the internal PowerDNS cryptokey id from the DNSSEC status before it
     * leaves the API. The id is a raw numeric handle used only by the web panel
     * to address individual keys for toggle/delete; the v1 API exposes no per-key
     * endpoint, so the field would be an unusable raw integer that contradicts the
     * "opaque ids only" response contract.
     *
     * @param array{enabled: bool, keys: list<array<string, mixed>>, ds_records: list<string>} $status
     *
     * @return array{enabled: bool, keys: list<array<string, mixed>>, ds_records: list<string>}
     */
    private function publicDnssecStatus(array $status): array
    {
        $status['keys'] = array_map(static function (array $key): array {
            unset($key['id']);

            return $key;
        }, $status['keys']);

        return $status;
    }
}
