<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for the `users` table: the read/write store behind the Symfony
 * identity {@see \App\Entity\User} and all account management. Single-row reads
 * (`findById`/`findByEmail`/`findByUuid`) return a `users` row joined with the user's
 * group labels; {@see \App\Entity\User::fromArray()} documents the
 * canonical key set those reads expose. Listing/search/count methods back the admin
 * user-management screens.
 *
 * @see \App\Entity\User::fromArray() row → identity hydration and the column shape
 * @see docs/architecture/02-database-schema.md `users` table
 */
class UserRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Find a user by id, with joined user-group label columns.
     *
     * @return array<string, mixed>|null a `users` row plus `user_group_slug/name` – see
     *         \App\Entity\User::fromArray() and docs/architecture/02-database-schema.md
     */
    public function findById(int $id): ?array
    {
        $result = $this->connection->fetchAssociative(
            'SELECT u.*,
                    ug.slug AS user_group_slug, ug.name AS user_group_name
             FROM users u
             LEFT JOIN user_groups ug ON ug.id = u.user_group_id
             WHERE u.id = :id',
            ['id' => $id]
        ) ?: null;

        return $result;
    }

    /**
     * Find a user by login email (the authentication lookup).
     *
     * @return array<string, mixed>|null a `users` row – see findById() and \App\Entity\User::fromArray()
     */
    public function findByEmail(string $email): ?array
    {
        $result = $this->connection->fetchAssociative(
            'SELECT u.*
             FROM users u
             WHERE u.email = :email',
            ['email' => $email]
        ) ?: null;

        return $result;
    }

    /**
     * Find a user by their dedicated ISPmanager compat login (the compat-channel
     * authentication lookup).
     *
     * @return array<string, mixed>|null a `users` row – see findById() and \App\Entity\User::fromArray()
     */
    public function findByCompatUsername(string $username): ?array
    {
        $result = $this->connection->fetchAssociative(
            'SELECT u.*
             FROM users u
             WHERE u.compat_username = :username',
            ['username' => $username]
        ) ?: null;

        return $result;
    }

    /**
     * Find a user by public UUID, with joined user-group labels.
     *
     * @return array<string, mixed>|null a `users` row – see findById()
     */
    public function findByUuid(string $uuid): ?array
    {
        $result = $this->connection->fetchAssociative(
            'SELECT u.*,
                    ug.slug AS user_group_slug, ug.name AS user_group_name
             FROM users u
             LEFT JOIN user_groups ug ON ug.id = u.user_group_id
             WHERE u.uuid = :uuid',
            ['uuid' => $uuid]
        ) ?: null;

        return $result;
    }

    /**
     * Insert a `users` row.
     *
     * @param array<string, mixed> $data column => value for the new user
     * @return int the new user id
     */
    public function create(array $data): int
    {
        $this->connection->insert('users', $data);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Update a `users` row by id.
     *
     * @param array<string, mixed> $data column => value to write
     */
    public function update(int $id, array $data): void
    {
        $this->connection->update('users', $data, ['id' => $id]);
    }

    /**
     * Find a user by the stored (SHA-256) email-verification token hash.
     *
     * @return array<string, mixed>|null a `users` row – see findById()
     */
    public function findByVerificationToken(string $tokenHash): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM users WHERE email_verification_token = :token',
            ['token' => $tokenHash]
        ) ?: null;
    }

    /**
     * Ids of active admin accounts (recipients for admin notifications).
     *
     * @return array<int>
     */
    public function findAdminIds(): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            "SELECT id FROM users WHERE role = 'admin' AND status = 'active'"
        ));
    }

    /** True if any account already uses this email (registration uniqueness check). */
    public function emailExists(string $email): bool
    {
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM users WHERE email = :email',
            ['email' => $email]
        );

        return (int) $count > 0;
    }

    /**
     * Admin user list: a filtered, sorted, paginated page of users with
     * group labels joined. Excludes `deleted` users unless `$status` explicitly
     * filters for them. (`$userGroupId === -1` = no group.)
     *
     * @param string $sort one of `newest` (default), `oldest`, `name_asc`, `name_desc`
     * @return list<array<string, mixed>> each entry is a `users` row with group labels – see findById()
     */
    public function findPaginated(int $page, int $perPage, ?string $search, ?string $status, ?string $role = null, string $sort = 'newest', ?int $userGroupId = null): array
    {
        $sql = 'SELECT u.*, ug.slug AS user_group_slug, ug.name AS user_group_name
                FROM users u
                LEFT JOIN user_groups ug ON ug.id = u.user_group_id
                WHERE 1=1';
        $params = [];

        // Exclude deleted users unless explicitly filtering for them
        if ($status !== 'deleted') {
            $sql .= " AND u.status != 'deleted'";
        }

        if ($search !== null && $search !== '') {
            $sql .= ' AND (u.email LIKE :search OR u.name LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($status !== null && $status !== '') {
            $sql .= ' AND u.status = :status';
            $params['status'] = $status;
        }

        if ($role !== null && $role !== '') {
            $sql .= ' AND u.role = :role';
            $params['role'] = $role;
        }

        if ($userGroupId !== null) {
            if ($userGroupId === -1) {
                // No group filter - users without user group
                $sql .= ' AND u.user_group_id IS NULL';
            } else {
                $sql .= ' AND u.user_group_id = :user_group_id';
                $params['user_group_id'] = $userGroupId;
            }
        }

        $sql .= match ($sort) {
            'oldest' => ' ORDER BY u.created_at ASC',
            'name_asc' => ' ORDER BY u.name ASC',
            'name_desc' => ' ORDER BY u.name DESC',
            default => ' ORDER BY u.created_at DESC',
        };
        $sql .= sprintf(' LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage);

        return $this->connection->fetchAllAssociative($sql, $params);
    }

    /** Total users matching the same filters as {@see self::findPaginated()} (for pagination). */
    public function countAll(?string $search, ?string $status, ?string $role = null, ?int $userGroupId = null): int
    {
        $sql = 'SELECT COUNT(*) FROM users u
                WHERE 1=1';
        $params = [];

        // Exclude deleted users unless explicitly filtering for them
        if ($status !== 'deleted') {
            $sql .= " AND u.status != 'deleted'";
        }

        if ($search !== null && $search !== '') {
            $sql .= ' AND (u.email LIKE :search OR u.name LIKE :search)';
            $params['search'] = '%' . $search . '%';
        }

        if ($status !== null && $status !== '') {
            $sql .= ' AND u.status = :status';
            $params['status'] = $status;
        }

        if ($role !== null && $role !== '') {
            $sql .= ' AND u.role = :role';
            $params['role'] = $role;
        }

        if ($userGroupId !== null) {
            if ($userGroupId === -1) {
                $sql .= ' AND u.user_group_id IS NULL';
            } else {
                $sql .= ' AND u.user_group_id = :user_group_id';
                $params['user_group_id'] = $userGroupId;
            }
        }

        return (int) $this->connection->fetchOne($sql, $params);
    }

    /**
     * Whether nobody could administer the panel without this account.
     *
     * @param array<string, mixed> $user a `users` row with `id`, `role` and `status`
     */
    public function isLastActiveAdmin(array $user): bool
    {
        if ($user['role'] !== 'admin' || $user['status'] !== 'active') {
            return false;
        }

        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND id <> :id",
            ['id' => $user['id']]
        ) === 0;
    }

    /** Hard-delete a `users` row by id. */
    public function delete(int $id): void
    {
        $this->connection->delete('users', ['id' => $id]);
    }

    /** Count the domains (`user_domains`) owned by a user. */
    public function countDomains(int $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE user_id = :user_id',
            ['user_id' => $userId]
        );
    }

    /** Record a successful login: set `last_login_at` (UTC now) and `last_login_ip`. */
    public function updateLastLogin(int $id, string $ip): void
    {
        $this->connection->update('users', [
            'last_login_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            'last_login_ip' => $ip,
        ], ['id' => $id]);
    }
}
