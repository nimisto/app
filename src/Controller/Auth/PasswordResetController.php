<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Service\EmailService;
use App\Validator\ValidationHelper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Public UI for the password-reset flow: request a reset link (`/password/forgot`)
 * and set a new password from a tokened link (`/password/reset/{token}`). Both steps
 * are CSRF-protected and the request step is rate-limited; token issuance, expiry, and
 * consumption live in {@see AuthService}, the email in {@see EmailService}. The request
 * step always reports success to resist email enumeration.
 *
 * @see AuthService createPasswordResetToken() / resetPassword()
 * @see PasswordPolicyService breach check applied to the new password
 */
class PasswordResetController extends AbstractController
{
    public function __construct(
        private AuthService $authService,
        private EmailService $emailService,
        private UserRepository $userRepository,
        private RateLimiterFactory $passwordResetLimiter,
        private TranslatorInterface $translator,
        private \App\Service\PasswordPolicyService $passwordPolicy,
    ) {
    }

    /**
     * Render the request form (GET) and process it (POST). Reads `email` and
     * `_csrf_token` (token id `forgot_password`); rate-limited per IP. Always
     * redirects to login with a success flash regardless of whether the email exists.
     */
    #[Route('/password/forgot', name: 'app_forgot_password', methods: ['GET', 'POST'])]
    public function forgot(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        if ($request->isMethod('POST')) {
            $limiter = $this->passwordResetLimiter->create($request->getClientIp() ?? 'unknown');
            if (!$limiter->consume()->isAccepted()) {
                $this->addFlash('error', $this->translator->trans('common.rate_limit_exceeded'));

                return $this->redirectToRoute('app_forgot_password');
            }

            if (!$this->isCsrfTokenValid('forgot_password', $request->getPayload()->getString('_csrf_token'))) {
                $this->addFlash('error', 'auth.invalid_csrf');

                return $this->redirectToRoute('app_forgot_password');
            }

            $email = trim($request->getPayload()->getString('email'));

            if ($email !== '') {
                $token = $this->authService->createPasswordResetToken($email);

                if ($token !== null) {
                    $user = $this->userRepository->findByEmail($email);
                    if ($user !== null) {
                        $this->emailService->sendPasswordResetEmail(
                            $user['email'],
                            $user['name'],
                            $token,
                            $user['language'] ?? 'en',
                        );
                    }
                }
            }

            // Always show success to prevent email enumeration
            $this->addFlash('success', 'auth.reset_link_sent');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('auth/forgot_password.html.twig');
    }

    /**
     * Render the new-password form (GET) and apply it (POST). Reads `password`,
     * `password_confirm` and `_csrf_token` (token id `reset_password`); the `{token}`
     * route placeholder is the reset token. Re-renders with errors on weak/mismatched
     * passwords, redirects to forgot-password on an invalid/expired token, otherwise
     * redirects to login with a success flash.
     */
    #[Route('/password/reset/{token}', name: 'app_reset_password', methods: ['GET', 'POST'])]
    public function reset(Request $request, string $token): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('reset_password', $request->getPayload()->getString('_csrf_token'))) {
                $this->addFlash('error', 'auth.invalid_csrf');

                return $this->redirectToRoute('app_reset_password', ['token' => $token]);
            }

            $password = $request->getPayload()->getString('password');
            $passwordConfirm = $request->getPayload()->getString('password_confirm');

            $errors = [];

            if ($password === '') {
                $errors['password'] = 'auth.password_required';
            } else {
                $passwordCheck = ValidationHelper::validatePasswordStrength($password);
                if ($passwordCheck !== true) {
                    $errors['password'] = new TranslatableMessage($passwordCheck, [], 'validators');
                } elseif ($this->passwordPolicy->isCompromised($password)) {
                    $errors['password'] = new TranslatableMessage('validator.password.too_common', [], 'validators');
                }
            }

            if ($password !== $passwordConfirm) {
                $errors['password_confirm'] = 'auth.passwords_do_not_match';
            }

            if ($errors !== []) {
                $this->addFlash('error', 'common.validation_failed');

                return $this->render('auth/reset_password.html.twig', [
                    'token' => $token,
                    'errors' => $errors,
                ]);
            }

            $success = $this->authService->resetPassword($token, $password);

            if (!$success) {
                $this->addFlash('error', 'auth.reset_token_invalid');

                return $this->redirectToRoute('app_forgot_password');
            }

            $this->addFlash('success', 'auth.password_reset_success');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('auth/reset_password.html.twig', [
            'token' => $token,
            'errors' => [],
        ]);
    }
}
