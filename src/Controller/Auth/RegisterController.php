<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Service\EmailService;
use App\Service\SettingsService;
use App\Validator\ValidationHelper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Public UI for account self-registration: the signup form (`/register`) and the
 * post-signup success / resend-verification page (`/register/success`). It validates
 * input, rate-limits and CSRF-protects the form, then delegates account creation to
 * {@see AuthService}; verification emails go through {@see EmailService}. Registration
 * can be disabled globally and email verification toggled, both via {@see SettingsService}.
 * To resist email enumeration, an already-registered address is treated like a fresh
 * signup (same redirect and session state).
 *
 * @see AuthService account creation + verification-token issuance
 * @see PasswordPolicyService breach check applied to the chosen password
 */
class RegisterController extends AbstractController
{
    private const RESEND_COOLDOWN_SECONDS = 60;
    private const MAX_NAME_LENGTH = 100;
    private const MAX_EMAIL_LENGTH = 180;

    public function __construct(
        private AuthService $authService,
        private EmailService $emailService,
        private SettingsService $settingsService,
        private UserRepository $userRepository,
        private RateLimiterFactory $registrationLimiter,
        private TranslatorInterface $translator,
        private \App\Service\PasswordPolicyService $passwordPolicy,
    ) {
    }

    /**
     * Render the signup form (GET) and process it (POST). Reads `email`, `name`,
     * `password`, `password_confirm`, `group`
     * and `_csrf_token` (token id `register`) from the payload; honours the `?group=`
     * slug. Returns the registration-disabled page when signups are off, re-renders
     * the form with field errors on validation failure, and otherwise redirects to
     * `app_register_success`. The IP is rate-limited via the registration limiter.
     */
    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        if (!$this->settingsService->isRegistrationEnabled()) {
            return $this->render('auth/registration_disabled.html.twig');
        }

        // Capture group parameter from URL (e.g., ?group=partners)
        $groupSlug = $request->query->getString('group', '');

        if ($request->isMethod('POST')) {
            $limiter = $this->registrationLimiter->create($request->getClientIp() ?? 'unknown');
            if (!$limiter->consume()->isAccepted()) {
                $this->addFlash('error', $this->translator->trans('common.rate_limit_exceeded'));

                return $this->redirectToRoute('app_register');
            }

            if (!$this->isCsrfTokenValid('register', $request->getPayload()->getString('_csrf_token'))) {
                $this->addFlash('error', 'auth.invalid_csrf');

                return $this->redirectToRoute('app_register');
            }

            $email = trim($request->getPayload()->getString('email'));
            $name = trim($request->getPayload()->getString('name'));
            $password = $request->getPayload()->getString('password');
            $passwordConfirm = $request->getPayload()->getString('password_confirm');
            $groupSlug = $request->getPayload()->getString('group', '');

            $errors = [];

            if ($email === '') {
                $errors['email'] = 'auth.email_required';
            } elseif (mb_strlen($email) > self::MAX_EMAIL_LENGTH) {
                $errors['email'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_EMAIL_LENGTH], 'validators');
            } elseif (!ValidationHelper::isValidEmail($email)) {
                $errors['email'] = 'auth.email_invalid';
            }

            if ($name === '') {
                $errors['name'] = 'auth.name_required';
            } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
                $errors['name'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_NAME_LENGTH], 'validators');
            } elseif (ValidationHelper::containsHtml($name)) {
                $errors['name'] = new TranslatableMessage('validator.string.contains_html', [], 'validators');
            }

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

                return $this->render('auth/register.html.twig', [
                    'errors' => $errors,
                    'email' => $email,
                    'name' => $name,
                    'group' => $groupSlug,
                ]);
            }

            $emailVerificationRequired = $this->settingsService->get('registration.email_verification', '1') === '1';

            try {
                $userId = $this->authService->register($email, $password, $name, $groupSlug ?: null, $emailVerificationRequired, $request->getLocale());
            } catch (\InvalidArgumentException) {
                // Mirror the real-signup session state so the success page and
                // its resend control are identical for an already-registered email.
                if ($emailVerificationRequired) {
                    $session = $request->getSession();
                    $session->set('verification_email', $email);
                    $session->set('verification_sent_at', time());
                }

                return $this->redirectToRoute('app_register_success', [
                    'verification' => '1',
                ]);
            }

            if ($emailVerificationRequired) {
                $token = $this->authService->createEmailVerificationToken($email);
                if ($token !== null) {
                    $this->emailService->sendVerificationEmail($email, $name, $token, $request->getLocale());
                }

                // Store email and timestamp in session for resend functionality
                $session = $request->getSession();
                $session->set('verification_email', $email);
                $session->set('verification_sent_at', time());
            }

            return $this->redirectToRoute('app_register_success', [
                'verification' => $emailVerificationRequired ? '1' : '0',
            ]);
        }

        return $this->render('auth/register.html.twig', [
            'errors' => [],
            'email' => '',
            'name' => '',
            'group' => $groupSlug,
        ]);
    }

    /**
     * Post-signup page (GET) and verification-email resend (POST, CSRF token id
     * `resend_verification`). Resend is gated by a 60-second cooldown and only
     * actually re-sends to a still-`pending` account, but always responds identically
     * (cooldown + success flash) so it cannot reveal whether an address exists.
     */
    #[Route('/register/success', name: 'app_register_success', methods: ['GET', 'POST'])]
    public function success(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        $session = $request->getSession();
        $email = $session->get('verification_email');
        $sentAt = $session->get('verification_sent_at', 0);
        $emailVerificationRequired = $request->query->getString('verification') === '1'
            || $request->getPayload()->getString('verification') === '1';

        // Handle resend request
        if ($request->isMethod('POST') && $email !== null) {
            if (!$this->isCsrfTokenValid('resend_verification', $request->getPayload()->getString('_csrf_token'))) {
                $this->addFlash('error', 'auth.invalid_csrf');

                return $this->redirectToRoute('app_register_success', ['verification' => '1']);
            }

            $now = time();
            $elapsed = $now - $sentAt;

            if ($elapsed < self::RESEND_COOLDOWN_SECONDS) {
                $this->addFlash('error', 'auth.resend_rate_limit');

                return $this->redirectToRoute('app_register_success', ['verification' => '1']);
            }

            // Only actually send when the account is still pending verification...
            $user = $this->userRepository->findByEmail($email);
            if ($user !== null && $user['status'] === 'pending') {
                $token = $this->authService->createEmailVerificationToken($email);
                if ($token !== null) {
                    $locale = $user['language'] ?? 'en';
                    $this->emailService->sendVerificationEmail($user['email'], $user['name'], $token, $locale);
                }
            }

            // ...but always respond identically (cooldown + flash) so the resend control
            // cannot reveal whether the address exists or needs verification.
            $session->set('verification_sent_at', $now);
            $this->addFlash('success', 'auth.resend_verification_sent_success');

            return $this->redirectToRoute('app_register_success', ['verification' => '1']);
        }

        // Calculate remaining cooldown
        $remainingCooldown = 0;
        if ($sentAt > 0) {
            $elapsed = time() - $sentAt;
            if ($elapsed < self::RESEND_COOLDOWN_SECONDS) {
                $remainingCooldown = self::RESEND_COOLDOWN_SECONDS - $elapsed;
            }
        }

        return $this->render('auth/register_success.html.twig', [
            'email_verification_required' => $emailVerificationRequired,
            'can_resend' => $email !== null,
            'remaining_cooldown' => $remainingCooldown,
        ]);
    }
}
