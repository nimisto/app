<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for the `user_groups` table: named groups of users that carry the
 * limits and features of their members. `hydrate()` normalises the boolean, int and JSON columns.
 *
 * Row-shape convention (repository exemplar for this subsystem): the canonical
 * group row is spelled out once on findById(); the other reads return the same
 * shape and point back to it instead of restating the columns.
 *
 * @see \App\Service\UserGroupService the admin-facing CRUD facade over this repository
 * @see docs/architecture/02-database-schema.md `user_groups` column definitions
 */
class UserGroupRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Fetch one group by id, or null if it does not exist. This is the canonical `user_groups` row shape
     * the other reads here refer to (flags already normalised by hydrate()).
     *
     * @return array{
     *     id: int, slug: string, name: string, description: string|null,
     *     max_domains: int|null, max_records: int|null,
     *     api_rate_limit: int|null, features: list<string>|null,
     *     is_default: bool, is_active: bool, allows_registration: bool, sort_order: int,
     *     created_at: string, updated_at: string
     * }|null
     */
    public function findById(int $id): ?array
    {
        $group = $this->connection->fetchAssociative(
            'SELECT ug.*
             FROM user_groups ug
             WHERE ug.id = :id',
            ['id' => $id]
        );

        return $group ? $this->hydrate($group) : null;
    }

    /**
     * Fetch one group by its URL slug, or null. Same row shape as findById().
     *
     * @return array<string, mixed>|null a `user_groups` row – see findById()
     */
    public function findBySlug(string $slug): ?array
    {
        $group = $this->connection->fetchAssociative(
            'SELECT ug.*
             FROM user_groups ug
             WHERE ug.slug = :slug',
            ['slug' => $slug]
        );

        return $group ? $this->hydrate($group) : null;
    }

    /**
     * Fetch the group flagged `is_default = 1`, or null if none is. New users
     * with no explicit group fall back to this one. Same shape as findById().
     *
     * @return array<string, mixed>|null a `user_groups` row – see findById()
     */
    public function findDefault(): ?array
    {
        $group = $this->connection->fetchAssociative(
            'SELECT ug.*
             FROM user_groups ug
             WHERE ug.is_default = 1
             LIMIT 1'
        );

        return $group ? $this->hydrate($group) : null;
    }

    /**
     * All groups, ordered by sort order then name.
     *
     * @return list<array<string, mixed>> each entry is a `user_groups` row – see findById()
     */
    public function findAll(): array
    {
        $groups = $this->connection->fetchAllAssociative(
            'SELECT ug.*
             FROM user_groups ug
             ORDER BY ug.sort_order ASC, ug.name ASC'
        );

        return array_map([$this, 'hydrate'], $groups);
    }

    /**
     * Active groups only (`is_active = 1`), ordered by sort order then name.
     * This is the list offered when assigning a user to a group.
     *
     * @return list<array<string, mixed>> each entry is a `user_groups` row – see findById()
     */
    public function findActive(): array
    {
        $groups = $this->connection->fetchAllAssociative(
            'SELECT ug.*
             FROM user_groups ug
             WHERE ug.is_active = 1
             ORDER BY ug.sort_order ASC, ug.name ASC'
        );

        return array_map([$this, 'hydrate'], $groups);
    }

    /**
     * The limits and features of a user's group, or null when the user has no
     * group (or does not exist). A null value inside the row means unrestricted.
     *
     * @return array{max_domains: int|null, max_records: int|null, api_rate_limit: int|null, features: list<string>|null}|null
     */
    public function findLimitsByUserId(int $userId): ?array
    {
        $limits = $this->connection->fetchAssociative(
            'SELECT ug.max_domains, ug.max_records, ug.api_rate_limit, ug.features
             FROM users u
             JOIN user_groups ug ON ug.id = u.user_group_id
             WHERE u.id = :user_id',
            ['user_id' => $userId]
        );

        return $limits ? $this->hydrateLimits($limits) : null;
    }

    /**
     * Insert a new group and return its id. `is_default`/`is_active` are coerced
     * to 0/1; `description` defaults to null, `sort_order`
     * to 0, the limits and `features` to null (unrestricted).
     *
     * @param array{slug: string, name: string, description?: string|null, is_default: bool, is_active: bool, allows_registration?: bool, sort_order?: int, max_domains?: int|null, max_records?: int|null, api_rate_limit?: int|null, features?: list<string>|null} $data
     * @return int the new group id
     */
    public function create(array $data): int
    {
        $this->connection->insert('user_groups', [
            'slug' => $data['slug'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'is_default' => $data['is_default'] ? 1 : 0,
            'is_active' => $data['is_active'] ? 1 : 0,
            'allows_registration' => ($data['allows_registration'] ?? false) ? 1 : 0,
            'sort_order' => $data['sort_order'] ?? 0,
            'max_domains' => $data['max_domains'] ?? null,
            'max_records' => $data['max_records'] ?? null,
            'api_rate_limit' => $data['api_rate_limit'] ?? null,
            'features' => $this->encodeFeatures($data['features'] ?? null),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Partial update: only the keys present in $data are written (so an absent
     * key leaves its column untouched). The limits and
     * `features` are matched with array_key_exists, because null is a value there.
     *
     * @param array{slug?: string, name?: string, description?: string|null, is_default?: bool, is_active?: bool, allows_registration?: bool, sort_order?: int, max_domains?: int|null, max_records?: int|null, api_rate_limit?: int|null, features?: list<string>|null} $data
     */
    public function update(int $id, array $data): void
    {
        $updateData = [];

        if (isset($data['name'])) {
            $updateData['name'] = $data['name'];
        }
        if (isset($data['slug'])) {
            $updateData['slug'] = $data['slug'];
        }
        if (isset($data['description'])) {
            $updateData['description'] = $data['description'];
        }
        foreach (['max_domains', 'max_records', 'api_rate_limit'] as $limit) {
            if (\array_key_exists($limit, $data)) {
                $updateData[$limit] = $data[$limit];
            }
        }
        if (\array_key_exists('features', $data)) {
            $updateData['features'] = $this->encodeFeatures($data['features']);
        }
        if (isset($data['is_default'])) {
            $updateData['is_default'] = $data['is_default'] ? 1 : 0;
        }
        if (isset($data['is_active'])) {
            $updateData['is_active'] = $data['is_active'] ? 1 : 0;
        }
        if (isset($data['allows_registration'])) {
            $updateData['allows_registration'] = $data['allows_registration'] ? 1 : 0;
        }
        if (isset($data['sort_order'])) {
            $updateData['sort_order'] = $data['sort_order'];
        }

        if ($updateData !== []) {
            $this->connection->update('user_groups', $updateData, ['id' => $id]);
        }
    }

    /**
     * Permanently delete a group by id.
     */
    public function delete(int $id): void
    {
        $this->connection->delete('user_groups', ['id' => $id]);
    }

    /**
     * How many users the group has. A deleted account keeps its row and its group, but is no member any more:
     * it neither shows in the list nor stops the group from being deactivated or deleted.
     */
    public function countUsers(int $groupId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM users WHERE user_group_id = :group_id AND status != \'deleted\'',
            ['group_id' => $groupId]
        );
    }

    /**
     * A capped preview of the group's members, ordered by name, without deleted accounts. Narrowed
     * projection of the `users` table, not a full user row.
     *
     * @return list<array{id: int, name: string, email: string, status: string, created_at: string}>
     */
    public function findUsersByGroupId(int $groupId, int $limit = 10): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, name, email, status, created_at
             FROM users
             WHERE user_group_id = :group_id AND status != \'deleted\'
             ORDER BY name ASC
             LIMIT :limit',
            ['group_id' => $groupId, 'limit' => $limit],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER]
        );
    }

    /**
     * Whether the slug is already taken, optionally ignoring one group id (used
     * when validating an edit so a group does not collide with itself).
     */
    public function slugExists(string $slug, ?int $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM user_groups WHERE slug = :slug';
        $params = ['slug' => $slug];

        if ($excludeId !== null) {
            $sql .= ' AND id != :exclude_id';
            $params['exclude_id'] = $excludeId;
        }

        return (int) $this->connection->fetchOne($sql, $params) > 0;
    }

    /**
     * Clear the default flag on every group except the given id, enforcing the
     * single-default invariant before one group is marked default.
     */
    public function clearDefaultExcept(int $id): void
    {
        $this->connection->executeStatement(
            'UPDATE user_groups SET is_default = 0 WHERE id != :id',
            ['id' => $id]
        );
    }

    /**
     * Normalise a raw row: tinyint flags to bool, sort_order to int,
     * and the limit columns. Produces the findById() row shape.
     *
     * @param array<string, mixed> $group
     * @return array<string, mixed>
     */
    private function hydrate(array $group): array
    {
        $group['is_default'] = (bool) $group['is_default'];
        $group['is_active'] = (bool) $group['is_active'];
        $group['allows_registration'] = (bool) $group['allows_registration'];
        $group['sort_order'] = (int) $group['sort_order'];

        return $this->hydrateLimits($group) + $group;
    }

    /**
     * The limit columns of a raw row: integers or null, and the decoded feature list.
     *
     * @param array<string, mixed> $row
     * @return array{max_domains: int|null, max_records: int|null, api_rate_limit: int|null, features: list<string>|null}
     */
    private function hydrateLimits(array $row): array
    {
        return [
            'max_domains' => isset($row['max_domains']) ? (int) $row['max_domains'] : null,
            'max_records' => isset($row['max_records']) ? (int) $row['max_records'] : null,
            'api_rate_limit' => isset($row['api_rate_limit']) ? (int) $row['api_rate_limit'] : null,
            'features' => isset($row['features']) ? json_decode((string) $row['features'], true, 512, \JSON_THROW_ON_ERROR) : null,
        ];
    }

    /**
     * @param list<string>|null $features
     */
    private function encodeFeatures(?array $features): ?string
    {
        return $features === null ? null : json_encode($features, \JSON_THROW_ON_ERROR);
    }
}
