<?php

declare(strict_types=1);

namespace App\Entity;

use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The authenticated account: the only ORM-style entity in this DBAL codebase and
 * the Symfony Security identity returned by every authenticator. It is an immutable
 * read model hydrated from a `users` row (plus a few joined label columns) via
 * {@see User::fromArray()}; mutations go through {@see \App\Repository\UserRepository},
 * never the object. `getUserIdentifier()` is the email; roles derive from the `role`
 * column. Whether an account may log in at all is governed by `status` through
 * {@see User::BLOCKED_AUTH_STATUSES} / {@see User::isAuthenticatableStatus()}.
 *
 * @see \App\Security\UserProvider loads/refreshes this entity for the firewalls
 * @see \App\Security\UserChecker enforces status at authentication time
 * @see UserInterface Symfony identity contract (roles, identifier, eraseCredentials)
 * @see docs/architecture/02-database-schema.md `users` table
 */
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    /**
     * Account statuses that may never authenticate, via any firewall. Single
     * source of truth for the form, API-key and compat authenticators.
     * The full `users.status` enum is
     * pending|trial|active|suspended|cancelled|deleted; the three listed here are
     * the blocked set, the other three may authenticate.
     */
    public const BLOCKED_AUTH_STATUSES = ['cancelled', 'suspended', 'deleted'];

    /** True when the given `users.status` value is not in {@see self::BLOCKED_AUTH_STATUSES}. */
    public static function isAuthenticatableStatus(string $status): bool
    {
        return !in_array($status, self::BLOCKED_AUTH_STATUSES, true);
    }

    public function __construct(
        private int $id,
        private string $uuid,
        private string $email,
        private string $password,
        private string $name,
        private string $role,
        private string $status,
        private string $language = 'en',
        private string $timezone = 'UTC',
        private ?string $country = null,
        private bool $twoFactorEnabled = false,
        private ?string $emailVerifiedAt = null,
        private ?string $lastLoginAt = null,
        private ?string $lastLoginIp = null,
        private string $createdAt = '',
        private string $updatedAt = '',
        private ?int $userGroupId = null,
        private bool $compatAccessEnabled = false,
        private ?string $compatAllowedIp = null,
        private ?string $compatUsername = null,
        private ?string $compatSecretHash = null,
        private ?string $compatSecretPrefix = null,
    ) {
    }

    /**
     * Hydrate the entity from a `users` row (as returned by
     * {@see \App\Repository\UserRepository::findById()} / `findByEmail()`).
     * Numeric ids and `tinyint(1)` flags are cast; absent optional keys fall back
     * to their column defaults.
     *
     * @param array{
     *     id: int|string,
     *     uuid: string,
     *     email: string,
     *     password: string,
     *     name: string,
     *     role: 'admin'|'user',
     *     status: 'pending'|'trial'|'active'|'suspended'|'cancelled'|'deleted',
     *     language?: string,
     *     timezone?: string,
     *     country?: string|null,
     *     two_factor_enabled?: int|bool,
     *     email_verified_at?: string|null,
     *     last_login_at?: string|null,
     *     last_login_ip?: string|null,
     *     created_at?: string,
     *     updated_at?: string,
     *     user_group_id?: int|string|null,
     *     compat_access_enabled?: int|bool,
     *     compat_allowed_ip?: string|null,
     *     compat_username?: string|null,
     *     compat_secret_hash?: string|null,
     *     compat_secret_prefix?: string|null
     * } $data a `users` row – see docs/architecture/02-database-schema.md
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (int) $data['id'],
            uuid: $data['uuid'],
            email: $data['email'],
            password: $data['password'],
            name: $data['name'],
            role: $data['role'],
            status: $data['status'],
            language: $data['language'] ?? 'en',
            timezone: $data['timezone'] ?? 'UTC',
            country: $data['country'] ?? null,
            twoFactorEnabled: (bool) ($data['two_factor_enabled'] ?? false),
            emailVerifiedAt: $data['email_verified_at'] ?? null,
            lastLoginAt: $data['last_login_at'] ?? null,
            lastLoginIp: $data['last_login_ip'] ?? null,
            createdAt: $data['created_at'] ?? '',
            updatedAt: $data['updated_at'] ?? '',
            userGroupId: isset($data['user_group_id']) ? (int) $data['user_group_id'] : null,
            compatAccessEnabled: (bool) ($data['compat_access_enabled'] ?? false),
            compatAllowedIp: $data['compat_allowed_ip'] ?? null,
            compatUsername: $data['compat_username'] ?? null,
            compatSecretHash: $data['compat_secret_hash'] ?? null,
            compatSecretPrefix: $data['compat_secret_prefix'] ?? null,
        );
    }

    public function isCompatAccessEnabled(): bool
    {
        return $this->compatAccessEnabled;
    }

    public function getCompatAllowedIp(): ?string
    {
        return $this->compatAllowedIp;
    }

    /** The dedicated ISPmanager compat login (no `@`), or null when not configured. */
    public function getCompatUsername(): ?string
    {
        return $this->compatUsername;
    }

    /** HMAC-SHA256 hash of the compat secret, or null when no secret has been generated. */
    public function getCompatSecretHash(): ?string
    {
        return $this->compatSecretHash;
    }

    /** The leading characters of the compat secret, for masked display; null when none. */
    public function getCompatSecretPrefix(): ?string
    {
        return $this->compatSecretPrefix;
    }

    /** True when this account's status permits authentication (see {@see self::BLOCKED_AUTH_STATUSES}). */
    public function canAuthenticate(): bool
    {
        return self::isAuthenticatableStatus($this->status);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function getCountry(): ?string
    {
        return $this->country;
    }

    public function isTwoFactorEnabled(): bool
    {
        return $this->twoFactorEnabled;
    }

    public function getEmailVerifiedAt(): ?string
    {
        return $this->emailVerifiedAt;
    }

    public function isEmailVerified(): bool
    {
        return $this->emailVerifiedAt !== null;
    }

    public function getLastLoginAt(): ?string
    {
        return $this->lastLoginAt;
    }

    public function getLastLoginIp(): ?string
    {
        return $this->lastLoginIp;
    }

    public function getCreatedAt(): string
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): string
    {
        return $this->updatedAt;
    }

    public function getUserGroupId(): ?int
    {
        return $this->userGroupId;
    }

    /** True when `role` is `admin` (drives `ROLE_ADMIN`, see {@see self::getRoles()}). */
    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** True for a usable account – status `active` or `trial` (a trial is treated as active). */
    public function isActive(): bool
    {
        return $this->status === 'active' || $this->status === 'trial';
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    // --- Symfony UserInterface ---

    /** The login identifier is the email address. */
    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /**
     * @return list<string> always `ROLE_USER`, plus `ROLE_ADMIN` when `role` is `admin`
     */
    public function getRoles(): array
    {
        $roles = ['ROLE_USER'];

        if ($this->role === 'admin') {
            $roles[] = 'ROLE_ADMIN';
        }

        return $roles;
    }

    /** No-op: the entity holds only the already-hashed password, no transient plaintext to clear. */
    public function eraseCredentials(): void
    {
    }
}
