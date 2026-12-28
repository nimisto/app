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
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Force-logs-out an authenticated user whose status, or that of the administrator
 * acting as them, turned `suspended` or `deleted` while the session was live: clears
 * the token, invalidates the session, and redirects to login. Listens on
 * kernel.request (priority -10, so after the firewall has populated the token).
 */
class AccountStatusSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', -10],
        ];
    }

    /**
     * Logs out and redirects to login when the live session's user has become
     * `suspended` or `deleted`; otherwise lets the request continue.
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
        $administrator = $token instanceof SwitchUserToken ? $token->getOriginalToken()->getUser() : null;

        if (self::isBlocked($user) || self::isBlocked($administrator)) {
            // Clear the security token
            $this->tokenStorage->setToken(null);

            // Invalidate the session
            $request = $event->getRequest();
            if ($request->hasSession()) {
                $request->getSession()->invalidate();
            }

            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_login')));
        }
    }

    private static function isBlocked(?UserInterface $user): bool
    {
        return $user instanceof User && in_array($user->getStatus(), ['suspended', 'deleted'], true);
    }
}
