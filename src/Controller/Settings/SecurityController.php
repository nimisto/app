<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Service\ProfileService;
use App\Service\TwoFactorService;
use App\Service\UserManagementService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel settings UI for account security: the security page (`/settings/security`,
 * GET/POST) hosting password change and 2FA-setup data, and self-service account
 * deletion (`/settings/delete-account`). Delegates to the profile, 2FA and
 * user-management services; the actual 2FA enable/disable actions live in
 * TwoFactorController. ISPmanager compat settings moved to IntegrationsController.
 *
 * @see \App\Service\ProfileService password change settings
 * @see \App\Service\TwoFactorService secret/QR generation, recovery-code count
 * @see \App\Service\UserManagementService account soft-delete
 */
class SecurityController extends AbstractController
{
    public function __construct(
        private ProfileService $profileService,
        private TwoFactorService $twoFactorService,
        private UserManagementService $userManagementService,
        #[Autowire(service: 'limiter.two_factor')]
        private RateLimiterFactory $twoFactorLimiter,
    ) {
    }

    /**
     * Render the security page (GET) or change the password (POST). On a POST
     * validation error re-renders the page with the errors and freshly generated
     * 2FA-setup data (secret + QR, stashed in the session) when 2FA is off;
     * otherwise redirects back with a success flash. On GET, also surfaces any
     * one-time recovery codes left in the session by the 2FA enable/regenerate
     * actions.
     */
    #[Route('/settings/security', name: 'security_settings', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('change_password', $request->getPayload()->getString('_csrf_token'))) {
                $this->addFlash('error', 'auth.invalid_csrf');

                return $this->redirectToRoute('security_settings');
            }

            // The current password is checked here, so an open session must not serve to guess it.
            if (!$this->twoFactorLimiter->create('password_change_' . $user->getId())->consume()->isAccepted()) {
                $this->addFlash('error', 'common.rate_limit_exceeded');

                return $this->redirectToRoute('security_settings');
            }

            $errors = $this->profileService->changePassword(
                $user,
                $request->getPayload()->getString('current_password'),
                $request->getPayload()->getString('new_password'),
                $request->getPayload()->getString('confirm_password'),
            );

            if ($errors !== []) {
                $this->addFlash('error', 'common.validation_failed');

                // Prepare 2FA setup data for modal if not enabled
                $secret = null;
                $qrSvg = null;
                if (!$user->isTwoFactorEnabled()) {
                    $secret = $this->twoFactorService->generateSecret();
                    $request->getSession()->set('two_factor_setup_secret', $secret);
                    $qrSvg = $this->twoFactorService->generateQrCodeSvg($secret, $user->getEmail());
                }

                return $this->render('settings/security.html.twig', [
                    'errors' => $errors,
                    'two_factor_enabled' => $user->isTwoFactorEnabled(),
                    'recovery_code_count' => $user->isTwoFactorEnabled()
                        ? $this->twoFactorService->getRemainingRecoveryCodeCount($user->getId())
                        : 0,
                    'two_factor_secret' => $secret,
                    'two_factor_qr_svg' => $qrSvg,
                    'recovery_codes' => null,
                ]);
            }

            $this->addFlash('success', 'settings.password_changed');

            return $this->redirectToRoute('security_settings');
        }

        // Check for recovery codes in session (after enable or regenerate)
        $recoveryCodes = $request->getSession()->get('two_factor_recovery_codes');
        if ($recoveryCodes !== null) {
            $request->getSession()->remove('two_factor_recovery_codes');
        }

        // Prepare 2FA setup data for modal if not enabled
        $secret = null;
        $qrSvg = null;
        if (!$user->isTwoFactorEnabled()) {
            $secret = $this->twoFactorService->generateSecret();
            $request->getSession()->set('two_factor_setup_secret', $secret);
            $qrSvg = $this->twoFactorService->generateQrCodeSvg($secret, $user->getEmail());
        }

        return $this->render('settings/security.html.twig', [
            'errors' => [],
            'two_factor_enabled' => $user->isTwoFactorEnabled(),
            'recovery_code_count' => $user->isTwoFactorEnabled()
                ? $this->twoFactorService->getRemainingRecoveryCodeCount($user->getId())
                : 0,
            'two_factor_secret' => $secret,
            'two_factor_qr_svg' => $qrSvg,
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    /**
     * Self-service soft-delete of the current user's own account (CSRF token
     * field `_token`, name `delete-account`). Admins are refused. On success the
     * session is invalidated and the token cleared, then redirect to login; on a
     * service-level failure, flash the error and return to the security page.
     */
    #[Route('/settings/delete-account', name: 'settings_delete_account', methods: ['POST'])]
    public function deleteAccount(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if ($user->isAdmin()) {
            $this->addFlash('error', 'settings.delete_account.admin_cannot_delete');

            return $this->redirectToRoute('security_settings');
        }

        if (!$this->isCsrfTokenValid('delete-account', $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('security_settings');
        }

        $result = $this->userManagementService->deleteUser($user->getId());

        if ($result !== true) {
            $this->addFlash('error', $result);

            return $this->redirectToRoute('security_settings');
        }

        // Invalidate session and redirect to login
        $request->getSession()->invalidate();
        $this->container->get('security.token_storage')->setToken(null);

        return $this->redirectToRoute('app_login');
    }
}
