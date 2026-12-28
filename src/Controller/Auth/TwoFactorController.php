<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Repository\UserRepository;
use App\Service\TwoFactorService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The login second-factor step (`/2fa/verify`): shown after a successful password
 * check when the account has 2FA enabled, before the session is fully trusted. It
 * verifies a TOTP code (with replay protection) or a single-use recovery code via
 * {@see TwoFactorService}, then completes the deferred `last_login` write and
 * redirects on. Enrolment and management of 2FA live in the Settings 2FA controller,
 * not here.
 *
 * @see TwoFactorService verifyCodeWithReplayGuard() / verifyRecoveryCode()
 * @see \App\Security\LoginSuccessHandler defers the login here when 2FA is enabled
 */
class TwoFactorController extends AbstractController
{
    public function __construct(
        private TwoFactorService $twoFactorService,
        private UserRepository $userRepository,
        private TranslatorInterface $translator,
        private TokenStorageInterface $tokenStorage,
        #[Autowire(service: 'limiter.two_factor')]
        private RateLimiterFactory $twoFactorLimiter,
    ) {
    }

    /**
     * Render the 2FA challenge (GET) and verify it (POST). Reads `code`,
     * `use_recovery` and `_csrf_token` (token id `two_factor_verify`); throttled per
     * user, not per IP. On success marks the session as verified,
     * migrates the session id, completes the deferred `last_login` write, and redirects
     * to the saved target path or the dashboard; on failure flashes an error and
     * re-renders. Redirects straight to the dashboard if 2FA is not enabled or already
     * verified.
     */
    #[Route('/2fa/verify', name: 'app_two_factor_verify', methods: ['GET', 'POST'])]
    public function verify(Request $request): Response
    {
        $user = TwoFactorService::accountToVerify($this->tokenStorage->getToken());

        if ($user === null || !$user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('app_dashboard');
        }

        if (TwoFactorService::isVerified($request->getSession(), $user->getId())) {
            return $this->redirectToRoute('app_dashboard');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('two_factor_verify', $request->request->getString('_csrf_token'))) {
                $this->addFlash('error', $this->translator->trans('common.csrf_error'));

                return $this->redirectToRoute('app_two_factor_verify');
            }

            // Throttle per user, not per IP+user, so IP rotation cannot buy a fresh budget.
            $limiter = $this->twoFactorLimiter->create('2fa_' . $user->getId());
            if (false === $limiter->consume(1)->isAccepted()) {
                $this->addFlash('error', $this->translator->trans('two_factor.too_many_attempts'));

                return $this->redirectToRoute('app_two_factor_verify');
            }

            $code = $request->request->getString('code');
            $useRecovery = $request->request->getBoolean('use_recovery');

            $userData = $this->userRepository->findById($user->getId());
            if ($userData === null) {
                return $this->redirectToRoute('app_login');
            }

            // The stored secret is encrypted at rest – decrypt before verifying.
            $secret = $this->twoFactorService->decryptSecret($userData['two_factor_secret'] ?? '');

            if ($useRecovery) {
                $valid = $this->twoFactorService->verifyRecoveryCode($user->getId(), $code);
            } else {
                // Replay protection – reject a code whose time step was already used.
                $lastStep = isset($userData['two_factor_last_used_step'])
                    ? (int) $userData['two_factor_last_used_step']
                    : null;
                $matchedStep = $secret !== ''
                    ? $this->twoFactorService->verifyCodeWithReplayGuard($secret, $code, $lastStep)
                    : null;
                $valid = $matchedStep !== null;

                if ($valid) {
                    $this->userRepository->update($user->getId(), ['two_factor_last_used_step' => $matchedStep]);
                }
            }

            if ($valid) {
                $limiter->reset();
                TwoFactorService::markVerified($request->getSession(), $user->getId());
                $request->getSession()->migrate();

                // Complete deferred last_login update after successful 2FA
                $pendingIp = $request->getSession()->get('_pending_login_ip');
                if ($pendingIp !== null) {
                    $this->userRepository->updateLastLogin($user->getId(), $pendingIp);
                    $request->getSession()->remove('_pending_login_ip');
                }

                $targetPath = $request->getSession()->get('_security.main.target_path');
                if ($targetPath) {
                    $request->getSession()->remove('_security.main.target_path');

                    return $this->redirect($targetPath);
                }

                return $this->redirectToRoute('app_dashboard');
            }

            $this->addFlash('error', $this->translator->trans('two_factor.invalid_code'));
        }

        return $this->render('auth/two_factor_verify.html.twig');
    }
}
