<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * DBAL access to the `zone_ns_group_migrations` table: the record of which NS
 * group a zone has left and when its copies there may be removed, so the old
 * group's nameservers keep answering while the customer updates the delegation
 * at their registrar. A row is "open" while `drained_at IS NULL`.
 *
 * `drain_after` and `drained_at` are UTC `DATETIME` values, taken from the
 * caller's clock so the dev simulated clock can drive the drain.
 *
 * @see \App\Service\ZoneService::changeNsGroup() opens and cancels rows
 * @see \App\Command\ZoneLifecycleCommand the `app:zone:lifecycle` cron that drains due rows
 * @see docs/architecture/02-database-schema.md `zone_ns_group_migrations` column definitions
 */
class ZoneNsGroupMigrationRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Record that a zone left `$oldNsGroupId` for `$newNsGroupId` and that its
     * copies on the old group's servers may be removed from `$drainAfter` on.
     *
     * @param string $drainAfter UTC datetime string (`Y-m-d H:i:s`)
     * @return int the new tracking row id
     */
    public function open(int $zoneId, int $oldNsGroupId, int $newNsGroupId, string $drainAfter): int
    {
        $this->connection->executeStatement(
            'INSERT INTO zone_ns_group_migrations
                (user_domain_id, old_ns_group_id, new_ns_group_id, drain_after, drained_at, created_at)
             VALUES (:zone_id, :old_group_id, :new_group_id, :drain_after, NULL, UTC_TIMESTAMP())',
            [
                'zone_id' => $zoneId,
                'old_group_id' => $oldNsGroupId,
                'new_group_id' => $newNsGroupId,
                'drain_after' => $drainAfter,
            ],
        );

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Cancel every open drain of `$nsGroupId` for this zone – "the zone is back
     * on this group, there is nothing to remove". Returns how many rows were
     * deleted.
     */
    public function deleteOpen(int $zoneId, int $nsGroupId): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM zone_ns_group_migrations
             WHERE user_domain_id = :zone_id AND old_ns_group_id = :ns_group_id AND drained_at IS NULL',
            ['zone_id' => $zoneId, 'ns_group_id' => $nsGroupId],
        );
    }

    /**
     * The NS groups this zone still has an undrained copy on – the groups every
     * delete / prune path has to take into account while the window is open.
     *
     * @return list<int> `ns_groups` ids
     */
    public function findOpenGroupIdsByZone(int $zoneId): array
    {
        return array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT old_ns_group_id
                 FROM zone_ns_group_migrations
                 WHERE user_domain_id = :zone_id AND drained_at IS NULL',
                ['zone_id' => $zoneId],
            ),
        );
    }

    /**
     * Open rows whose grace period has elapsed, oldest first – the work list the
     * `app:zone:lifecycle` cron drains. Joins `user_domains` for the zone name
     * (the drain always runs while the zone row exists, so the name is not
     * denormalised here).
     *
     * @param string $now UTC datetime string (`Y-m-d H:i:s`)
     * @return list<array{id: int, user_domain_id: int, domain_name: string, old_ns_group_id: int, new_ns_group_id: int}>
     */
    public function findDue(string $now, int $limit = 200): array
    {
        /** @var list<array{id: int|string, user_domain_id: int|string, domain_name: string, old_ns_group_id: int|string, new_ns_group_id: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            sprintf(
                'SELECT m.id, m.user_domain_id, d.domain_name, m.old_ns_group_id, m.new_ns_group_id
                 FROM zone_ns_group_migrations m
                 INNER JOIN user_domains d ON d.id = m.user_domain_id
                 WHERE m.drained_at IS NULL AND m.drain_after <= :now
                 ORDER BY m.drain_after ASC
                 LIMIT %d',
                max(1, $limit),
            ),
            ['now' => $now],
        );

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'user_domain_id' => (int) $row['user_domain_id'],
            'domain_name' => (string) $row['domain_name'],
            'old_ns_group_id' => (int) $row['old_ns_group_id'],
            'new_ns_group_id' => (int) $row['new_ns_group_id'],
        ], $rows);
    }

    /**
     * Close one tracking row after its zone's copies were removed from the old
     * group's servers.
     *
     * @param string $now UTC datetime string (`Y-m-d H:i:s`)
     */
    public function markDrained(int $id, string $now): void
    {
        $this->connection->update('zone_ns_group_migrations', ['drained_at' => $now], ['id' => $id]);
    }

    /** Moves that still have to remove zones from the servers of this group. */
    public function countOpenByOldGroup(int $nsGroupId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM zone_ns_group_migrations WHERE old_ns_group_id = ? AND drained_at IS NULL',
            [$nsGroupId],
        );
    }
}
