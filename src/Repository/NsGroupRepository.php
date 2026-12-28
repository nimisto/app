<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for the `ns_groups` table: the named bundles of nameservers
 * (e.g. RU / EU) a zone can be published to, with their SOA defaults
 * and availability per user group.
 *
 * @see \App\Service\NsGroupService the service layer over this repository
 * @see \App\Repository\NsGroupServerRepository the `ns_group_servers` membership
 * @see docs/architecture/02-database-schema.md `ns_groups` column definitions
 */
class NsGroupRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * All NS groups (ordered by sort_order, name), each with a `server_count`
     * aggregate. Otherwise an `ns_groups` row – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findAll(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT g.*, (SELECT COUNT(*) FROM ns_group_servers gs WHERE gs.ns_group_id = g.id) AS server_count
             FROM ns_groups g ORDER BY g.sort_order ASC, g.name ASC'
        );
    }

    /**
     * One NS group by id, or null. Canonical `ns_groups` row – see
     * docs/architecture/02-database-schema.md.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ns_groups WHERE id = :id',
            ['id' => $id]
        ) ?: null;
    }

    /**
     * One NS group by slug, or null. An `ns_groups` row – see findById().
     *
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ns_groups WHERE slug = :slug',
            ['slug' => $slug]
        ) ?: null;
    }

    /**
     * Active NS groups (ordered by sort_order, name). Each is an `ns_groups`
     * row – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findActive(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM ns_groups WHERE is_active = 1 ORDER BY sort_order ASC, name ASC'
        );
    }

    /**
     * Insert an NS group and return its new id.
     *
     * @param array<string, mixed> $data column => value pairs for the `ns_groups` insert
     * @return int the new group id
     */
    public function create(array $data): int
    {
        $this->connection->insert('ns_groups', $data);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Update columns of one NS group.
     *
     * @param array<string, mixed> $data column => value pairs to write
     */
    public function update(int $id, array $data): void
    {
        $this->connection->update('ns_groups', $data, ['id' => $id]);
    }

    /**
     * Delete an NS group by id.
     */
    public function delete(int $id): void
    {
        $this->connection->delete('ns_groups', ['id' => $id]);
    }

    /**
     * Whether the slug is already taken (optionally excluding one group id, for
     * the edit form).
     */
    public function slugExists(string $slug, ?int $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM ns_groups WHERE slug = :slug';
        $params = ['slug' => $slug];

        if ($excludeId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $excludeId;
        }

        return (int) $this->connection->fetchOne($sql, $params) > 0;
    }

    /**
     * Count the zones assigned to a group (any status; gates group deletion).
     */
    public function countZonesInGroup(int $id): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE ns_group_id = :id',
            ['id' => $id]
        );
    }

    /**
     * Active NS groups available to a user group: those with no user-group
     * restriction (empty junction) or explicitly including it. Each is an
     * `ns_groups` row – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findAvailableForUserGroup(int $userGroupId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT g.*
             FROM ns_groups g
             WHERE g.is_active = 1
               AND (
                   NOT EXISTS (SELECT 1 FROM ns_group_user_groups ngu WHERE ngu.ns_group_id = g.id)
                   OR EXISTS (SELECT 1 FROM ns_group_user_groups ngu WHERE ngu.ns_group_id = g.id AND ngu.user_group_id = :user_group_id)
               )
             ORDER BY g.sort_order ASC, g.name ASC',
            ['user_group_id' => $userGroupId]
        );
    }

    /**
     * Active NS groups available to any of the given user groups (used to show a
     * plan's NS groups). Each is an `ns_groups` row – see findById().
     *
     * @param int[] $userGroupIds
     *
     * @return list<array<string, mixed>>
     */
    public function findAvailableForUserGroups(array $userGroupIds): array
    {
        if ($userGroupIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($userGroupIds), '?'));

        return $this->connection->fetchAllAssociative(
            "SELECT DISTINCT g.*
             FROM ns_groups g
             WHERE g.is_active = 1
               AND (
                   NOT EXISTS (SELECT 1 FROM ns_group_user_groups ngu WHERE ngu.ns_group_id = g.id)
                   OR EXISTS (SELECT 1 FROM ns_group_user_groups ngu WHERE ngu.ns_group_id = g.id AND ngu.user_group_id IN ({$placeholders}))
               )
             ORDER BY g.sort_order ASC, g.name ASC",
            $userGroupIds
        );
    }
}
