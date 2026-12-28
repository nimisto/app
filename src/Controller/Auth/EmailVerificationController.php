<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Service\EmailService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Email-verification UI: the link consumed from the verification email
 * (`/verify-email/{token}`), the "verification required" gate for a logged-in but
 * still-`pending` account (`/email-verification-required` + its resend), and the
 * public resend form for logged-out users (`/resend-verification`). Token issuance and
 * verification live in {@see AuthService}; emails in {@see EmailService}. Resends are
 * rate-limited (1/min) and public resend always reports success to resist enumeration.
 *
 * @see AuthService createEmailVerificationToken() / verifyEmail()
 */
class EmailVerificationController extends AbstractController
{
    public function __construct(
        private AuthService $authService,
        private EmailService $emailService,
        private UserRepository $userRepository,
        #[Autowire(service: 'limiter.resend_verification')]
        private RateLimiterFactory $resendVerificationLimiter,
    ) {
    }

    /**
     * Gate page for a logged-in `pending` account: shows the "verify your email"
     * notice with the remaining resend cooldown. Redirects to login if not
     * authenticated, or to the dashboard once the account is no longer `pending`.
     */
    #[Route('/email-verification-required', name: 'app_email_verification_required', methods: ['GET'])]
    public function verificationRequired(): Response
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            return $this->redirectToRoute('app_login');
        }

        // If already verified, redirect to dashboard
        if ($user->getStatus() !== 'pending') {
            return $this->redirectToRoute('app_dashboard');
        }

        // Check rate limiter for remaining cooldown
        $limiter = $this->resendVerificationLimiter->create($user->getEmail());
        $limit = $limiter->consume(0);
        $remainingCooldown = 0;

        if (!$limit->isAccepted()) {
            $retryAfter = $limit->getRetryAfter();
            if ($retryAfter !== null) {
                $remainingCooldown = $retryAfter->getTimestamp() - time();
            }
        }

        return $this->render('auth/email_verification_required.html.twig', [
            'email' => $user->getEmail(),
            'remaining_cooldown' => max(0, $remainingCooldown),
        ]);
    }

    /**
     * Resend the verification email to the logged-in `pending` user. Reads
     * `_csrf_token` (token id `resend_verification`); rate-limited (1/min per email).
     * Redirects back to the gate page with a flash.
     */
    #[Route('/email-verification-required/resend', name: 'app_resend_verification_authenticated', methods: ['POST'])]
    public function resendAuthenticated(Request $request): Response
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            return $this->redirectToRoute('app_login');
        }

        if ($user->getStatus() !== 'pending') {
            return $this->redirectToRoute('app_dashboard');
        }

        if (!$this->isCsrfTokenValid('resend_verification', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('app_email_verification_required');
        }

        // Rate limiting
        $limiter = $this->resendVerificationLimiter->create($user->getEmail());
        if (!$limiter->consume()->isAccepted()) {
            $this->addFlash('error', 'auth.resend_rate_limit');

            return $this->redirectToRoute('app_email_verification_required');
        }

        // Send verification email
        $token = $this->authService->createEmailVerificationToken($user->getEmail());
        if ($token !== null) {
            $this->emailService->sendVerificationEmail(
                $user->getEmail(),
                $user->getName(),
                $token,
                $user->getLanguage(),
            );
        }

        $this->addFlash('success', 'auth.resend_verification_sent_success');

        return $this->redirectToRoute('app_email_verification_required');
    }

    /**
     * Consume a verification link: the `{token}` placeholder is verified via
     * {@see AuthService::verifyEmail()}; on success it sends the welcome email and
     * flashes success, otherwise flashes an invalid-token error. Always redirects to
     * login.
     */
    #[Route('/verify-email/{token}', name: 'app_verify_email', methods: ['GET'])]
    public function verify(string $token): Response
    {
        $tokenHash = hash('sha256', $token);
        $user = $this->userRepository->findByVerificationToken($tokenHash);

        $success = $this->authService->verifyEmail($token);

        if ($success && $user !== null) {
            $locale = $user['language'] ?? 'en';
            $this->emailService->sendWelcomeEmail($user['email'], $user['name'], $locale);
            $this->addFlash('success', 'auth.email_verified');
        } else {
            $this->addFlash('error', 'auth.verification_token_invalid');
        }

        return $this->redirectToRoute('app_login');
    }

    /**
     * Public resend form for logged-out users (GET) and its submission (POST). Reads
     * `email` and `_csrf_token` (token id `resend_verification`); rate-limited (1/min
     * per email). Re-renders with a field error on a missing/invalid email; on a valid
     * email always flashes success (only actually sending to a `pending` account) to
     * resist enumeration.
     */
    #[Route('/resend-verification', name: 'app_resend_verification', methods: ['GET', 'POST'])]
    public function resend(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('resend_verification', $request->getPayload()->getString('_csrf_token'))) {
                $this->addFlash('error', 'auth.invalid_csrf');

                return $this->redirectToRoute('app_resend_verification');
            }

            $email = trim($request->getPayload()->getString('email'));

            if ($email === '') {
                return $this->render('auth/resend_verification.html.twig', [
                    'errors' => ['email' => 'auth.email_required'],
                    'email' => $email,
                ]);
            }

            if (!filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                return $this->render('auth/resend_verification.html.twig', [
                    'errors' => ['email' => 'auth.email_invalid'],
                    'email' => $email,
                ]);
            }

            // Rate limiting: 1 request per minute per email
            $limiter = $this->resendVerificationLimiter->create($email);
            if (!$limiter->consume()->isAccepted()) {
                return $this->render('auth/resend_verification.html.twig', [
                    'errors' => ['email' => 'auth.resend_rate_limit'],
                    'email' => $email,
                ]);
            }

            // Find user and check if they need verification
            $user = $this->userRepository->findByEmail($email);

            if ($user !== null && $user['status'] === 'pending') {
                $token = $this->authService->createEmailVerificationToken($email);
                if ($token !== null) {
                    $locale = $user['language'] ?? 'en';
                    $this->emailService->sendVerificationEmail($user['email'], $user['name'], $token, $locale);
                }
            }

            // Always show success message to prevent email enumeration
            $this->addFlash('success', 'auth.resend_verification_sent');

            return $this->redirectToRoute('app_resend_verification');
        }

        return $this->render('auth/resend_verification.html.twig', [
            'errors' => [],
            'email' => '',
        ]);
    }
}
