<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\SettingsService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Twig\Environment;

/**
 * Serves a 503 maintenance page when `system.maintenance_mode` is on. Listens
 * on kernel.request at priority 512 (before routing) and lets through `/admin`,
 * `/login`, `/2fa`, `/_*`, the API/`/dnsmgr` surfaces, and any
 * authenticated `ROLE_ADMIN` user, so operators can keep working and external
 * integrations are not broken while the public panel is down.
 */
class MaintenanceSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private SettingsService $settingsService,
        private TokenStorageInterface $tokenStorage,
        private Environment $twig,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the firewall (8), which knows the administrator, and the second factor (7).
            KernelEvents::REQUEST => ['onKernelRequest', 5],
        ];
    }

    /**
     * Serves the 503 maintenance page when maintenance mode is on, unless the
     * path is allow-listed (admin/login/2fa/`/_*`/API/`/dnsmgr`) or the
     * user is an authenticated `ROLE_ADMIN`.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if (!$this->settingsService->getBool('system.maintenance_mode', false)) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();

        // Allow admin access
        if (str_starts_with($path, '/admin')) {
            return;
        }

        // Allow both steps of the login so admins can sign in
        if (str_starts_with($path, '/login') || str_starts_with($path, '/2fa') || str_starts_with($path, '/_')) {
            return;
        }

        // Allow API endpoints (external integrations should not be blocked)
        if (str_starts_with($path, '/api/') || str_starts_with($path, '/dnsmgr')) {
            return;
        }

        // Allow authenticated admins on any page, also while they act as a user
        $token = $this->tokenStorage->getToken();
        if ($token !== null) {
            $user = ($token instanceof SwitchUserToken ? $token->getOriginalToken() : $token)->getUser();
            if ($user instanceof User && in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                return;
            }
        }

        $html = $this->twig->render('bundles/TwigBundle/Exception/maintenance.html.twig');
        $event->setResponse(new Response($html, Response::HTTP_SERVICE_UNAVAILABLE));
    }
}
