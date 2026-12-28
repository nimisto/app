<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Service\IntegrationService;
use App\Service\NsGroupService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Panel settings UI for third-party integrations, under Account -> Integrations.
 * Currently the ISPmanager / DNSmanager compatibility channel: `/settings/integrations`
 * (GET form, POST save the access flag / IP pin / compat login) and
 * `/settings/integrations/secret` (POST regenerate the compat secret). Delegates
 * validation and persistence to IntegrationService.
 *
 * @see \App\Service\IntegrationService the integration settings + credential logic
 * @see \App\Security\CompatAuthenticator authenticates the /dnsmgr channel
 */
class IntegrationsController extends AbstractController
{
    public function __construct(
        private IntegrationService $integrationService,
        private NsGroupService $nsGroupService,
    ) {
    }

    /**
     * Render the integrations form (GET) or save the compat settings (POST).
     */
    #[Route('/settings/integrations', name: 'integrations_settings', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if ($request->isMethod('POST')) {
            return $this->handleSave($request, $user);
        }

        return $this->render('settings/integrations.html.twig', $this->buildContext($user, $request));
    }

    /**
     * Generate a new compat secret (CSRF `integrations_secret`), stash it in the
     * session for one-time display, and redirect back.
     */
    #[Route('/settings/integrations/secret', name: 'integrations_secret', methods: ['POST'])]
    public function regenerateSecret(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        // The confirmation dialog (components/confirm_dialog.html.twig) posts `_token`.
        if (!$this->isCsrfTokenValid('integrations_secret', $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('integrations_settings');
        }

        $secret = $this->integrationService->regenerateCompatSecret($user);
        $request->getSession()->set('_compat_secret', $secret);
        $this->addFlash('success', 'settings.integrations.secret_generated');

        return $this->redirectToRoute('integrations_settings');
    }

    /**
     * Validate the CSRF token (`integrations_settings`) and the access flag / IP-pin
     * payload; re-render with errors on failure, otherwise persist and redirect back
     * with a flash. The integration login and secret are managed separately.
     */
    private function handleSave(Request $request, User $user): Response
    {
        if (!$this->isCsrfTokenValid('integrations_settings', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('integrations_settings');
        }

        $errors = $this->integrationService->updateCompatSettings(
            $user,
            $request->getPayload()->getBoolean('compat_access_enabled'),
            $request->getPayload()->getString('compat_allowed_ip'),
        );

        if ($errors !== []) {
            $this->addFlash('error', 'common.validation_failed');

            return $this->render('settings/integrations.html.twig', array_merge(
                $this->buildContext($user, $request),
                ['errors' => $errors]
            ));
        }

        $this->addFlash('success', 'settings.integrations.saved');

        return $this->redirectToRoute('integrations_settings');
    }

    /**
     * @return array<string, mixed> template variables: `errors`, the `compat`
     *                              settings array, a one-time `new_secret`, and the
     *                              `axfr_source_ips` a customer's primary must allow
     */
    private function buildContext(User $user, Request $request): array
    {
        return [
            'errors' => [],
            'compat' => $this->integrationService->getCompatSettings($user),
            'new_secret' => $request->getSession()->remove('_compat_secret'),
            'axfr_source_ips' => $this->axfrSourceIps($user),
        ];
    }

    /**
     * The addresses this user's primary DNS must allow in `allow-transfer` for
     * slave (secondary) zones to transfer: the master of the first NS group
     * *available to this user*, which is the group their new zones default into
     * (`ZoneService::resolveNsGroupForUser()`). It must be resolved per user, not
     * from the globally first active group: for a user-group-restricted account
     * those differ, and naming the wrong IP here means their secondary zones
     * silently never transfer. Both address families are listed - a primary
     * reached over IPv6 is transferred from our IPv6 - so the ACL they write
     * covers the transfer that will actually happen. Empty when the group has no
     * address configured. Used only for display in the setup guidance.
     *
     * @return list<string> IPv4 first, then IPv6
     */
    private function axfrSourceIps(User $user): array
    {
        $group = $this->nsGroupService->getAvailableForUser($user)[0] ?? null;
        if ($group === null) {
            return [];
        }

        return $this->nsGroupService->getAxfrSourceIps((int) $group['id']);
    }
}
