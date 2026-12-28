<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for the `user_ns_aliases` table: a white-label user's custom
 * nameserver hostnames, one per NS server. Backs NsAliasService.
 *
 * @see \App\Service\NsAliasService resolves effective hostnames from these
 * @see \App\Repository\NsServerRepository the joined `ns_servers` table
 */
class UserNsAliasRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * A user's aliases joined with each server's hostname/name (ordered by
     * server hostname). Each row is a `user_ns_aliases` row plus the
     * `server_hostname` / `server_name` join columns.
     *
     * @return array<array{id: int, user_id: int, ns_server_id: int, alias_hostname: string, created_at: string, updated_at: string, server_hostname: string, server_name: string}>
     */
    public function findByUserId(int $userId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT una.*, ns.hostname AS server_hostname, ns.name AS server_name
             FROM user_ns_aliases una
             JOIN ns_servers ns ON ns.id = una.ns_server_id
             WHERE una.user_id = :user_id
             ORDER BY ns.hostname ASC',
            ['user_id' => $userId]
        );
    }

    /**
     * Get aliases for servers in a specific NS group, indexed by server_id.
     *
     * @return array<int, string> [ns_server_id => alias_hostname]
     */
    public function findByUserAndGroup(int $userId, int $nsGroupId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT una.ns_server_id, una.alias_hostname
             FROM user_ns_aliases una
             JOIN ns_group_servers ngs ON ngs.ns_server_id = una.ns_server_id
             WHERE una.user_id = :user_id AND ngs.ns_group_id = :group_id',
            ['user_id' => $userId, 'group_id' => $nsGroupId]
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['ns_server_id']] = $row['alias_hostname'];
        }

        return $result;
    }

    /**
     * Save aliases for a user. Upserts each alias, deletes removed ones.
     *
     * @param array<int, string> $aliases [ns_server_id => alias_hostname]
     */
    public function syncAliases(int $userId, array $aliases): void
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        // Delete aliases not in the new set
        if ($aliases !== []) {
            $this->connection->executeStatement(
                'DELETE FROM user_ns_aliases WHERE user_id = ? AND ns_server_id NOT IN (?)',
                [$userId, array_keys($aliases)],
                [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER]
            );
        } else {
            $this->connection->executeStatement(
                'DELETE FROM user_ns_aliases WHERE user_id = :user_id',
                ['user_id' => $userId]
            );

            return;
        }

        // Upsert each alias
        foreach ($aliases as $serverId => $hostname) {
            $this->connection->executeStatement(
                'INSERT INTO user_ns_aliases (user_id, ns_server_id, alias_hostname, created_at, updated_at)
                 VALUES (:user_id, :server_id, :hostname, :now, :now)
                 ON DUPLICATE KEY UPDATE alias_hostname = VALUES(alias_hostname), updated_at = VALUES(updated_at)',
                [
                    'user_id' => $userId,
                    'server_id' => $serverId,
                    'hostname' => $hostname,
                    'now' => $now,
                ]
            );
        }
    }

    /**
     * Whether the user has any NS alias configured.
     */
    public function hasAliases(int $userId): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_ns_aliases WHERE user_id = :user_id',
            ['user_id' => $userId]
        ) > 0;
    }

    /**
     * Delete all of a user's aliases (used on account deletion).
     */
    public function deleteByUserId(int $userId): void
    {
        $this->connection->delete('user_ns_aliases', ['user_id' => $userId]);
    }
}
