<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * DBAL access to the `webhooks` table: lookups by user, id, and owner-scoped id,
 * the active-subscribers query that drives dispatch, plus create / update /
 * delete and the failure-counter / activation bookkeeping the delivery worker
 * relies on. `secret_encrypted` holds the signing secret encrypted (not hashed)
 * via {@see \App\Service\CredentialEncryptionService}, and `events` is raw JSON;
 * WebhookService decodes `events` for callers.
 *
 * @see \App\Service\WebhookService consumer that decodes `events` and adds `public_id`
 * @see \App\Service\CredentialEncryptionService secret encryption
 */
class WebhookRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * All of a user's webhooks, newest first. Each entry is a `webhooks` row –
     * see {@see findById()} for the column shape.
     *
     * @return list<array<string, mixed>> `webhooks` rows
     */
    public function findByUserId(int $userId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM webhooks WHERE user_id = :user_id ORDER BY created_at DESC',
            ['user_id' => $userId],
        );
    }

    /**
     * One webhook by id. The canonical `webhooks` row shape for the subsystem.
     *
     * @return array{
     *     id: int,
     *     user_id: int,
     *     url: string,
     *     secret_encrypted: string,
     *     secret_prefix: string,
     *     events: string,
     *     description: string|null,
     *     is_active: int,
     *     last_triggered_at: string|null,
     *     failure_count: int,
     *     created_at: string,
     *     updated_at: string
     * }|null `events` is raw JSON; `secret_encrypted` is the signing secret encrypted (not hashed) via CredentialEncryptionService, never exposed raw. See docs/architecture/02-database-schema.md
     */
    public function findById(int $id): ?array
    {
        /** @var array{id: int, user_id: int, url: string, secret_encrypted: string, secret_prefix: string, events: string, description: string|null, is_active: int, last_triggered_at: string|null, failure_count: int, created_at: string, updated_at: string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM webhooks WHERE id = :id',
            ['id' => $id],
        );

        return $row ?: null;
    }

    /**
     * One webhook by id scoped to its owner (every panel/API mutation path);
     * null when absent or not owned.
     *
     * @return array<string, mixed>|null a `webhooks` row – see {@see findById()}
     */
    public function findByIdAndUserId(int $id, int $userId): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM webhooks WHERE id = :id AND user_id = :user_id',
            ['id' => $id, 'user_id' => $userId],
        ) ?: null;
    }

    /**
     * Active webhooks for a user whose `events` JSON contains the given type –
     * the dispatch fan-out query.
     *
     * @return list<array<string, mixed>> `webhooks` rows – see {@see findById()}
     */
    public function findActiveByUserIdAndEventType(int $userId, string $eventType): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM webhooks WHERE user_id = :user_id AND is_active = 1 AND JSON_CONTAINS(events, :event_type)',
            ['user_id' => $userId, 'event_type' => json_encode($eventType)],
        );
    }

    /**
     * Insert a webhook and return its id.
     *
     * @param array<string, mixed> $data column => value (`events` as a JSON string, `secret_encrypted` pre-encrypted)
     */
    public function create(array $data): int
    {
        $this->connection->insert('webhooks', $data);

        return (int) $this->connection->lastInsertId();
    }

    /** @param array<string, mixed> $data column => value to write */
    public function update(int $id, array $data): void
    {
        $this->connection->update('webhooks', $data, ['id' => $id]);
    }

    /**
     * Permanently delete a webhook by id.
     */
    public function delete(int $id): void
    {
        $this->connection->delete('webhooks', ['id' => $id]);
    }

    /**
     * Number of webhooks a user owns (enforces the per-user webhook quota).
     */
    public function countByUserId(int $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM webhooks WHERE user_id = :user_id',
            ['user_id' => $userId],
        );
    }

    /**
     * Bump `failure_count` by one after a failed delivery (the worker
     * auto-deactivates once it crosses the threshold).
     */
    public function incrementFailureCount(int $id): void
    {
        $this->connection->executeStatement(
            'UPDATE webhooks SET failure_count = failure_count + 1, updated_at = :now WHERE id = :id',
            ['id' => $id, 'now' => $this->now()],
        );
    }

    /**
     * Zero `failure_count` after a successful delivery.
     */
    public function resetFailureCount(int $id): void
    {
        $this->connection->update('webhooks', [
            'failure_count' => 0,
            'updated_at' => $this->now(),
        ], ['id' => $id]);
    }

    /**
     * Set `is_active = 0` (the worker disables a webhook after too many failures).
     */
    public function deactivate(int $id): void
    {
        $this->connection->update('webhooks', [
            'is_active' => 0,
            'updated_at' => $this->now(),
        ], ['id' => $id]);
    }

    /**
     * Stamp `last_triggered_at` to now (UTC) when the webhook fires.
     */
    public function updateLastTriggered(int $id): void
    {
        $this->connection->update('webhooks', [
            'last_triggered_at' => $this->now(),
        ], ['id' => $id]);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
