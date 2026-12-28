<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Backing store for SettingsService: the `settings` key/value table
 * (`id` bigint unsigned PK, `key` varchar(100) UNIQUE, `value` text,
 * `updated_at`). Single-column reads/writes keyed by `key` only; all typing,
 * defaults and the settings contract live one layer up in SettingsService.
 *
 * @see SettingsService the typed accessor layer and only caller
 * @see docs/architecture/02-database-schema.md `settings` table
 */
class SettingsRepository
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Raw stored value for a key, or null when the key is absent.
     */
    public function get(string $key): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT value FROM settings WHERE `key` = :key',
            ['key' => $key]
        );

        return $value !== false ? (string) $value : null;
    }

    /**
     * Upserts a key to $value, stamping `updated_at` (UTC). Insert on a new key,
     * update on an existing one (`ON DUPLICATE KEY`).
     */
    public function set(string $key, string $value): void
    {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $this->connection->executeStatement(
            'INSERT INTO settings (`key`, value, updated_at) VALUES (:key, :value, :updated_at)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
            ['key' => $key, 'value' => $value, 'updated_at' => $now]
        );
    }

    /**
     * Every setting as a key => value map, ordered by key.
     *
     * @return array<string, mixed> `settings.key` => `settings.value`
     */
    public function getAll(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `key`, value FROM settings ORDER BY `key` ASC'
        );

        $settings = [];
        foreach ($rows as $row) {
            $settings[$row['key']] = $row['value'];
        }

        return $settings;
    }
}
