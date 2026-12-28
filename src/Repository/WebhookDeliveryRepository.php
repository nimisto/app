<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * DBAL access to the `webhook_deliveries` table: the per-webhook delivery log
 * read for the panel, the due-and-pending queue read the delivery worker
 * drains, per-attempt status writes, and the retention purge. `payload` is
 * stored as raw JSON (the exact body that is signed and sent).
 *
 * @see \App\Service\WebhookDeliveryService consumer of findPendingDeliveries() / update()
 */
class WebhookDeliveryRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Insert a delivery and return its id.
     *
     * @param array<string, mixed> $data column => value (`payload` as a JSON string)
     */
    public function create(array $data): int
    {
        $this->connection->insert('webhook_deliveries', $data);

        return (int) $this->connection->lastInsertId();
    }

    /** @param array<string, mixed> $data column => value to write (status/attempts/timestamps) */
    public function update(int $id, array $data): void
    {
        $this->connection->update('webhook_deliveries', $data, ['id' => $id]);
    }

    /**
     * Due `pending` deliveries, the accounts taking turns and each account's oldest
     * first, so that one with a long queue does not fill the batch. Each is joined with its
     * parent webhook's `url`, `secret_encrypted`, `is_active`, and `user_id` so
     * the worker can deliver without a second query.
     *
     * @return list<array<string, mixed>> a `webhook_deliveries` row (see {@see findByWebhookId()}) plus the joined `url`, `secret_encrypted`, `is_active`, `user_id`
     */
    public function findPendingDeliveries(int $limit = 50): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT wd.*, w.url, w.secret_encrypted, w.is_active, w.user_id
             FROM webhook_deliveries wd
             JOIN webhooks w ON wd.webhook_id = w.id
             WHERE wd.status = "pending" AND wd.next_attempt_at <= :now
             ORDER BY ROW_NUMBER() OVER (PARTITION BY w.user_id ORDER BY wd.next_attempt_at, wd.id), wd.next_attempt_at
             LIMIT :limit',
            ['now' => $this->now(), 'limit' => $limit],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER],
        );
    }

    /**
     * Page of one webhook's delivery log, newest first. The canonical
     * `webhook_deliveries` row shape.
     *
     * @return list<array{
     *     id: int,
     *     webhook_id: int,
     *     event_id: string,
     *     event_type: string,
     *     payload: string,
     *     status: 'pending'|'delivered'|'failed'|'cancelled',
     *     attempts: int,
     *     max_attempts: int,
     *     next_attempt_at: string|null,
     *     last_attempt_at: string|null,
     *     last_status_code: int|null,
     *     last_response_body: string|null,
     *     last_error: string|null,
     *     created_at: string,
     *     delivered_at: string|null
     * }> `payload` is raw JSON. See docs/architecture/02-database-schema.md
     */
    public function findByWebhookId(int $webhookId, int $limit = 20, int $offset = 0): array
    {
        /** @var list<array{id: int, webhook_id: int, event_id: string, event_type: string, payload: string, status: 'pending'|'delivered'|'failed'|'cancelled', attempts: int, max_attempts: int, next_attempt_at: string|null, last_attempt_at: string|null, last_status_code: int|null, last_response_body: string|null, last_error: string|null, created_at: string, delivered_at: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM webhook_deliveries WHERE webhook_id = :webhook_id ORDER BY created_at DESC LIMIT :limit OFFSET :offset',
            ['webhook_id' => $webhookId, 'limit' => $limit, 'offset' => $offset],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER, 'offset' => \Doctrine\DBAL\ParameterType::INTEGER],
        );

        return $rows;
    }

    /**
     * Total deliveries logged for one webhook (drives findByWebhookId() pagination).
     */
    public function countByWebhookId(int $webhookId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM webhook_deliveries WHERE webhook_id = :webhook_id',
            ['webhook_id' => $webhookId],
        );
    }

    /**
     * Retention purge: delete terminal (delivered/failed/cancelled) deliveries
     * created before `$datetime`; returns the row count. Wired to the
     * `app:webhooks:cleanup` cron.
     */
    public function deleteOlderThan(string $datetime): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM webhook_deliveries WHERE created_at < :datetime AND status IN ("delivered", "failed", "cancelled")',
            ['datetime' => $datetime],
        );
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
