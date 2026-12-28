<?php

declare(strict_types=1);

namespace App\Controller\Dns;

use App\Exception\PowerDnsException;
use App\Security\Voter\ZoneVoter;
use App\Service\PowerDnsClient;
use App\Service\PublicIdService;
use App\Service\ZoneService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Download a zone as a BIND-format zone file, at `/zones/{publicId}/export`.
 *
 * @see PowerDnsClient::exportZone() the BIND export
 * @see \App\Security\Voter\ZoneVoter per-zone access authorization
 */
class ZoneExportController extends AbstractController
{
    public function __construct(
        private ZoneService $zoneService,
        private PowerDnsClient $powerDnsClient,
        private PublicIdService $publicIdService,
    ) {
    }

    /**
     * Stream the zone's BIND export as a `text/plain` attachment
     * (`<domain>.zone`). Decodes `publicId`, loads the zone, and requires
     * ZoneVoter::ACCESS; a PowerDNS failure flashes an error and redirects to
     * `zone_show`.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not access the zone
     */
    #[Route('/zones/{publicId}/export', name: 'zone_export', methods: ['GET'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function export(string $publicId): Response
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::ACCESS, $zone);

        $pdnsName = $zone['domain_name'] . '.';

        try {
            $bindContent = $this->powerDnsClient->exportZone($pdnsName);
        } catch (PowerDnsException) {
            $this->addFlash('error', 'zone.export.failed');

            return $this->redirectToRoute('zone_show', ['publicId' => $publicId]);
        }

        $filename = $zone['domain_name'] . '.zone';

        return new Response($bindContent, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ]);
    }
}
