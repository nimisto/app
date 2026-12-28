<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Service\NsAliasService;
use App\Service\UserGroupService;
use App\Service\ZoneService;
use App\Validator\ValidationHelper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Client settings UI for NS aliases (the customer's own vanity nameserver
 * hostnames mapped onto the platform's servers) and the SOA contact email: the
 * `/settings/ns-aliases` route group – view, save, reapply. Gated by the
 * `ns_aliases` feature and explicitly denied to `ROLE_ADMIN` (a client-only
 * surface). Thin layer over NsAliasService; a SOA-email change re-queues the
 * user's zones through ZoneService so the async sync rebuilds their SOA.
 *
 * @see \App\Service\NsAliasService alias + SOA-email storage and validation
 * @see \App\Service\UserGroupService `ns_aliases` feature gate
 * @see \App\Service\ZoneService marks zones pending for the async DNS sync
 */
class NsAliasController extends AbstractController
{
    public function __construct(
        private NsAliasService $nsAliasService,
        private UserGroupService $userGroupService,
        private ZoneService $zoneService,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/settings/ns-aliases', name: 'ns_alias_list', methods: ['GET'])]
    public function list(): Response
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        /** @var User $user */
        $user = $this->getUser();

        $hasFeature = $this->userGroupService->hasFeature($user->getId(), 'ns_aliases');

        $servers = [];
        $existingZoneCount = 0;
        if ($hasFeature) {
            $servers = $this->nsAliasService->getServersWithAliases($user->getId(), $user->getUserGroupId());
            $existingZoneCount = $this->zoneService->countUserMasterZones($user->getId());
        }

        return $this->render('settings/ns_aliases.html.twig', [
            'has_feature' => $hasFeature,
            'servers' => $servers,
            'existing_zone_count' => $existingZoneCount,
            'soa_admin_email' => $hasFeature ? $this->nsAliasService->getSoaAdminEmail($user->getId()) : null,
        ]);
    }

    /**
     * Persist the alias map (`alias[server_id] = hostname`, blanks dropped) and
     * the SOA contact email. Validates the `ns_alias_save` CSRF token and the
     * `ns_aliases` feature; an invalid SOA email or any service error is
     * flashed without saving. When the SOA email actually changes, the user's
     * zones are re-queued for sync. Always redirects to the list.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if an admin reaches this client-only route
     */
    #[Route('/settings/ns-aliases', name: 'ns_alias_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('ns_alias_save', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('ns_alias_list');
        }

        if (!$this->userGroupService->hasFeature($user->getId(), 'ns_aliases')) {
            $this->addFlash('error', $this->translator->trans('settings.ns_aliases.feature_required'));

            return $this->redirectToRoute('ns_alias_list');
        }

        // SOA contact email (RNAME). Empty clears it; otherwise must be a valid email.
        $soaEmail = trim($request->getPayload()->getString('soa_admin_email'));
        if ($soaEmail !== '' && !ValidationHelper::isValidEmail($soaEmail)) {
            $this->addFlash('error', $this->translator->trans('settings.ns_aliases.soa_email_invalid'));

            return $this->redirectToRoute('ns_alias_list');
        }

        // Collect aliases from form: alias[server_id] = hostname
        $rawAliases = $request->getPayload()->all('alias');
        $aliases = [];

        foreach ($rawAliases as $serverId => $hostname) {
            $hostname = trim((string) $hostname);
            if ($hostname !== '') {
                $aliases[(int) $serverId] = $hostname;
            }
        }

        $errors = $this->nsAliasService->saveAliases($user->getId(), $aliases);

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('ns_alias_list');
        }

        // Persist the SOA contact email; when it changes, push it to existing
        // zones by marking them pending (the async app:dns:sync rebuilds the SOA).
        $previousSoaEmail = $this->nsAliasService->getSoaAdminEmail($user->getId());
        $newSoaEmail = $soaEmail !== '' ? $soaEmail : null;
        if ($newSoaEmail !== $previousSoaEmail) {
            $this->nsAliasService->setSoaAdminEmail($user->getId(), $newSoaEmail);
            $this->zoneService->markUserZonesPending($user->getId());
        }

        $this->addFlash('success', $this->translator->trans('settings.ns_aliases.saved'));

        return $this->redirectToRoute('ns_alias_list');
    }

    /**
     * Re-queue all the user's zones for sync so the current aliases / SOA email
     * are re-applied. Validates the `ns_alias_reapply` CSRF token and the
     * `ns_aliases` feature; flashes the number of zones queued (or a "none"
     * info message). Redirects to the list.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException if an admin reaches this client-only route
     */
    #[Route('/settings/ns-aliases/reapply', name: 'ns_alias_reapply', methods: ['POST'])]
    public function reapply(Request $request): Response
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->isCsrfTokenValid('ns_alias_reapply', $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('ns_alias_list');
        }

        if (!$this->userGroupService->hasFeature($user->getId(), 'ns_aliases')) {
            $this->addFlash('error', $this->translator->trans('settings.ns_aliases.feature_required'));

            return $this->redirectToRoute('ns_alias_list');
        }

        $count = $this->zoneService->markUserZonesPending($user->getId());

        if ($count === 0) {
            $this->addFlash('info', $this->translator->trans('settings.ns_aliases.reapply_none'));
        } else {
            $this->addFlash('success', $this->translator->trans('settings.ns_aliases.reapply_queued', ['%count%' => $count]));
        }

        return $this->redirectToRoute('ns_alias_list');
    }
}
