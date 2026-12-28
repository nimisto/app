<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * DBAL access to the `api_keys` table: lookups by user, id, owner-scoped id, and
 * key hash (the authenticator's path), plus create / delete / last-used and
 * key-hash updates. `permissions` is stored as raw JSON in this row;
 * {@see \App\Service\ApiKeyService::getKeysForUser()} decodes it for callers.
 */
class ApiKeyRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * All of a user's keys, newest first. Each entry is an `api_keys` row – see
     * {@see findById()} for the column shape.
     *
     * @return list<array<string, mixed>> `api_keys` rows
     */
    public function findByUserId(int $userId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM api_keys WHERE user_id = :user_id ORDER BY created_at DESC',
            ['user_id' => $userId]
        );
    }

    /**
     * One key by id. The canonical `api_keys` row shape for the subsystem.
     *
     * @return array{
     *     id: int,
     *     user_id: int,
     *     name: string,
     *     key_hash: string,
     *     key_prefix: string,
     *     permissions: string,
     *     last_used_at: string|null,
     *     expires_at: string|null,
     *     created_at: string
     * }|null `permissions` is raw JSON; `key_hash` is the HMAC-SHA256 hash (never exposed). See docs/architecture/02-database-schema.md
     */
    public function findById(int $id): ?array
    {
        /** @var array{id: int, user_id: int, name: string, key_hash: string, key_prefix: string, permissions: string, last_used_at: string|null, expires_at: string|null, created_at: string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM api_keys WHERE id = :id',
            ['id' => $id]
        );

        return $row ?: null;
    }

    /**
     * One key by id scoped to its owner (the revoke path); null when absent or not owned.
     *
     * @return array<string, mixed>|null an `api_keys` row – see {@see findById()}
     */
    public function findByIdAndUserId(int $id, int $userId): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM api_keys WHERE id = :id AND user_id = :user_id',
            ['id' => $id, 'user_id' => $userId]
        ) ?: null;
    }

    /**
     * One key by its storage hash – the authenticator's lookup. Null when no key matches.
     *
     * @return array<string, mixed>|null an `api_keys` row – see {@see findById()}
     */
    public function findByKeyHash(string $keyHash): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM api_keys WHERE key_hash = :key_hash',
            ['key_hash' => $keyHash]
        ) ?: null;
    }

    /**
     * Insert a key row and return its new id.
     *
     * @param array<string, mixed> $data column => value (`permissions` as a JSON string)
     */
    public function create(array $data): int
    {
        $this->connection->insert('api_keys', $data);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Permanently delete a key by id (the revoke path).
     */
    public function delete(int $id): void
    {
        $this->connection->delete('api_keys', ['id' => $id]);
    }

    /**
     * Stamp `last_used_at` to now (UTC) on each authenticated use.
     */
    public function updateLastUsed(int $id): void
    {
        $this->connection->update('api_keys', [
            'last_used_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ], ['id' => $id]);
    }
}
