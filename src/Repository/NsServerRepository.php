<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for the `ns_servers` table: the individual nameservers (master /
 * slave) with their addresses, PowerDNS API credentials, and health state.
 *
 * @see \App\Service\NsServerService the service layer over this repository
 * @see \App\Repository\NsGroupServerRepository the `ns_group_servers` membership
 * @see docs/architecture/02-database-schema.md `ns_servers` column definitions
 */
class NsServerRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * All NS servers (ordered by sort_order, then hostname). Each is an
     * `ns_servers` row – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findAll(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM ns_servers ORDER BY sort_order ASC, hostname ASC'
        );
    }

    /**
     * One NS server by id, or null. Canonical `ns_servers` row – see
     * docs/architecture/02-database-schema.md.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ns_servers WHERE id = :id',
            ['id' => $id]
        ) ?: null;
    }

    /**
     * One NS server by hostname, or null. An `ns_servers` row – see findById().
     *
     * @return array<string, mixed>|null
     */
    public function findByHostname(string $hostname): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ns_servers WHERE hostname = :hostname',
            ['hostname' => $hostname]
        ) ?: null;
    }

    /**
     * Active NS servers (ordered by sort_order, then hostname). Each is an
     * `ns_servers` row – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findActive(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM ns_servers WHERE is_active = 1 ORDER BY sort_order ASC, hostname ASC'
        );
    }

    /**
     * Insert an NS server and return its new id.
     *
     * @param array<string, mixed> $data column => value pairs for the `ns_servers` insert
     * @return int the new server id
     */
    public function create(array $data): int
    {
        $this->connection->insert('ns_servers', $data);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Update columns of one NS server.
     *
     * @param array<string, mixed> $data column => value pairs to write
     */
    public function update(int $id, array $data): void
    {
        $this->connection->update('ns_servers', $data, ['id' => $id]);
    }

    /**
     * Delete an NS server by id.
     */
    public function delete(int $id): void
    {
        $this->connection->delete('ns_servers', ['id' => $id]);
    }

    /**
     * Persist the result of an automated PowerDNS health probe.
     */
    public function updateHealth(int $id, string $status, ?string $error, int $consecutiveFailures, string $checkedAt): void
    {
        $this->connection->update('ns_servers', [
            'health_status' => $status,
            'health_error' => $error,
            'health_consecutive_failures' => $consecutiveFailures,
            'health_checked_at' => $checkedAt,
        ], ['id' => $id]);
    }

    /**
     * Count active servers in a given health status (e.g. 'error').
     */
    public function countActiveByHealth(string $status): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ns_servers WHERE is_active = 1 AND health_status = :status',
            ['status' => $status]
        );
    }

    /**
     * Whether the hostname is already taken (optionally excluding one server id,
     * for the edit form).
     */
    public function hostnameExists(string $hostname, ?int $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM ns_servers WHERE hostname = :hostname';
        $params = ['hostname' => $hostname];

        if ($excludeId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $excludeId;
        }

        return (int) $this->connection->fetchOne($sql, $params) > 0;
    }
}
