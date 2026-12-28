<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * DBAL access to the `api_request_logs` table: the audit trail of API/compat
 * requests. Written by the request-logging subscriber and read by
 * the panel {@see \App\Controller\Settings\ApiLogController} with the same filter
 * set. The retention-purge helper {@see deleteOlderThan()} prunes old rows on a
 * schedule via `app:retention:cleanup` (daily 04:15 UTC).
 */
class ApiRequestLogRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Append one request-log row.
     *
     * @param array<string, mixed> $data column => value for an `api_request_logs` row – see docs/architecture/02-database-schema.md
     */
    public function create(array $data): void
    {
        $this->connection->insert('api_request_logs', $data);
    }

    /**
     * One filtered page, newest first. Each row is an `api_request_logs` row (see
     * docs/architecture/02-database-schema.md) plus the LEFT-JOINed `user_email`,
     * `user_name`, and `api_key_name`. `null` `userId` returns all users (admin view).
     *
     * @return list<array<string, mixed>> log rows with joined user/key labels
     */
    public function findPaginated(
        int $page,
        int $perPage,
        ?int $userId = null,
        ?int $apiKeyId = null,
        ?string $method = null,
        ?int $statusCode = null,
        ?string $pathPrefix = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        bool $oldestFirst = false,
    ): array {
        $sql = 'SELECT l.*, u.email AS user_email, u.name AS user_name, ak.name AS api_key_name
                FROM api_request_logs l
                LEFT JOIN users u ON u.id = l.user_id
                LEFT JOIN api_keys ak ON ak.id = l.api_key_id
                WHERE 1=1';
        $params = [];

        if ($userId !== null) {
            $sql .= ' AND l.user_id = :user_id';
            $params['user_id'] = $userId;
        }

        if ($apiKeyId !== null) {
            $sql .= ' AND l.api_key_id = :api_key_id';
            $params['api_key_id'] = $apiKeyId;
        }

        $this->applyFilters($sql, $params, $method, $statusCode, $pathPrefix, $dateFrom, $dateTo);

        $sql .= $oldestFirst ? ' ORDER BY l.created_at ASC, l.id ASC' : ' ORDER BY l.created_at DESC, l.id DESC';
        $sql .= sprintf(' LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage);

        return $this->connection->fetchAllAssociative($sql, $params);
    }

    /**
     * Total rows matching the same filters as {@see findPaginated()} (for page count).
     */
    public function countFiltered(
        ?int $userId = null,
        ?int $apiKeyId = null,
        ?string $method = null,
        ?int $statusCode = null,
        ?string $pathPrefix = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): int {
        $sql = 'SELECT COUNT(*) FROM api_request_logs l WHERE 1=1';
        $params = [];

        if ($userId !== null) {
            $sql .= ' AND l.user_id = :user_id';
            $params['user_id'] = $userId;
        }

        if ($apiKeyId !== null) {
            $sql .= ' AND l.api_key_id = :api_key_id';
            $params['api_key_id'] = $apiKeyId;
        }

        $this->applyFilters($sql, $params, $method, $statusCode, $pathPrefix, $dateFrom, $dateTo);

        return (int) $this->connection->fetchOne($sql, $params);
    }

    /**
     * Delete log rows older than the given timestamp; returns the number purged.
     * Scheduled via `app:retention:cleanup` (daily 04:15 UTC) so api_request_logs
     * does not grow unbounded.
     */
    public function deleteOlderThan(string $date): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM api_request_logs WHERE created_at < :date',
            ['date' => $date],
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function applyFilters(
        string &$sql,
        array &$params,
        ?string $method,
        ?int $statusCode,
        ?string $pathPrefix,
        ?string $dateFrom,
        ?string $dateTo,
    ): void {
        if ($method !== null && $method !== '') {
            $sql .= ' AND l.method = :method';
            $params['method'] = $method;
        }

        if ($statusCode !== null) {
            $sql .= ' AND l.status_code = :status_code';
            $params['status_code'] = $statusCode;
        }

        if ($pathPrefix !== null && $pathPrefix !== '') {
            $sql .= ' AND l.path LIKE :path_prefix';
            $params['path_prefix'] = $pathPrefix . '%';
        }

        if ($dateFrom !== null && $dateFrom !== '') {
            $sql .= ' AND l.created_at >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo !== null && $dateTo !== '') {
            $sql .= ' AND l.created_at <= :date_to';
            $params['date_to'] = $dateTo . ' 23:59:59';
        }
    }
}
