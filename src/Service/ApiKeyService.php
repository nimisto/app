<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\ApiKeyRepository;
use App\Validator\ValidationHelper;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Lifecycle of REST API keys: generation, the fixed scope catalog, validation,
 * revocation, and the hashing scheme used to store and later match keys. A key is
 * `nim_` + 40 alphanumeric characters; only its 8-char prefix and an
 * HMAC-SHA256 hash (keyed with `APP_SECRET`) are persisted, so the raw value is
 * available exactly once at creation. The authenticator matches an incoming key
 * by hashing it the same way. Consumed by the v1
 * {@see \App\Controller\Api\V1\AccountController} and the panel
 * {@see \App\Controller\Settings\ApiKeyController}.
 *
 * @see ApiKeyRepository api_keys persistence
 * @see \App\Security\ApiKeyAuthenticator key matching on the api firewall
 */
class ApiKeyService
{
    private const AVAILABLE_PERMISSIONS = [
        'zones.read',
        'zones.write',
        'records.read',
        'records.write',
        'webhooks.read',
        'webhooks.write',
        // Required for an API key to exercise admin-API endpoints; without it
        // an admin user's key does not carry ROLE_ADMIN.
        'admin',
    ];

    /**
     * Operator-only scopes: hidden from the create-key form for non-admins and
     * stripped from a non-admin's submission. Access is additionally enforced at
     * the endpoint (`admin` grants ROLE_ADMIN), so this filtering is UX/hygiene, not
     * the security boundary.
     */
    private const ADMIN_ONLY_PERMISSIONS = [
        'admin',
    ];

    private const MAX_NAME_LENGTH = 255;

    public function __construct(
        private ApiKeyRepository $apiKeyRepository,
        private AuditLogService $auditLogService,
        private NotificationService $notificationService,
        private TranslatorInterface $translator,
        private string $appSecret,
    ) {
    }

    /**
     * The user's keys with `permissions` decoded from JSON to a list. Each entry is
     * an `api_keys` row (the `key_hash` is present but never surfaced to clients –
     * see docs/architecture/02-database-schema.md).
     *
     * @return list<array<string, mixed>> `api_keys` rows, `permissions` as a decoded list
     */
    public function getKeysForUser(int $userId): array
    {
        $keys = $this->apiKeyRepository->findByUserId($userId);

        return array_map(function (array $key): array {
            $key['permissions'] = json_decode($key['permissions'] ?? '[]', true, 512, \JSON_THROW_ON_ERROR);

            return $key;
        }, $keys);
    }

    /**
     * Generate, hash, and store a new key, then audit-log and notify the owner.
     * The returned `key` is the only time the raw value exists; only its hash and
     * prefix are persisted.
     *
     * @param list<string> $permissions scopes to grant (subset of {@see getAvailablePermissions()})
     * @param string|null  $expiresAt   last day the key works, `Y-m-d` in UTC, or null for no expiry
     *
     * @return array{id: int, key: string, key_prefix: string} the new id, the one-time raw key, and its prefix
     */
    public function createKey(int $userId, string $name, array $permissions, ?string $expiresAt): array
    {
        $key = $this->generateKey();
        $keyPrefix = substr($key, 0, 8);

        $id = $this->apiKeyRepository->create([
            'user_id' => $userId,
            'name' => trim($name),
            'key_hash' => $this->hashKey($key),
            'key_prefix' => $keyPrefix,
            'permissions' => json_encode(array_values($permissions), \JSON_THROW_ON_ERROR),
            'expires_at' => $expiresAt === null ? null : $expiresAt . ' 23:59:59',
            'created_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('api_key.create', 'api_key', (string) $id, [
            'name' => trim($name),
            'permissions' => $permissions,
        ]);

        $this->notificationService->notify(
            $userId,
            'security',
            $this->translator->trans('notification.security.api_key_created_title'),
            $this->translator->trans('notification.security.api_key_created_message', ['%name%' => trim($name)]),
        );

        return [
            'id' => $id,
            'key' => $key,
            'key_prefix' => $keyPrefix,
        ];
    }

    /**
     * Revoke (delete) a key the user owns, audit-logging and notifying on success.
     *
     * @return bool false when the key does not exist or is not owned by the user
     */
    public function revokeKey(int $id, int $userId): bool
    {
        $key = $this->apiKeyRepository->findByIdAndUserId($id, $userId);

        if ($key === null) {
            return false;
        }

        $this->apiKeyRepository->delete($id);

        $this->auditLogService->logAction('api_key.revoke', 'api_key', (string) $id, [
            'name' => $key['name'],
        ]);

        $this->notificationService->notify(
            $userId,
            'security',
            $this->translator->trans('notification.security.api_key_revoked_title'),
            $this->translator->trans('notification.security.api_key_revoked_message', ['%name%' => $key['name']]),
        );

        return true;
    }

    /**
     * Validate a create request: name presence/length/no-HTML, at least one known
     * scope, and an `expires_at` that parses and is not in the past.
     *
     * @param list<string> $permissions requested scopes (unknown ones are ignored for the "at least one" check)
     *
     * @return array<string, string|TranslatableMessage> field => error map, empty when valid
     */
    public function validateCreate(string $name, array $permissions, ?string $expiresAt): array
    {
        $errors = [];

        $name = trim($name);

        if ($name === '') {
            $errors['name'] = 'settings.api_keys.name_required';
        } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $errors['name'] = 'settings.api_keys.name_too_long';
        } elseif (ValidationHelper::containsHtml($name)) {
            $errors['name'] = new TranslatableMessage('validator.string.contains_html', [], 'validators');
        }

        $validPermissions = array_intersect($permissions, self::AVAILABLE_PERMISSIONS);
        if ($validPermissions === []) {
            $errors['permissions'] = 'settings.api_keys.permissions_required';
        }

        if ($expiresAt !== null && $expiresAt !== '') {
            $date = \DateTimeImmutable::createFromFormat('Y-m-d', $expiresAt, new \DateTimeZone('UTC'));
            if ($date === false) {
                $errors['expires_at'] = 'settings.api_keys.expiration_invalid';
            } elseif ($date->setTime(23, 59, 59) < new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
                $errors['expires_at'] = 'settings.api_keys.expiration_past';
            }
        }

        return $errors;
    }

    /**
     * The fixed scope catalog a key may hold: the `zones`/`records`/`webhooks`
     * read-write pairs and `admin` (required for the admin API).
     *
     * @return string[] available scope identifiers
     */
    public static function getAvailablePermissions(): array
    {
        return self::AVAILABLE_PERMISSIONS;
    }

    /**
     * The scopes a given user may select in the create-key form: the full catalog
     * for admins, or the catalog minus the operator-only scopes ({@see
     * ADMIN_ONLY_PERMISSIONS}) for everyone else.
     *
     * @return list<string> selectable scope identifiers
     */
    public static function getSelectablePermissions(bool $isAdmin): array
    {
        if ($isAdmin) {
            return array_values(self::AVAILABLE_PERMISSIONS);
        }

        return array_values(array_diff(self::AVAILABLE_PERMISSIONS, self::ADMIN_ONLY_PERMISSIONS));
    }

    private function generateKey(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $key = 'nim_';

        for ($i = 0; $i < 40; $i++) {
            $key .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $key;
    }

    /**
     * The storage hash for a raw key: HMAC-SHA256 keyed with `APP_SECRET`. Used at
     * creation and by the authenticator to look a key up by hash.
     */
    public function hashKey(string $key): string
    {
        return hash_hmac('sha256', $key, $this->appSecret);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
