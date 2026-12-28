<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Service\SettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Panel UI for the form-login firewall: renders the login page (`/login`) and declares
 * the logout route (`/logout`). The actual credential check, CSRF, throttling and
 * post-login redirect are handled by Symfony on the `main` firewall, not by this
 * controller (see `config/packages/security.yaml` and {@see \App\Security\LoginSuccessHandler}).
 *
 * @see \App\Security\LoginSuccessHandler post-login redirect / 2FA branch
 */
class LoginController extends AbstractController
{
    /**
     * Render the login form, pre-filled with the last submitted email and any
     * authentication error. The POST is consumed by the firewall, not this action;
     * an already-authenticated user is redirected to the dashboard.
     */
    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authenticationUtils, SettingsService $settingsService): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('auth/login.html.twig', [
            'last_email' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'registration_enabled' => $settingsService->isRegistrationEnabled(),
        ]);
    }

    /**
     * Logout route placeholder – never executes; the `main` firewall's logout key
     * intercepts it.
     *
     * @throws \LogicException always, if reached (it should not be)
     */
    #[Route('/logout', name: 'app_logout', methods: ['GET'])]
    public function logout(): never
    {
        throw new \LogicException('This method is intercepted by the logout key on the firewall.');
    }
}
