<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\Service\NotificationService;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the current user's unread-notification count to templates as
 * `unread_notification_count()` (for the navbar badge); returns 0 for guests.
 *
 * @see NotificationService unread count source
 */
class NotificationExtension extends AbstractExtension
{
    public function __construct(
        private NotificationService $notificationService,
        private Security $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('unread_notification_count', $this->getUnreadNotificationCount(...)),
        ];
    }

    /**
     * `unread_notification_count` function: the current user's unread-notification
     * count for the navbar badge; returns 0 for guests.
     */
    public function getUnreadNotificationCount(): int
    {
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            return 0;
        }

        return $this->notificationService->countUnread($user->getId());
    }
}
