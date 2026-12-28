<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Redirects unverified users to the email verification required page.
 *
 * Users with status "pending" (email not verified) are blocked from accessing
 * the panel and redirected to a page asking them to verify their email.
 */
class EmailVerificationRequiredSubscriber implements EventSubscriberInterface
{
    /**
     * Routes that unverified users are allowed to access.
     */
    private const ALLOWED_ROUTES = [
        'app_email_verification_required',
        'app_resend_verification_authenticated',
        'app_verify_email',
        'app_logout',
        'app_login',
        'app_register',
        'app_register_success',
        'app_forgot_password',
        'app_reset_password',
        'app_resend_verification',
    ];

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Priority must be lower than FirewallListener (8) to run after authentication
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 6],
        ];
    }

    /**
     * Redirects a `pending` (unverified-email) user to the verification-required
     * page, except on the allow-listed auth routes and asset/profiler paths.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        if ($token === null) {
            return;
        }

        $user = $token->getUser();
        if (!$user instanceof User) {
            return;
        }

        // Only check users with "pending" status (unverified email)
        if ($user->getStatus() !== 'pending') {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');

        // Skip for allowed routes
        if ($route !== null && \in_array($route, self::ALLOWED_ROUTES, true)) {
            return;
        }

        // Skip for assets, profiler, etc.
        $pathInfo = $request->getPathInfo();
        if (str_starts_with($pathInfo, '/_') || str_starts_with($pathInfo, '/assets')) {
            return;
        }

        // Redirect to email verification required page
        $event->setResponse(
            new RedirectResponse($this->urlGenerator->generate('app_email_verification_required'))
        );
    }
}
