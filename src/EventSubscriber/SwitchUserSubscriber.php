<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\AuditLogService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

/**
 * Guard and audit trail for admin impersonation. On Symfony's SwitchUserEvent it
 * refuses a start that did not come from the panel's own form or that aims at an
 * administrator, then writes an `admin.switch_user.start` / `admin.switch_user.exit`
 * audit-log entry (with the target user and IP) and an application-log notice.
 *
 * @see AuditLogService the audit-trail writer
 */
final class SwitchUserSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly LoggerInterface $logger,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SwitchUserEvent::class => 'onSwitchUser',
        ];
    }

    /**
     * Writes an audit-log entry and application-log notice for an impersonation
     * start or exit, after refusing a start that is not allowed.
     *
     * @throws AccessDeniedException for a start without a valid form token, or as another administrator
     */
    public function onSwitchUser(SwitchUserEvent $event): void
    {
        $targetUser = $event->getTargetUser();
        $request = $event->getRequest();

        // On the way back the event carries the administrator's own token.
        $isExit = !$event->getToken() instanceof SwitchUserToken;

        if (!$isExit) {
            $this->assertMayStart($request, $targetUser);
        }

        $targetUserId = null;
        $targetEmail = null;

        if ($targetUser instanceof User) {
            $targetUserId = $targetUser->getId();
            $targetEmail = $targetUser->getEmail();
        }

        $action = $isExit ? 'admin.switch_user.exit' : 'admin.switch_user.start';

        $this->auditLogService->logAction(
            $action,
            'user',
            $targetUserId !== null ? (string) $targetUserId : null,
            [
                'target_email' => $targetEmail,
                'ip' => $request->getClientIp(),
            ],
        );

        $this->logger->notice('Admin user impersonation: {action}', [
            'action' => $action,
            'target_user_id' => $targetUserId,
            'target_email' => $targetEmail,
            'ip' => $request->getClientIp(),
        ]);
    }

    /**
     * Symfony starts a switch on any request that carries `_switch_user`, a link included:
     * one from outside could put an administrator into somebody else's account unnoticed.
     */
    private function assertMayStart(Request $request, UserInterface $target): void
    {
        $token = new CsrfToken('impersonate', $request->request->getString('_token'));

        if (!$request->isMethod('POST') || !$this->csrfTokenManager->isTokenValid($token)) {
            throw new AccessDeniedException('Impersonation starts from the user list only.');
        }

        if (in_array('ROLE_ADMIN', $target->getRoles(), true)) {
            throw new AccessDeniedException('An administrator cannot act as another administrator.');
        }
    }
}
