<?php

declare(strict_types=1);

namespace App\Controller\Dns;

use App\Entity\User;
use App\Exception\DnssecStateException;
use App\Exception\PowerDnsException;
use App\Security\Voter\ZoneVoter;
use App\Service\DnssecService;
use App\Service\PublicIdService;
use App\Service\UserGroupService;
use App\Service\ZoneService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel UI for a zone's DNSSEC, under `/zones/{publicId}/dnssec`: show status /
 * DS records, enable/disable signing, and rotate KSK/ZSK. Each action decodes
 * the zone from an opaque public id, enforces ZoneVoter (ACCESS to view, EDIT to
 * change), validates a per-action CSRF token, and turns a PowerDnsException into
 * a flash. Individual keys are not managed here – after a rotation the old key goes on
 * signing until the cleanup cron deletes it, a KSK not before the user has confirmed the
 * new DS record. Master zones only.
 *
 * @see DnssecService DNSSEC operations against PowerDNS
 * @see \App\Security\Voter\ZoneVoter per-zone access / edit authorization
 */
class DnssecController extends AbstractController
{
    public function __construct(
        private ZoneService $zoneService,
        private DnssecService $dnssecService,
        private PublicIdService $publicIdService,
        private UserGroupService $userGroupService,
    ) {
    }

    /**
     * Whether the current user's group grants DNSSEC (`dnssec` feature).
     * Admins always may, as with every other feature.
     *
     * Only *enabling* is gated: a zone that is already signed stays readable and
     * can still be turned off, so a downgrade never strands a signed zone with
     * DS records the customer cannot retrieve.
     */
    private function mayEnableDnssec(): bool
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            return false;
        }

        return $user->isAdmin() || $this->userGroupService->hasFeature($user->getId(), 'dnssec');
    }

    /**
     * Show a zone's DNSSEC status, DS records, and the copy-ready registrar
     * export (DS fields + active KSK DNSKEY, from
     * `DnssecService::buildRegistrarExport()`). Requires ZoneVoter::ACCESS; a
     * PowerDNS read failure degrades to a flash with empty status.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not access the zone
     */
    #[Route('/zones/{publicId}/dnssec', name: 'dnssec_show', methods: ['GET'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function show(string $publicId): Response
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
        $dnssecStatus = ['enabled' => false, 'keys' => [], 'ds_records' => []];
        $registrar = ['ds' => [], 'dnskey' => null];

        try {
            $dnssecStatus = $this->dnssecService->getDnssecStatus($pdnsName);
            // Parse DS / DNSKEY into copy-ready registrar fields for the page.
            // The raw cryptokey ids in $dnssecStatus['keys'] are never rendered
            // (the template only reads `dnssec.enabled`), so they are not masked.
            $registrar = $this->dnssecService->buildRegistrarExport($dnssecStatus);
        } catch (PowerDnsException) {
            $this->addFlash('error', 'dnssec.error.fetch_failed');
        }

        return $this->render('dns/dnssec.html.twig', [
            'zone' => $zone,
            'dnssec' => $dnssecStatus,
            'registrar' => $registrar,
            'rollover' => $this->dnssecService->getRolloverState($dnssecStatus),
            'can_enable' => $this->mayEnableDnssec(),
        ]);
    }

    /**
     * Enable DNSSEC on the zone (CSRF `dnssec_enable_<publicId>`, ZoneVoter::EDIT).
     * Redirects back to `dnssec_show` with a success/error flash.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{publicId}/dnssec/enable', name: 'dnssec_enable', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function enable(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);

        if (!$this->isCsrfTokenValid('dnssec_enable_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
        }

        if (!$this->mayEnableDnssec()) {
            $this->addFlash('error', 'dnssec.error.feature_required');

            return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
        }

        try {
            $this->dnssecService->enableDnssec($id, $zone['domain_name'] . '.');
            $this->addFlash('success', 'dnssec.enabled_success');
        } catch (DnssecStateException $e) {
            $this->addFlash('error', $e->getTranslationKey());
        } catch (PowerDnsException) {
            $this->addFlash('error', 'dnssec.error.enable_failed');
        }

        return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
    }

    /**
     * Disable DNSSEC on the zone (CSRF `dnssec_disable_<publicId>`,
     * ZoneVoter::EDIT). Redirects back to `dnssec_show` with a flash.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{publicId}/dnssec/disable', name: 'dnssec_disable', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function disable(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);

        if (!$this->isCsrfTokenValid('dnssec_disable_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
        }

        try {
            $this->dnssecService->disableDnssec($id, $zone['domain_name'] . '.');
            $this->addFlash('success', 'dnssec.disabled_success');
        } catch (PowerDnsException) {
            $this->addFlash('error', 'dnssec.error.disable_failed');
        }

        return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
    }

    /**
     * Rotate the zone's KSK or ZSK (the `keyType` route placeholder is
     * constrained to ksk|zsk). CSRF `dnssec_rotate_<publicId>`, ZoneVoter::EDIT.
     * Redirects back to `dnssec_show` with a flash.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{publicId}/dnssec/rotate/{keyType}', name: 'dnssec_rotate', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+', 'keyType' => 'ksk|zsk'])]
    public function rotate(string $publicId, string $keyType, Request $request): Response
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);

        if (!$this->isCsrfTokenValid('dnssec_rotate_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
        }

        try {
            $this->dnssecService->rotateKey($id, $zone['domain_name'] . '.', $keyType);
            $this->addFlash('success', $keyType === 'ksk' ? 'dnssec.ksk_rotated' : 'dnssec.zsk_rotated');
        } catch (DnssecStateException $e) {
            $this->addFlash('error', $e->getTranslationKey());
        } catch (PowerDnsException) {
            $this->addFlash('error', 'dnssec.error.rotate_failed');
        }

        return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
    }

    /**
     * Finish a KSK rotation: the user confirms that the registrar has the new DS record.
     * CSRF `dnssec_rotate_<publicId>`, ZoneVoter::EDIT. Redirects back to `dnssec_show`
     * with a flash.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException if the public id is invalid or the zone is missing
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if the user may not edit the zone
     */
    #[Route('/zones/{publicId}/dnssec/ksk-complete', name: 'dnssec_ksk_complete', methods: ['POST'], requirements: ['publicId' => '[a-zA-Z0-9]+'])]
    public function completeKskRollover(string $publicId, Request $request): Response
    {
        $id = $this->publicIdService->decode('zone', $publicId);
        if ($id === null) {
            throw $this->createNotFoundException();
        }

        $zone = $this->zoneService->getZoneById($id);

        if ($zone === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(ZoneVoter::EDIT, $zone);

        if (!$this->isCsrfTokenValid('dnssec_rotate_' . $publicId, $request->request->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
        }

        try {
            $this->dnssecService->completeKskRollover($id, $zone['domain_name'] . '.');
            $this->addFlash('success', 'dnssec.ksk_completed');
        } catch (DnssecStateException $e) {
            $this->addFlash('error', $e->getTranslationKey());
        } catch (PowerDnsException) {
            $this->addFlash('error', 'dnssec.error.rotate_failed');
        }

        return $this->redirectToRoute('dnssec_show', ['publicId' => $publicId]);
    }
}
