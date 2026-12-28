<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/**
 * Data access for the `user_domains` table: the panel-side record of who owns
 * which zone, in which NS group, its type/status, and its PowerDNS sync state.
 * The single source of truth for zone ownership and lifecycle in the panel DB;
 * the DNS records themselves live in PowerDNS, not here.
 *
 * Row-shape convention (repository exemplar): the canonical zone row and its
 * keys are spelled out once on findById(); list, projection, and lookup methods
 * point back to it instead of restating the columns, and note where their
 * SELECT differs (extra JOIN columns, omitted JOIN, or a narrowed projection).
 *
 * @see \App\Service\ZoneService the service layer that calls this repository
 * @see \App\Repository\NsGroupRepository the joined `ns_groups` table
 * @see docs/architecture/02-database-schema.md `user_domains` column definitions
 */
class UserDomainRepository
{
    public function __construct(
        private Connection $connection,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Current UTC timestamp string according to the clock, moved by $shift.
     */
    private function now(string $shift = '0 seconds'): string
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now->setTimezone(new \DateTimeZone('UTC'))->modify($shift)->format('Y-m-d H:i:s');
    }

    /**
     * Fetch one zone by panel id, joined with its NS group's name and slug, or
     * null if it does not exist. This is the canonical `user_domains` row shape
     * other methods here refer to; columns map to docs/architecture/02-database-schema.md.
     *
     * @return array{
     *     id: int, user_id: int, domain_name: string, pdns_domain_id: int|null,
     *     ns_group_id: int, type: 'master'|'slave', master_ip: string|null,
     *     dnssec_enabled: int, status: 'active'|'suspended'|'pending_delete',
     *     sync_status: 'pending'|'syncing'|'synced'|'failed', sync_error: string|null,
     *     synced_at: string|null, status_changed_at: string|null,
     *     created_at: string, updated_at: string,
     *     ns_group_name: string|null, ns_group_slug: string|null
     * }|null
     */
    public function findById(int $id): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT ud.*, ng.name AS ns_group_name, ng.slug AS ns_group_slug
             FROM user_domains ud
             LEFT JOIN ns_groups ng ON ng.id = ud.ns_group_id
             WHERE ud.id = :id',
            ['id' => $id]
        ) ?: null;
    }

    /**
     * Fetch one zone with a row-level lock (SELECT ... FOR UPDATE), so a caller
     * can re-read a column it is about to change without another transaction
     * capturing the same stale value. Must run inside a transaction. Used by the
     * NS-group move, where two concurrent moves would otherwise both capture the
     * same "old" group and strand a copy on the servers of the one they missed.
     *
     * Bare table row (no NS-group JOIN columns); for the column set see
     * findById().
     *
     * @return array<string, mixed>|null a `user_domains` row without the
     *         `ns_group_name` / `ns_group_slug` join columns
     */
    public function findByIdForUpdate(int $id): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM user_domains WHERE id = :id FOR UPDATE',
            ['id' => $id]
        ) ?: null;
    }

    /**
     * Fetch the first zone with this exact domain name, or null. Bare table row
     * (no NS-group JOIN columns); for the column set see findById().
     *
     * @return array<string, mixed>|null a `user_domains` row without the
     *         `ns_group_name` / `ns_group_slug` join columns
     */
    public function findByDomainName(string $domainName): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM user_domains WHERE domain_name = :name LIMIT 1',
            ['name' => $domainName],
        ) ?: null;
    }

    /**
     * One page of a single user's zones, with optional domain/status/type
     * filters and sort (newest|oldest|name_asc|name_desc, default newest).
     * Each row is a `user_domains` row plus `ns_group_name` – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findByUserId(int $userId, int $page, int $perPage, ?string $search, ?string $status = null, ?string $type = null, string $sort = 'newest'): array
    {
        $sql = 'SELECT ud.*, ng.name AS ns_group_name
                FROM user_domains ud
                LEFT JOIN ns_groups ng ON ng.id = ud.ns_group_id
                WHERE ud.user_id = :user_id';
        $params = ['user_id' => $userId];

        if ($search !== null && $search !== '') {
            $sql .= ' AND ud.domain_name LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        if ($status !== null && $status !== '') {
            $sql .= ' AND ud.status = :status';
            $params['status'] = $status;
        }

        if ($type !== null && $type !== '') {
            $sql .= ' AND ud.type = :type';
            $params['type'] = $type;
        }

        $sql .= match ($sort) {
            'oldest' => ' ORDER BY ud.created_at ASC',
            'name_asc' => ' ORDER BY ud.domain_name ASC',
            'name_desc' => ' ORDER BY ud.domain_name DESC',
            default => ' ORDER BY ud.created_at DESC',
        };

        $sql .= sprintf(' LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage);

        return $this->connection->fetchAllAssociative($sql, $params);
    }

    /**
     * Count a single user's zones under the same domain/status/type filters as
     * findByUserId() (used to compute the page count).
     */
    public function countByUserId(int $userId, ?string $search, ?string $status = null, ?string $type = null): int
    {
        $sql = 'SELECT COUNT(*) FROM user_domains WHERE user_id = :user_id';
        $params = ['user_id' => $userId];

        if ($search !== null && $search !== '') {
            $sql .= ' AND domain_name LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        if ($status !== null && $status !== '') {
            $sql .= ' AND status = :status';
            $params['status'] = $status;
        }

        if ($type !== null && $type !== '') {
            $sql .= ' AND type = :type';
            $params['type'] = $type;
        }

        return (int) $this->connection->fetchOne($sql, $params);
    }

    /**
     * One page of every user's zones (admin zone index), same filters/sort as
     * findByUserId(). Each row is a `user_domains` row plus `ns_group_name`,
     * `user_name`, and `user_email` join columns – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findAllPaginated(int $page, int $perPage, ?string $search, ?string $status = null, ?string $type = null, string $sort = 'newest'): array
    {
        $sql = 'SELECT ud.*, ng.name AS ns_group_name, u.name AS user_name, u.email AS user_email
                FROM user_domains ud
                LEFT JOIN ns_groups ng ON ng.id = ud.ns_group_id
                LEFT JOIN users u ON u.id = ud.user_id
                WHERE 1=1';
        $params = [];

        if ($search !== null && $search !== '') {
            $sql .= ' AND ud.domain_name LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        if ($status !== null && $status !== '') {
            $sql .= ' AND ud.status = :status';
            $params['status'] = $status;
        }

        if ($type !== null && $type !== '') {
            $sql .= ' AND ud.type = :type';
            $params['type'] = $type;
        }

        $sql .= match ($sort) {
            'oldest' => ' ORDER BY ud.created_at ASC',
            'name_asc' => ' ORDER BY ud.domain_name ASC',
            'name_desc' => ' ORDER BY ud.domain_name DESC',
            default => ' ORDER BY ud.created_at DESC',
        };

        $sql .= sprintf(' LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage);

        return $this->connection->fetchAllAssociative($sql, $params);
    }

    /**
     * Count all users' zones under the same filters as findAllPaginated()
     * (admin index page count).
     */
    public function countAll(?string $search, ?string $status = null, ?string $type = null): int
    {
        $sql = 'SELECT COUNT(*) FROM user_domains WHERE 1=1';
        $params = [];

        if ($search !== null && $search !== '') {
            $sql .= ' AND domain_name LIKE :search';
            $params['search'] = '%' . $search . '%';
        }

        if ($status !== null && $status !== '') {
            $sql .= ' AND status = :status';
            $params['status'] = $status;
        }

        if ($type !== null && $type !== '') {
            $sql .= ' AND type = :type';
            $params['type'] = $type;
        }

        return (int) $this->connection->fetchOne($sql, $params);
    }

    /**
     * Domain-name autocomplete within a user's zones (prefix/substring LIKE),
     * capped at $limit. Returns a narrowed projection, not the full row.
     *
     * @return list<array{id: int, domain_name: string, type: 'master'|'slave', status: 'active'|'suspended'|'pending_delete'}>
     */
    public function searchByDomain(int $userId, string $query, int $limit = 10): array
    {
        return $this->connection->fetchAllAssociative(
            sprintf(
                'SELECT id, domain_name, type, status
                 FROM user_domains
                 WHERE user_id = :user_id AND domain_name LIKE :query
                 ORDER BY domain_name ASC
                 LIMIT %d',
                $limit
            ),
            ['user_id' => $userId, 'query' => '%' . $query . '%']
        );
    }

    /**
     * Whether this user already owns a zone with this exact domain name.
     */
    public function existsForUser(int $userId, string $domainName): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE user_id = :user_id AND domain_name = :domain_name',
            ['user_id' => $userId, 'domain_name' => $domainName]
        ) > 0;
    }

    /**
     * Whether the domain name is registered to any user (zones are globally
     * unique across the platform, so this gates new-zone creation).
     */
    public function existsGlobally(string $domainName): bool
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE domain_name = :domain_name',
            ['domain_name' => $domainName]
        ) > 0;
    }

    /**
     * Find a zone owned by a *different* user that overlaps the given domain in
     * the DNS hierarchy: either an ancestor zone (the given domain is a
     * subdomain of it) or a descendant zone (an existing zone is a subdomain of
     * the given domain). Used to block cross-user subdomain hijacking on the
     * shared nameservers at zone creation. Same-user overlaps are allowed, so
     * the owner is excluded; exact matches are handled by existsGlobally().
     * Status-agnostic on purpose: a suspended zone still occupies the namespace.
     *
     * @param string $domainName the apex being created, lowercased, no trailing dot
     * @param int    $userId     the creating user, excluded from the search
     * @return array{id: int, user_id: int, domain_name: string}|null the first
     *         conflicting zone, or null when the namespace is clear
     */
    public function findCrossUserConflict(string $domainName, int $userId): ?array
    {
        // Ancestor candidates: every proper parent suffix of the new domain
        // (e.g. "a.b.example.com" => "b.example.com", "example.com", "com").
        // Exact-match IN lookup, uses the domain_name index.
        $labels = explode('.', $domainName);
        $ancestors = [];
        for ($i = 1, $n = count($labels); $i < $n; $i++) {
            $ancestors[] = implode('.', array_slice($labels, $i));
        }

        // Descendant match: any existing zone that ends with ".<domainName>".
        // Escape LIKE wildcards in the (attacker-controlled) domain; '.' is
        // literal in LIKE so it needs no escaping.
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $domainName);
        $descendantPattern = '%.' . $escaped;

        $sql = "SELECT id, user_id, domain_name FROM user_domains WHERE user_id != :user_id AND (domain_name LIKE :descendant ESCAPE '!'";
        $params = ['user_id' => $userId, 'descendant' => $descendantPattern];
        $types = [];

        if ($ancestors !== []) {
            $sql .= ' OR domain_name IN (:ancestors)';
            $params['ancestors'] = $ancestors;
            $types['ancestors'] = ArrayParameterType::STRING;
        }

        $sql .= ') LIMIT 1';

        $row = $this->connection->fetchAssociative($sql, $params, $types);

        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'domain_name' => (string) $row['domain_name'],
        ];
    }

    /**
     * Insert a zone row and return its new id.
     *
     * @param array<string, mixed> $data column => value pairs for the
     *        `user_domains` insert; for the canonical key set see
     *        ZoneService::create() / createSlaveZone()
     * @return int the new zone id
     */
    public function create(array $data): int
    {
        $this->connection->insert('user_domains', $data);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Set a zone's DNSSEC flag and bump updated_at.
     */
    public function updateDnssec(int $id, bool $enabled): void
    {
        $this->connection->update('user_domains', [
            'dnssec_enabled' => $enabled ? 1 : 0,
            'updated_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }

    /**
     * Delete one zone row by id (panel DB only; PowerDNS removal is the
     * service's responsibility).
     */
    public function delete(int $id): void
    {
        $this->connection->delete('user_domains', ['id' => $id]);
    }

    /**
     * Zones in a given status whose status_changed_at is at or before $cutoffDate
     * (drives the suspension/deletion lifecycle worker). Each row is a
     * `user_domains` row plus `ns_group_name` – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findByStatus(string $status, string $cutoffDate): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT ud.*, ng.name AS ns_group_name
             FROM user_domains ud
             LEFT JOIN ns_groups ng ON ng.id = ud.ns_group_id
             WHERE ud.status = :status AND ud.status_changed_at <= :cutoff',
            ['status' => $status, 'cutoff' => $cutoffDate]
        );
    }

    /**
     * Set a zone's status and stamp status_changed_at + updated_at.
     */
    public function updateStatus(int $id, string $status): void
    {
        $now = $this->now();

        $this->connection->update('user_domains', [
            'status' => $status,
            'status_changed_at' => $now,
            'updated_at' => $now,
        ], ['id' => $id]);
    }

    /**
     * Bulk-transition all of a user's zones from one status to another (e.g.
     * active->suspended when an administrator suspends the user, and back).
     *
     * @return int number of zones updated
     */
    public function updateStatusForUser(int $userId, string $fromStatus, string $toStatus): int
    {
        $now = $this->now();

        return (int) $this->connection->executeStatement(
            'UPDATE user_domains SET status = :to_status, status_changed_at = :now, updated_at = :now
             WHERE user_id = :user_id AND status = :from_status',
            [
                'to_status' => $toStatus,
                'now' => $now,
                'user_id' => $userId,
                'from_status' => $fromStatus,
            ]
        );
    }

    /**
     * Permanently delete the given zone rows in one statement (no-op on empty
     * input). Final step of the deletion lifecycle.
     *
     * @param list<int> $ids
     */
    public function deleteByIds(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->connection->executeStatement(
            'DELETE FROM user_domains WHERE id IN (?)',
            [$ids],
            [ArrayParameterType::INTEGER]
        );
    }

    /**
     * All of a user's zones in a given status, joined with `ns_group_name`.
     * Each row is a `user_domains` row – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findByUserIdAndStatus(int $userId, string $status): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT ud.*, ng.name AS ns_group_name
             FROM user_domains ud
             LEFT JOIN ns_groups ng ON ng.id = ud.ns_group_id
             WHERE ud.user_id = :user_id AND ud.status = :status',
            ['user_id' => $userId, 'status' => $status]
        );
    }

    /**
     * Active zones of an NS group, primary and secondary: its nameservers hold copies of
     * both. Bare table rows (no NS-group JOIN); for the column set see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findActiveByNsGroup(int $nsGroupId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM user_domains WHERE ns_group_id = :ns_group_id AND status = :status',
            ['ns_group_id' => $nsGroupId, 'status' => 'active']
        );
    }

    /**
     * Mark all active zones of an NS group, primary and secondary, as pending re-sync.
     *
     * Called when the group's server set, master IP, or a member server's
     * hostname/IP changes. The async sync worker (app:dns:sync) then re-runs
     * the full sync for each: it (re)creates the zone on every current slave
     * server, so newly added servers receive existing zones, and rebuilds the
     * SOA + NS rrsets of primary zones from the group's current hostnames.
     *
     * @return int Number of zones marked
     */
    public function markGroupPending(int $nsGroupId): int
    {
        return (int) $this->connection->executeStatement(
            "UPDATE user_domains
             SET sync_status = 'pending', updated_at = :now
             WHERE ns_group_id = :ns_group_id
               AND status = 'active'",
            ['ns_group_id' => $nsGroupId, 'now' => $this->now()]
        );
    }

    /**
     * Mark all active master zones owned by a user as pending re-sync.
     *
     * Called when the user re-applies their NS aliases to existing zones. The
     * async sync worker (app:dns:sync) then re-runs the full master-zone sync
     * for each, rebuilding the SOA + NS rrsets from the user's current effective
     * hostnames (aliases where configured, server defaults otherwise). Zones
     * without aliases are re-synced to the same state, so the operation is
     * idempotent. Slave zones are untouched: they carry no Nimisto-owned NS rrset.
     *
     * @return int Number of zones marked
     */
    public function markUserZonesPending(int $userId): int
    {
        return (int) $this->connection->executeStatement(
            "UPDATE user_domains
             SET sync_status = 'pending', updated_at = :now
             WHERE user_id = :user_id
               AND type = 'master'
               AND status = 'active'",
            ['user_id' => $userId, 'now' => $this->now()]
        );
    }

    /**
     * Count a user's zones with a row-level lock (SELECT ... FOR UPDATE) to
     * close the TOCTOU window on the quota check. Must run inside a transaction.
     */
    public function countByUserIdForUpdate(int $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE user_id = :user_id FOR UPDATE',
            ['user_id' => $userId]
        );
    }

    /**
     * Count an NS group's zones excluding those already marked pending_delete
     * (used to block deleting a group still holding live zones).
     */
    public function countByNsGroup(int $nsGroupId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE ns_group_id = :ns_group_id AND status != :deleted',
            ['ns_group_id' => $nsGroupId, 'deleted' => 'pending_delete']
        );
    }

    /**
     * Update arbitrary columns of one zone row.
     *
     * @param array<string, mixed> $data column => value pairs to write to the
     *        `user_domains` row (e.g. pdns_domain_id, updated_at)
     */
    public function update(int $id, array $data): void
    {
        $this->connection->update('user_domains', $data, ['id' => $id]);
    }

    /**
     * Set a zone's sync_status and sync_error; when the status is `synced`,
     * synced_at is stamped as well.
     */
    public function updateSyncStatus(int $id, string $status, ?string $error): void
    {
        $now = $this->now();

        $data = [
            'sync_status' => $status,
            'sync_error' => $error,
            'updated_at' => $now,
        ];

        if ($status === 'synced') {
            $data['synced_at'] = $now;
        }

        $this->connection->update('user_domains', $data, ['id' => $id]);
    }

    /**
     * Zones awaiting sync (sync_status in pending or failed), the longest untouched
     * first, capped at $limit: a failed one goes to the back of the queue. A zone left in
     * `syncing` for ten minutes belongs to a process that died, and is picked up again. Drained by the app:dns:sync worker. Each row is a
     * `user_domains` row plus `ns_group_name` – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findPendingSync(int $limit = 50): array
    {
        return $this->connection->fetchAllAssociative(
            sprintf(
                "SELECT ud.*, ng.name AS ns_group_name
                 FROM user_domains ud
                 LEFT JOIN ns_groups ng ON ng.id = ud.ns_group_id
                 WHERE (ud.sync_status IN ('pending', 'failed')
                        OR (ud.sync_status = 'syncing' AND ud.updated_at < :abandoned))
                   AND ud.status <> 'pending_delete'
                 ORDER BY ud.updated_at ASC
                 LIMIT %d",
                $limit
            ),
            ['abandoned' => $this->now('-10 minutes')]
        );
    }
}
