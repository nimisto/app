<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * DBAL access to the `notifications` table: create, the user's paginated feed,
 * total/unread counts, and the mark-read writes (single and bulk, owner-scoped).
 *
 * @see \App\Service\NotificationService the only consumer
 */
class NotificationRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Insert a notification and return its id.
     *
     * @param array<string, mixed> $data column => value (`title`/`message` already translated)
     */
    public function create(array $data): int
    {
        $this->connection->insert('notifications', $data);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Page of a user's notifications, newest first. The canonical
     * `notifications` row shape.
     *
     * @return list<array{
     *     id: int,
     *     user_id: int,
     *     type: string,
     *     title: string,
     *     message: string,
     *     read_at: string|null,
     *     created_at: string
     * }> `read_at` null while unread. See docs/architecture/02-database-schema.md
     */
    public function findByUserId(int $userId, int $limit = 50, int $offset = 0): array
    {
        /** @var list<array{id: int, user_id: int, type: string, title: string, message: string, read_at: string|null, created_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            sprintf(
                'SELECT * FROM notifications WHERE user_id = :user_id ORDER BY created_at DESC LIMIT %d OFFSET %d',
                $limit,
                $offset,
            ),
            ['user_id' => $userId]
        );

        return $rows;
    }

    /**
     * Total number of a user's notifications (drives the feed pagination).
     */
    public function countByUserId(int $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id',
            ['user_id' => $userId]
        );
    }

    /**
     * Number of a user's unread notifications (`read_at IS NULL`) – the badge count.
     */
    public function countUnreadByUserId(int $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND read_at IS NULL',
            ['user_id' => $userId]
        );
    }

    /**
     * Stamp `read_at` (UTC) on one of the user's still-unread notifications;
     * owner-scoped, so a non-owner or already-read row is a no-op.
     */
    public function markRead(int $id, int $userId): void
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $this->connection->executeStatement(
            'UPDATE notifications SET read_at = :now WHERE id = :id AND user_id = :user_id AND read_at IS NULL',
            ['now' => $now, 'id' => $id, 'user_id' => $userId]
        );
    }

    /**
     * Stamp `read_at` (UTC) on every still-unread notification for the user.
     */
    public function markAllReadForUser(int $userId): void
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $this->connection->executeStatement(
            'UPDATE notifications SET read_at = :now WHERE user_id = :user_id AND read_at IS NULL',
            ['now' => $now, 'user_id' => $userId]
        );
    }
}
