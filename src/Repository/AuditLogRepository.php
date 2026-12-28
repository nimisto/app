<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * DBAL access to the `audit_log` table: append-only writes plus the filtered,
 * paginated read (and matching count) for the admin activity screen, and the
 * distinct-actions list for the filter dropdown. `details` is stored as raw
 * JSON. There is no delete/purge path – the audit trail is retained.
 *
 * @see \App\Service\AuditLogService the writer/reader facade
 */
class AuditLogRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Append one audit-log entry and return its id.
     *
     * @param array<string, mixed> $data column => value (`details` as a JSON string or null)
     */
    public function create(array $data): int
    {
        $this->connection->insert('audit_log', $data);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Filtered, sorted page of audit entries, each LEFT-JOINed with the acting
     * user's email/name (null for system or deleted users). The canonical
     * `audit_log` row shape for the subsystem.
     *
     * @return list<array{
     *     id: int,
     *     user_id: int|null,
     *     action: string,
     *     entity_type: string,
     *     entity_id: string|null,
     *     details: string|null,
     *     ip_address: string,
     *     user_agent: string|null,
     *     created_at: string,
     *     user_email: string|null,
     *     user_name: string|null
     * }> `details` is raw JSON; `user_email`/`user_name` are joined. See docs/architecture/02-database-schema.md
     */
    public function findPaginated(int $page, int $perPage, ?int $userId, ?string $search, ?string $action, ?string $dateFrom, ?string $dateTo, string $sort = 'newest'): array
    {
        $sql = 'SELECT al.*, u.email AS user_email, u.name AS user_name
                FROM audit_log al
                LEFT JOIN users u ON u.id = al.user_id
                WHERE 1=1';
        $params = [];

        if ($userId !== null) {
            $sql .= ' AND al.user_id = :user_id';
            $params['user_id'] = $userId;
        }

        $this->applyFilters($sql, $params, $search, $action, $dateFrom, $dateTo);

        $sql .= match ($sort) {
            'oldest' => ' ORDER BY al.created_at ASC',
            default => ' ORDER BY al.created_at DESC',
        };

        $sql .= sprintf(' LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage);

        /** @var list<array{id: int, user_id: int|null, action: string, entity_type: string, entity_id: string|null, details: string|null, ip_address: string, user_agent: string|null, created_at: string, user_email: string|null, user_name: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, $params);

        return $rows;
    }

    /**
     * Total audit entries matching the same filters as findPaginated() (drives its pagination).
     */
    public function countFiltered(?int $userId, ?string $search, ?string $action, ?string $dateFrom, ?string $dateTo): int
    {
        $sql = 'SELECT COUNT(*) FROM audit_log al LEFT JOIN users u ON u.id = al.user_id WHERE 1=1';
        $params = [];

        if ($userId !== null) {
            $sql .= ' AND al.user_id = :user_id';
            $params['user_id'] = $userId;
        }

        $this->applyFilters($sql, $params, $search, $action, $dateFrom, $dateTo);

        return (int) $this->connection->fetchOne($sql, $params);
    }

    /**
     * @return list<string>
     */
    public function getDistinctActions(?int $userId = null): array
    {
        if ($userId !== null) {
            /** @var list<string> */
            return $this->connection->fetchFirstColumn(
                'SELECT DISTINCT action FROM audit_log WHERE user_id = :user_id ORDER BY action ASC',
                ['user_id' => $userId],
            );
        }

        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT action FROM audit_log ORDER BY action ASC'
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function applyFilters(string &$sql, array &$params, ?string $search, ?string $action, ?string $dateFrom, ?string $dateTo): void
    {
        if ($search !== null && $search !== '') {
            $sql .= ' AND (u.name LIKE :search OR u.email LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($action !== null && $action !== '') {
            $sql .= ' AND al.action = :action';
            $params['action'] = $action;
        }

        if ($dateFrom !== null && $dateFrom !== '') {
            $sql .= ' AND al.created_at >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo !== null && $dateTo !== '') {
            $sql .= ' AND al.created_at <= :date_to';
            $params['date_to'] = $dateTo . ' 23:59:59';
        }
    }
}
