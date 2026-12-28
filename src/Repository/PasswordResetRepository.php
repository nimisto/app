<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for `password_resets`: single-use password-reset tokens keyed by email.
 * Only the SHA-256 token hash is stored, never the raw token. Token issuance, expiry,
 * and consumption logic live in {@see \App\Service\AuthService}. The cleanup
 * helper {@see self::deleteExpired()} prunes expired tokens on a schedule via
 * `app:retention:cleanup` (daily 04:15 UTC); stale rows are also cleared
 * per-email on use or re-issue.
 *
 * @see \App\Service\AuthService createPasswordResetToken() / resetPassword()
 * @see docs/architecture/02-database-schema.md `password_resets` table
 */
class PasswordResetRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /** Insert a reset token (its hash) for an email. */
    public function create(string $email, string $tokenHash): void
    {
        $this->connection->insert('password_resets', [
            'email' => $email,
            'token' => $tokenHash,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Find the most recent reset row for a token hash.
     *
     * @return array{id: int, email: string, token: string, created_at: string}|null a `password_resets` row
     */
    public function findByToken(string $tokenHash): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM password_resets WHERE token = :token ORDER BY created_at DESC LIMIT 1',
            ['token' => $tokenHash]
        ) ?: null;
    }

    /** Delete all reset tokens for an email (after use, or before issuing a new one). */
    public function deleteByEmail(string $email): void
    {
        $this->connection->delete('password_resets', ['email' => $email]);
    }

    /** Delete reset tokens older than `$lifetimeSeconds`. Scheduled via `app:retention:cleanup` (daily 04:15 UTC). */
    public function deleteExpired(int $lifetimeSeconds = 3600): void
    {
        $this->connection->executeStatement(
            'DELETE FROM password_resets WHERE created_at < :cutoff',
            ['cutoff' => (new \DateTimeImmutable("-{$lifetimeSeconds} seconds", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')]
        );
    }
}
