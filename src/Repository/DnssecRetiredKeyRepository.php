<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * DBAL access to the `dnssec_retired_keys` table: the record of which PowerDNS
 * cryptokeys a rotation superseded and since when, so the retention worker can delete
 * them once their grace period has elapsed. Until then they keep signing. `pdns_zone_name` keeps its trailing
 * dot (the PowerDNS canonical name); `retired_at` is a UTC `DATETIME`.
 *
 * @see \App\Service\DnssecService record() writer (rotateKey, completeKskRollover) + cleanupRetiredKeys() consumer
 * @see \App\Command\DnssecKeyCleanupCommand the `app:dns:cleanup-dnssec-keys` cron
 * @see docs/architecture/02-database-schema.md `dnssec_retired_keys` column definitions
 */
class DnssecRetiredKeyRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Record (or refresh) that a cryptokey was superseded. Idempotent on the
     * (zone, key id) pair: re-recording the same key updates `retired_at` rather
     * than inserting a duplicate.
     *
     * @param string $pdnsZoneName the PowerDNS canonical zone name (with trailing dot)
     * @param int    $pdnsKeyId    the PowerDNS cryptokey id
     * @param string $keyType      'ksk' or 'zsk'
     * @param string $retiredAt    UTC datetime string (`Y-m-d H:i:s`)
     */
    public function record(int $userDomainId, string $pdnsZoneName, int $pdnsKeyId, string $keyType, string $retiredAt): void
    {
        $this->connection->executeStatement(
            'INSERT INTO dnssec_retired_keys (user_domain_id, pdns_zone_name, pdns_key_id, key_type, retired_at)
             VALUES (:user_domain_id, :pdns_zone_name, :pdns_key_id, :key_type, :retired_at)
             ON DUPLICATE KEY UPDATE retired_at = VALUES(retired_at), user_domain_id = VALUES(user_domain_id), key_type = VALUES(key_type)',
            [
                'user_domain_id' => $userDomainId,
                'pdns_zone_name' => $pdnsZoneName,
                'pdns_key_id' => $pdnsKeyId,
                'key_type' => $keyType,
                'retired_at' => $retiredAt,
            ],
        );
    }

    /**
     * PowerDNS ids of all tracked keys of one zone, whatever their age.
     *
     * @return list<int>
     */
    public function findKeyIdsForZone(string $pdnsZoneName): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT pdns_key_id FROM dnssec_retired_keys WHERE pdns_zone_name = :zone',
            ['zone' => $pdnsZoneName],
        ));
    }

    /**
     * The distinct zones that have at least one tracked key retired at or before
     * `$cutoff` – the work list the cleanup cron iterates.
     *
     * @return list<array{user_domain_id: int, pdns_zone_name: string}>
     */
    public function findZonesWithDueKeys(string $cutoff): array
    {
        /** @var list<array{user_domain_id: int|string, pdns_zone_name: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT user_domain_id, pdns_zone_name
             FROM dnssec_retired_keys
             WHERE retired_at <= :cutoff
             GROUP BY user_domain_id, pdns_zone_name
             ORDER BY user_domain_id ASC',
            ['cutoff' => $cutoff],
        );

        return array_map(static fn(array $row): array => [
            'user_domain_id' => (int) $row['user_domain_id'],
            'pdns_zone_name' => (string) $row['pdns_zone_name'],
        ], $rows);
    }

    /**
     * Tracked keys of one zone retired at or before `$cutoff`, oldest first.
     *
     * @return list<array{id: int, pdns_key_id: int, key_type: string, retired_at: string}>
     */
    public function findDueForZone(string $pdnsZoneName, string $cutoff): array
    {
        /** @var list<array{id: int|string, pdns_key_id: int|string, key_type: string, retired_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, pdns_key_id, key_type, retired_at
             FROM dnssec_retired_keys
             WHERE pdns_zone_name = :zone AND retired_at <= :cutoff
             ORDER BY retired_at ASC',
            ['zone' => $pdnsZoneName, 'cutoff' => $cutoff],
        );

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'pdns_key_id' => (int) $row['pdns_key_id'],
            'key_type' => (string) $row['key_type'],
            'retired_at' => (string) $row['retired_at'],
        ], $rows);
    }

    /**
     * Delete one tracking row by its id (after the cryptokey is gone, or when the
     * row is reconciled away as stale).
     */
    public function delete(int $id): void
    {
        $this->connection->delete('dnssec_retired_keys', ['id' => $id]);
    }
}
