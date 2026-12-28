<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Append-only log of login attempts (`login_attempts`), used to count recent
 * failures per email and per source IP. It is the data store behind the login
 * security subscriber, which writes the rows and reads these counts;
 * it is independent of the firewall's built-in `login_throttling`. The cleanup
 * helper {@see self::deleteOlderThan()} prunes old rows on a schedule via
 * `app:retention:cleanup` (daily 04:15 UTC).
 *
 * @see docs/architecture/02-database-schema.md `login_attempts` table
 */
class LoginAttemptRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Record a login attempt.
     *
     * @param array{email: string, ip_address: string, user_agent: string|null, success: int, created_at: string} $data a `login_attempts` row
     * @return int the new row id
     */
    public function create(array $data): int
    {
        $this->connection->insert('login_attempts', $data);

        return (int) $this->connection->lastInsertId();
    }

    /** Count failed attempts for an email within the last `$minutes`. */
    public function countRecentFailedByEmail(string $email, int $minutes = 15): int
    {
        $since = (new \DateTimeImmutable("-{$minutes} minutes", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM login_attempts WHERE email = :email AND success = 0 AND created_at >= :since',
            ['email' => $email, 'since' => $since]
        );
    }

    /** Count failed attempts from a source IP within the last `$minutes`. */
    public function countRecentFailedByIp(string $ip, int $minutes = 15): int
    {
        $since = (new \DateTimeImmutable("-{$minutes} minutes", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_address = :ip AND success = 0 AND created_at >= :since',
            ['ip' => $ip, 'since' => $since]
        );
    }

    /**
     * Delete attempts older than `$days`. Scheduled via `app:retention:cleanup`
     * (daily 04:15 UTC) so login_attempts does not grow unbounded.
     *
     * @return int the number of rows removed
     */
    public function deleteOlderThan(int $days = 30): int
    {
        $before = (new \DateTimeImmutable("-{$days} days", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return (int) $this->connection->executeStatement(
            'DELETE FROM login_attempts WHERE created_at < :before',
            ['before' => $before]
        );
    }
}
