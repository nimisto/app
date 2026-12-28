<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\TwoFactorService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Panel settings actions for TOTP two-factor authentication: status page plus
 * enable (setup), disable, and regenerate-recovery-codes. All mutating actions
 * redirect to the security page, which renders the resulting recovery codes
 * stashed in the session. Delegates the crypto to TwoFactorService.
 *
 * @see \App\Service\TwoFactorService secret/code verification, enable/disable, recovery codes
 * @see \App\Controller\Settings\SecurityController hosts the 2FA setup modal and renders recovery codes
 */
class TwoFactorController extends AbstractController
{
    public function __construct(
        private TwoFactorService $twoFactorService,
        private UserRepository $userRepository,
        private TranslatorInterface $translator,
        #[Autowire(service: 'limiter.two_factor')]
        private RateLimiterFactory $twoFactorLimiter,
    ) {
    }

    /**
     * Enable 2FA (CSRF `two_factor_setup`): verify the submitted `code` against
     * the setup secret held in the session, enable 2FA on success and stash the
     * generated recovery codes in the session for one-time display. Any failure
     * (already enabled, expired/absent secret, wrong code) flashes and redirects
     * to the security page.
     */
    #[Route('/settings/two-factor/setup', name: 'settings_two_factor_setup', methods: ['POST'])]
    public function setup(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if ($user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('security_settings');
        }

        if (!$this->isCsrfTokenValid('two_factor_setup', $request->request->getString('_csrf_token'))) {
            $this->addFlash('error', $this->translator->trans('common.csrf_error'));

            return $this->redirectToRoute('security_settings');
        }

        $secret = $request->getSession()->get('two_factor_setup_secret');
        $code = $request->request->getString('code');

        if ($secret === null) {
            $this->addFlash('error', $this->translator->trans('two_factor.setup_expired'));

            return $this->redirectToRoute('security_settings');
        }

        if ($code === '' || !$this->twoFactorService->verifyCode($secret, $code)) {
            $this->addFlash('error', $this->translator->trans('two_factor.invalid_code'));

            return $this->redirectToRoute('security_settings');
        }

        $recoveryCodes = $this->twoFactorService->enable($user->getId(), $secret);
        $request->getSession()->remove('two_factor_setup_secret');
        // The code just entered is the proof; without this the recovery codes would
        // be hidden behind the verification page. Not while impersonating: there the
        // session is protected by the administrator's own factor.
        if (!$this->isGranted('IS_IMPERSONATOR')) {
            TwoFactorService::markVerified($request->getSession(), $user->getId());
        }

        // Store recovery codes in session for display on security page
        $request->getSession()->set('two_factor_recovery_codes', $recoveryCodes);

        return $this->redirectToRoute('security_settings');
    }

    /**
     * Disable 2FA (CSRF token field `_token`, name `two_factor_disable`). Requires
     * the current password (re-verified against the stored hash, rate-limited) before disabling;
     * flashes and redirects to the security page either way.
     */
    #[Route('/settings/two-factor/disable', name: 'settings_two_factor_disable', methods: ['POST'])]
    public function disable(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('two_factor_disable', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('common.csrf_error'));

            return $this->redirectToRoute('security_settings');
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$this->confirmPassword($request, $user)) {
            return $this->redirectToRoute('security_settings');
        }

        $this->twoFactorService->disable($user->getId());
        $this->addFlash('success', $this->translator->trans('two_factor.disabled'));

        return $this->redirectToRoute('security_settings');
    }

    /**
     * Regenerate the recovery codes (CSRF token field `_token`, name `two_factor_regenerate`),
     * replacing the old set. Needs the current password, like switching 2FA off: a new set is a
     * way past the second factor. No-op redirect if 2FA is not enabled. The new codes are stashed in
     * the session for one-time display on the security page.
     */
    #[Route('/settings/two-factor/regenerate', name: 'settings_two_factor_regenerate', methods: ['POST'])]
    public function regenerate(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('two_factor_regenerate', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('common.csrf_error'));

            return $this->redirectToRoute('security_settings');
        }

        /** @var User $user */
        $user = $this->getUser();

        if (!$user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('security_settings');
        }

        if (!$this->confirmPassword($request, $user)) {
            return $this->redirectToRoute('security_settings');
        }

        $recoveryCodes = $this->twoFactorService->generateRecoveryCodes($user->getId(), true);

        // Store recovery codes in session for display on security page
        $request->getSession()->set('two_factor_recovery_codes', $recoveryCodes);

        return $this->redirectToRoute('security_settings');
    }

    /**
     * Whether the form carries the current password of the user. Attempts are limited per
     * user; a refusal leaves a flash message.
     */
    private function confirmPassword(Request $request, User $user): bool
    {
        $error = null;
        $password = $request->request->getString('current_password');

        if ($password === '') {
            $error = 'settings.current_password_required';
        } elseif (!$this->twoFactorLimiter->create('2fa_password_' . $user->getId())->consume()->isAccepted()) {
            $error = 'common.rate_limit_exceeded';
        } elseif (!password_verify($password, $this->userRepository->findById($user->getId())['password'] ?? '')) {
            $error = 'settings.current_password_wrong';
        }

        if ($error !== null) {
            $this->addFlash('error', $this->translator->trans($error));
        }

        return $error === null;
    }
}
