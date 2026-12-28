<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Data access for `two_factor_recovery_codes`: single-use 2FA recovery codes stored
 * as SHA-256 hashes. Generation, constant-time verification, and consumption logic
 * live in {@see \App\Service\TwoFactorService}; this repository only persists and
 * queries the rows.
 *
 * @see \App\Service\TwoFactorService generateRecoveryCodes() / verifyRecoveryCode()
 * @see docs/architecture/02-database-schema.md `two_factor_recovery_codes` table
 */
class RecoveryCodeRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Find an unused recovery code for a user by its hash.
     *
     * @return array{id: int, user_id: int, code_hash: string, used_at: string|null, created_at: string}|null
     */
    public function findUnusedByUserIdAndHash(int $userId, string $codeHash): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM two_factor_recovery_codes WHERE user_id = :user_id AND code_hash = :code_hash AND used_at IS NULL',
            ['user_id' => $userId, 'code_hash' => $codeHash]
        ) ?: null;
    }

    /**
     * Insert a recovery-code row.
     *
     * @param array{user_id: int, code_hash: string, used_at: string|null, created_at: string} $data
     * @return int the new row id
     */
    public function create(array $data): int
    {
        $this->connection->insert('two_factor_recovery_codes', $data);

        return (int) $this->connection->lastInsertId();
    }

    /** Mark a recovery code consumed by setting `used_at` to the given timestamp. */
    public function markUsed(int $id, string $now): void
    {
        $this->connection->update('two_factor_recovery_codes', [
            'used_at' => $now,
        ], ['id' => $id]);
    }

    /** Delete all of a user's recovery codes (on 2FA disable or regeneration). */
    public function deleteByUserId(int $userId): void
    {
        $this->connection->delete('two_factor_recovery_codes', ['user_id' => $userId]);
    }

    /** Count a user's remaining (unused) recovery codes. */
    public function countUnused(int $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM two_factor_recovery_codes WHERE user_id = :user_id AND used_at IS NULL',
            ['user_id' => $userId]
        );
    }
}
