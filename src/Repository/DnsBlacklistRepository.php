<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Data access for the `dns_blacklist` table: glob patterns that bar a domain
 * from being added as a zone. Backs DnsBlacklistService.
 *
 * @see \App\Service\DnsBlacklistService the service layer over this repository
 * @see docs/architecture/02-database-schema.md `dns_blacklist` column definitions
 */
class DnsBlacklistRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * All blacklist entries (newest first). Each is a `dns_blacklist` row
     * (columns incl. id, domain_pattern, reason, created_at) – see
     * docs/architecture/02-database-schema.md.
     *
     * @return list<array<string, mixed>>
     */
    public function findAll(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM dns_blacklist ORDER BY created_at DESC'
        );
    }

    /**
     * One page of blacklist entries with optional search (pattern or reason) and
     * sort. Each item is a `dns_blacklist` row – see findAll().
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, total_pages: int}
     */
    public function findPaginated(int $page, int $perPage, ?string $search, string $sort): array
    {
        $orderBy = match ($sort) {
            'oldest' => 'created_at ASC',
            'pattern_asc' => 'domain_pattern ASC',
            'pattern_desc' => 'domain_pattern DESC',
            default => 'created_at DESC',
        };

        $where = '';
        $params = [];

        if ($search !== null && $search !== '') {
            $where = 'WHERE domain_pattern LIKE :search OR reason LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        $total = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM dns_blacklist {$where}",
            $params,
        );

        $offset = ($page - 1) * $perPage;

        $params['limit'] = $perPage;
        $params['offset'] = $offset;

        $items = $this->connection->fetchAllAssociative(
            "SELECT * FROM dns_blacklist {$where} ORDER BY {$orderBy} LIMIT :limit OFFSET :offset",
            $params,
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 1,
        ];
    }

    /**
     * Whether this exact pattern is already blacklisted.
     */
    public function existsByPattern(string $pattern): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM dns_blacklist WHERE domain_pattern = :pattern',
            ['pattern' => $pattern],
        );
    }

    /**
     * Insert a blacklist pattern with an optional reason and return its new id.
     *
     * @return int the new entry id
     */
    public function create(string $pattern, ?string $reason): int
    {
        $this->connection->insert('dns_blacklist', [
            'domain_pattern' => $pattern,
            'reason' => $reason,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Delete a blacklist entry by id.
     */
    public function delete(int $id): void
    {
        $this->connection->delete('dns_blacklist', ['id' => $id]);
    }

    /**
     * Just the patterns, for matching a candidate domain (via fnmatch).
     *
     * @return list<string>
     */
    public function getAllPatterns(): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT domain_pattern FROM dns_blacklist'
        );
    }
}
