<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\TwoFactorService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Enforces the second authentication factor. On kernel.request, right after the
 * firewall, a user who has 2FA enabled but has not yet passed it in this session
 * is redirected to the verification page. An administrator acting as a user is
 * asked for their own factor, not for the user's. Exempts the auth/verification routes, the API/`/dnsmgr` and asset
 * prefixes, and `pending` (unverified-email) accounts.
 *
 * @see \App\Service\TwoFactorService::isVerified() the proof in the session
 */
class TwoFactorSubscriber implements EventSubscriberInterface
{
    private const ALLOWED_ROUTES = [
        'app_two_factor_verify',
        'app_login',
        'app_logout',
        'app_register',
        'app_forgot_password',
        'app_reset_password',
    ];

    private const ALLOWED_PREFIXES = [
        '/api/',
        '/dnsmgr',
        '/_profiler',
        '/_wdt',
        '/assets/',
        '/build/',
    ];

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Below the firewall (8): before it there is no user, and every page passes.
        return [
            KernelEvents::REQUEST => [['onKernelRequest', 7]],
        ];
    }

    /**
     * Redirects an authenticated 2FA-enabled user who has not yet passed 2FA in
     * this session to the verification page; exempts the allow-listed auth
     * routes, API/asset prefixes, and `pending` accounts.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();

        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return;
            }
        }

        $route = $request->attributes->get('_route');
        if ($route !== null && in_array($route, self::ALLOWED_ROUTES, true)) {
            return;
        }

        $user = TwoFactorService::accountToVerify($this->tokenStorage->getToken());
        if ($user === null) {
            return;
        }

        if ($user->getStatus() === 'pending') {
            return;
        }

        if (!$user->isTwoFactorEnabled()) {
            return;
        }

        if (TwoFactorService::isVerified($request->getSession(), $user->getId())) {
            return;
        }

        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate('app_two_factor_verify')
        ));
    }
}
