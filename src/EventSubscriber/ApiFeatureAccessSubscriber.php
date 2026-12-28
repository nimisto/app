<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\UserGroupService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces the `api_access` feature on the whole REST v1 surface
 * (`/api/v1/**`), per request. A Bearer key must belong to
 * an account whose user group grants the feature - not merely to an account that
 * once had it. Admins are exempt, as with every feature.
 *
 * This mirrors the legacy ISPmanager channel, which has always been checked on
 * every request rather than only at login ({@see
 * \App\Controller\Api\Compat\CompatController::dispatch()}): a key issued while
 * the group still granted API access must stop working when it no longer does,
 * and revocation stays a user action - nothing here touches `api_keys`.
 *
 * Deliberately **not** part of {@see \App\Security\ApiKeyAuthenticator}:
 * presenting a valid key is authentication (401 when it fails), holding the
 * capability is authorization (403 when it fails). Keeping them apart means a
 * refusal renders in the v1 error envelope with `code: forbidden`, which is the
 * same vocabulary {@see \App\Controller\Api\V1\AbstractApiController::forbidden()}
 * uses for a missing scope, instead of looking like a credentials failure.
 *
 * Listens on `kernel.controller` (not `kernel.request`) because the firewall
 * authenticates at `kernel.request` priority 8: the token only exists once the
 * controller has been resolved, and short-circuiting there still runs before the
 * action.
 *
 * @see UserGroupService::hasFeature() the live lookup
 * @see \App\Controller\Api\V1\AccountController::createKey() the same gate, repeated on key minting
 */
class ApiFeatureAccessSubscriber implements EventSubscriberInterface
{
    /**
     * The refusal message. Identical to the compat channel's wording so both
     * machine surfaces name the same reason.
     */
    private const MESSAGE = 'API access is not enabled for this account.';

    public function __construct(
        private Security $security,
        private UserGroupService $userGroupService,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => ['onKernelController', 0],
        ];
    }

    /**
     * Short-circuits a `/api/v1/**` request whose account is not entitled to the
     * REST API with a 403 `forbidden` in the v1 envelope; no-op for other paths,
     * for admins, and for unauthenticated requests (the firewall answers those
     * with a 401 before this ever runs).
     */
    public function onKernelController(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/v1')) {
            return;
        }

        $user = $this->security->getUser();

        if (!$user instanceof User || $user->isAdmin()) {
            return;
        }

        if ($this->userGroupService->hasFeature($user->getId(), 'api_access')) {
            return;
        }

        $event->setController(static fn(): JsonResponse => new JsonResponse([
            'status' => 'error',
            'error' => [
                'code' => 'forbidden',
                'message' => self::MESSAGE,
            ],
        ], Response::HTTP_FORBIDDEN));
    }
}
