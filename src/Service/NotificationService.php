<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\NotificationRepository;
use App\Repository\UserRepository;

/**
 * Creates and reads in-app (bell-icon) notifications stored in the
 * `notifications` table. Pre-rendered: callers pass the already-translated
 * `title`/`message`, so the locale is fixed at write time. Distinct from
 * EmailService (out-of-band email) and AuditLogService (operator audit trail).
 *
 * @see NotificationRepository `notifications` row shape (see findByUserId())
 * @see EmailService transactional email side of user-facing messaging
 */
class NotificationService
{
    public function __construct(
        private NotificationRepository $notificationRepository,
        private UserRepository $userRepository,
    ) {
    }

    /**
     * Store one notification for a user and return its id.
     *
     * @param string $type  severity/category tag (`info`, `warning`, `security`, ...) used only for the icon/colour
     * @param string $title already-translated heading
     * @param string $message already-translated body
     */
    public function notify(int $userId, string $type, string $title, string $message): int
    {
        return $this->notificationRepository->create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Fan one notification out to every admin user (operator alerts). The
     * `notification.admin.*` keys live only in en/ru – see docs/guides/05-translation-guidelines.md.
     */
    public function notifyAdmins(string $type, string $title, string $message): void
    {
        $adminIds = $this->userRepository->findAdminIds();

        foreach ($adminIds as $adminId) {
            $this->notify($adminId, $type, $title, $message);
        }
    }

    /**
     * Page of the user's notifications, newest first.
     *
     * @return list<array<string, mixed>> each entry is a `notifications` row – see NotificationRepository::findByUserId()
     */
    public function getNotificationsForUser(int $userId, int $limit = 50, int $offset = 0): array
    {
        return $this->notificationRepository->findByUserId($userId, $limit, $offset);
    }

    /** Total number of notifications a user has. */
    public function countByUser(int $userId): int
    {
        return $this->notificationRepository->countByUserId($userId);
    }

    /** Number of unread notifications, for the bell-icon badge. */
    public function countUnread(int $userId): int
    {
        return $this->notificationRepository->countUnreadByUserId($userId);
    }

    /** Mark a single notification read, scoped to its owner so users can only touch their own. */
    public function markRead(int $id, int $userId): void
    {
        $this->notificationRepository->markRead($id, $userId);
    }

    /** Mark all of the user's notifications read. */
    public function markAllRead(int $userId): void
    {
        $this->notificationRepository->markAllReadForUser($userId);
    }
}
