<?php

declare(strict_types=1);

namespace App\Controller\Dns;

use App\Security\Voter\ZoneVoter;
use App\Service\DnsPropagationService;
use App\Service\PublicIdService;
use App\Service\ZoneService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * JSON endpoint backing the per-zone propagation widget, at
 * `/zones/{publicId}/propagation`: queries each of the zone's NS-group servers
 * for a record and reports whether they agree.
 *
 * @see DnsPropagationService the per-server lookups
 * @see \App\Security\Voter\ZoneVoter per-zone access authorization
 */
class PropagationController extends AbstractController
{
    public function __construct(
        private ZoneService $zoneService,
        private DnsPropagationService $propagationService,
        private PublicIdService $publicIdService,
    ) {
    }

    /**
     * Check propagation of a record across the zone's NS-group servers. Reads
     * optional `record_name` (default the zone apex) and `record_type` (default
     * SOA) from the query string. Returns JSON: `{results: [...]}`, a 404 error
     * payload for an unknown zone, or an empty result when no NS group is
     * assigned. Requires ZoneVoter::ACCESS.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not access the zone
     */
    #[Route('/zones/{publicId}/propagation', name: 'zone_propagation_check', methods: ['GET'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function check(string $publicId, Request $request): JsonResponse
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            return new JsonResponse(['error' => 'Zone not found.'], Response::HTTP_NOT_FOUND);
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            return new JsonResponse(['error' => 'Zone not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted(ZoneVoter::ACCESS, $zone);

        if ($zone['ns_group_id'] === null) {
            return new JsonResponse(['results' => [], 'message' => 'No NS group assigned.']);
        }

        $recordName = $request->query->getString('record_name', $zone['domain_name'] . '.');
        $recordType = $request->query->getString('record_type', 'SOA');

        $results = $this->propagationService->checkPropagation(
            (int) $zone['ns_group_id'],
            $zone['domain_name'] . '.',
            $recordName,
            $recordType,
        );

        return new JsonResponse(['results' => $results]);
    }
}
