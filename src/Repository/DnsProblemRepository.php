<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for the `dns_problems` table: open/resolved DNS-health findings
 * per zone, with edge-triggered detection and admin-alert bookkeeping. Backs
 * the health-check command.
 *
 * @see \App\Repository\UserDomainRepository the joined `user_domains` table
 * @see docs/architecture/02-database-schema.md `dns_problems` column definitions
 */
class DnsProblemRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * One problem by id, or null. Canonical `dns_problems` row – see
     * docs/architecture/02-database-schema.md.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM dns_problems WHERE id = :id',
            ['id' => $id]
        ) ?: null;
    }

    /**
     * A zone's open problems (severity then most-recent first). Each is a
     * `dns_problems` row – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findByDomainId(int $userDomainId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM dns_problems WHERE user_domain_id = :id AND resolved_at IS NULL ORDER BY severity DESC, last_detected_at DESC',
            ['id' => $userDomainId]
        );
    }

    /**
     * Every open problem (optionally filtered by severity), ordered
     * critical->low then most-recent. Each row is a `dns_problems` row plus the
     * `zone_name`, `user_email`, `user_name` join columns – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findAllUnresolved(?string $severity = null): array
    {
        $sql = 'SELECT dp.*, ud.domain_name AS zone_name, u.email AS user_email, u.name AS user_name
                FROM dns_problems dp
                LEFT JOIN user_domains ud ON ud.id = dp.user_domain_id
                LEFT JOIN users u ON u.id = ud.user_id
                WHERE dp.resolved_at IS NULL';
        $params = [];

        if ($severity !== null && $severity !== '') {
            $sql .= ' AND dp.severity = :severity';
            $params['severity'] = $severity;
        }

        $sql .= ' ORDER BY FIELD(dp.severity, \'critical\', \'high\', \'medium\', \'low\'), dp.last_detected_at DESC';

        return $this->connection->fetchAllAssociative($sql, $params);
    }

    /**
     * Insert a new open problem or refresh an existing one.
     *
     * @param array<string, mixed> $details
     *
     * @return bool true when this is a newly detected problem (no open problem of
     *              this type existed), false when an already-open problem was just
     *              refreshed. Callers use this to fire edge-triggered side effects
     *              (e.g. the zone.health.problem webhook) only on the first
     *              detection, never on every subsequent health-check run.
     */
    public function upsert(int $userDomainId, string $domainName, string $problemType, array $details, string $severity, string $now): bool
    {
        $existing = $this->connection->fetchAssociative(
            'SELECT id FROM dns_problems WHERE user_domain_id = :domain_id AND problem_type = :type AND resolved_at IS NULL',
            ['domain_id' => $userDomainId, 'type' => $problemType]
        );

        if ($existing) {
            $this->connection->update('dns_problems', [
                'details' => json_encode($details, \JSON_THROW_ON_ERROR),
                'severity' => $severity,
                'last_detected_at' => $now,
            ], ['id' => $existing['id']]);

            return false;
        }

        $this->connection->insert('dns_problems', [
            'user_domain_id' => $userDomainId,
            'domain_name' => $domainName,
            'problem_type' => $problemType,
            'details' => json_encode($details, \JSON_THROW_ON_ERROR),
            'severity' => $severity,
            'first_detected_at' => $now,
            'last_detected_at' => $now,
        ]);

        return true;
    }

    /**
     * Mark one problem resolved (stamp resolved_at).
     */
    public function resolve(int $id, string $now): void
    {
        $this->connection->update('dns_problems', [
            'resolved_at' => $now,
        ], ['id' => $id]);
    }

    /**
     * Resolve all open problems of a type for a zone (e.g. once the underlying
     * issue clears on the next health check).
     *
     * @return int number of problems resolved
     */
    public function resolveByDomainAndType(int $userDomainId, string $problemType, string $now): int
    {
        return $this->connection->executeStatement(
            'UPDATE dns_problems SET resolved_at = :now WHERE user_domain_id = :domain_id AND problem_type = :type AND resolved_at IS NULL',
            ['now' => $now, 'domain_id' => $userDomainId, 'type' => $problemType]
        );
    }

    /**
     * Count all open (unresolved) problems across every zone.
     */
    public function countUnresolved(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM dns_problems WHERE resolved_at IS NULL'
        );
    }

    /**
     * Open problems that have not yet had an admin alert sent. The health-check
     * command alerts on these only, so a problem that is still open from an
     * earlier run (notified_at already stamped) does not re-notify on every
     * 30-minute cron pass. Each is a `dns_problems` row – see findById().
     *
     * @return list<array<string, mixed>>
     */
    public function findUnnotified(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM dns_problems
             WHERE resolved_at IS NULL AND notified_at IS NULL
             ORDER BY FIELD(severity, \'critical\', \'high\', \'medium\', \'low\'), first_detected_at ASC'
        );
    }

    /**
     * Stamp the given problems as alerted so they are not notified again while
     * they remain open. A reappearing problem (resolved then re-detected) gets a
     * fresh row with notified_at NULL, so it is correctly alerted anew.
     *
     * @param list<int> $ids
     */
    public function markNotified(array $ids, string $now): void
    {
        if ($ids === []) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE dns_problems SET notified_at = :now WHERE id IN (:ids)',
            ['now' => $now, 'ids' => $ids],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        );
    }
}
