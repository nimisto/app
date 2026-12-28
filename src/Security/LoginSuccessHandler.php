<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\TwoFactorService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * Post-login redirect handler for the `main` (form-login) firewall. On success it
 * either diverts to 2FA
 * verification or records the login and forwards on. When 2FA is enabled the
 * `last_login` write and the redirect to the dashboard are deferred until the second
 * factor is verified (see {@see \App\Controller\Auth\TwoFactorController}); the
 * client IP is stashed in the session for that deferred write.
 *
 * @see UserRepository::updateLastLogin() the recorded login timestamp/IP
 * @see \App\Controller\Auth\TwoFactorController completes a deferred 2FA login
 */
class LoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private UserRepository $userRepository,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Redirect after a successful password check: to `app_two_factor_verify` when 2FA
     * is enabled, otherwise to the saved target path or `app_dashboard`.
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $user = $token->getUser();

        if ($user instanceof User) {
            TwoFactorService::forgetVerification($request->getSession());

            if ($user->isTwoFactorEnabled()) {
                // Defer last_login update until 2FA verification completes
                $request->getSession()->set('_pending_login_ip', $request->getClientIp() ?? '0.0.0.0');
                return new RedirectResponse($this->urlGenerator->generate('app_two_factor_verify'));
            }

            $this->userRepository->updateLastLogin(
                $user->getId(),
                $request->getClientIp() ?? '0.0.0.0',
            );
        }

        $targetPath = $request->getSession()->get('_security.main.target_path');

        if ($targetPath) {
            $request->getSession()->remove('_security.main.target_path');
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->urlGenerator->generate('app_dashboard'));
    }
}
