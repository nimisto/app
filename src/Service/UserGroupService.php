<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\UserGroupRepository;
use App\Validator\ValidationHelper;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Owns user groups and what they allow their members.
 *
 * Limits and features: how many zones and records a member may have, how many
 * API requests per minute they may send, and which optional features they may
 * use. Every surface (panel, REST API, compat API, services) asks here. NULL
 * means no restriction, and a user without a group is not restricted either.
 * Whether administrators are exempt is the caller's decision.
 *
 * Also the admin-facing CRUD: validation (name/slug/description/limits/features,
 * slug uniqueness and format), the single-default invariant, and the guards that
 * block deactivating or deleting a group that still has members or is the
 * default. Thin queries delegate straight to UserGroupRepository.
 *
 * @see \App\Repository\UserGroupRepository row access and the canonical row shape
 * @see \App\Service\AuditLogService records create/update/delete
 */
class UserGroupService
{
    private const MAX_NAME_LENGTH = 100;
    private const MAX_SLUG_LENGTH = 50;
    private const MAX_DESCRIPTION_LENGTH = 500;
    private const MAX_LIMIT = 1_000_000_000;
    private const LIMITS = ['max_domains', 'max_records', 'api_rate_limit'];

    /**
     * Every optional feature a group can grant. The admin form renders this list
     * and the service refuses anything outside it, so adding a feature is one
     * entry here plus its `admin.user_group.feature.*` label.
     *
     * @var list<string>
     */
    public const FEATURES = ['dnssec', 'slave_zones', 'api_access', 'ns_aliases'];

    public function __construct(
        private UserGroupRepository $groupRepository,
        private AuditLogService $auditLogService,
    ) {
    }

    /**
     * @return array<string, mixed>|null a `user_groups` row – see UserGroupRepository::findById(), or null
     */
    public function getById(int $id): ?array
    {
        return $this->groupRepository->findById($id);
    }

    /**
     * @return array<string, mixed>|null a `user_groups` row – see UserGroupRepository::findById(), or null
     */
    public function getBySlug(string $slug): ?array
    {
        return $this->groupRepository->findBySlug($slug);
    }

    /**
     * @return array<string, mixed>|null the default `user_groups` row – see UserGroupRepository::findById(), or null
     */
    public function getDefault(): ?array
    {
        return $this->groupRepository->findDefault();
    }

    /**
     * @return list<array<string, mixed>> each entry is a `user_groups` row – see UserGroupRepository::findById()
     */
    public function getAll(): array
    {
        return $this->groupRepository->findAll();
    }

    /**
     * Active groups only, for assignment dropdowns.
     *
     * @return list<array<string, mixed>> each entry is a `user_groups` row – see UserGroupRepository::findById()
     */
    public function getActive(): array
    {
        return $this->groupRepository->findActive();
    }

    /**
     * Whether the user's group grants an optional feature (one of self::FEATURES).
     */
    public function hasFeature(int $userId, string $feature): bool
    {
        $features = $this->groupRepository->findLimitsByUserId($userId)['features'] ?? null;

        return $features === null || in_array($feature, $features, true);
    }

    /** How many zones the user may have, or null when unlimited. */
    public function getMaxDomains(int $userId): ?int
    {
        return $this->groupRepository->findLimitsByUserId($userId)['max_domains'] ?? null;
    }

    /** How many records the user may have across all zones, or null when unlimited. */
    public function getMaxRecords(int $userId): ?int
    {
        return $this->groupRepository->findLimitsByUserId($userId)['max_records'] ?? null;
    }

    /** How many API requests per minute the user may send, or null when unlimited. */
    public function getApiRateLimit(int $userId): ?int
    {
        return $this->groupRepository->findLimitsByUserId($userId)['api_rate_limit'] ?? null;
    }

    /**
     * Get count of users in a group.
     */
    public function countUsers(int $groupId): int
    {
        return $this->groupRepository->countUsers($groupId);
    }

    /**
     * A capped preview of the group's members.
     *
     * @return list<array{id: int, name: string, email: string, status: string, created_at: string}> – see UserGroupRepository::findUsersByGroupId()
     */
    public function getUsersByGroupId(int $groupId, int $limit = 10): array
    {
        return $this->groupRepository->findUsersByGroupId($groupId, $limit);
    }

    /**
     * Check if a slug already exists.
     */
    public function slugExists(string $slug, ?int $excludeId = null): bool
    {
        return $this->groupRepository->slugExists($slug, $excludeId);
    }

    /**
     * Create a new user group. A limit is an integer, a digit string, or
     * null / '' for unlimited; `features` is a list of self::FEATURES or null for
     * all of them. Absent limit and feature keys leave the group unrestricted.
     *
     * @param array<string, mixed> $data
     *
     * @return array{id: int}|array{errors: array<string, string|TranslatableMessage>}
     */
    public function create(array $data): array
    {
        $errors = $this->validate($data);

        if ($errors !== []) {
            return ['errors' => $errors];
        }

        // If setting as default, clear other defaults
        if (!empty($data['is_default'])) {
            $this->groupRepository->clearDefaultExcept(0);
        }

        $limits = $this->normaliseLimits($data);
        $id = $this->groupRepository->create([
            'slug' => $data['slug'],
            'name' => $data['name'],
            'description' => $data['description'] ?? '',
            'is_default' => !empty($data['is_default']),
            'is_active' => $data['is_active'] ?? true,
            'allows_registration' => !empty($data['allows_registration']),
            'sort_order' => $data['sort_order'] ?? 0,
        ] + $limits);

        $this->auditLogService->logAction('user_group.created', 'user_group', (string) $id, [
            'name' => $data['name'],
            'slug' => $data['slug'],
        ] + $limits);

        return ['id' => $id];
    }

    /**
     * Update a user group. Limits and features take the same values as in
     * create(); a key that is absent keeps its stored value.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, string|TranslatableMessage> Errors array (empty on success)
     */
    public function update(int $id, array $data): array
    {
        $group = $this->groupRepository->findById($id);

        if ($group === null) {
            return ['id' => 'admin.user_group.not_found'];
        }

        $errors = $this->validate($data, $id);

        // Check if trying to deactivate with assigned users
        if ($group['is_active'] && !($data['is_active'] ?? true)) {
            $usersCount = $this->groupRepository->countUsers($id);
            if ($usersCount > 0) {
                $errors['is_active'] = 'admin.user_group.cannot_deactivate_with_users';
                $errors['is_active_users_count'] = $usersCount;
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        // If setting as default, clear other defaults
        if (!empty($data['is_default'])) {
            $this->groupRepository->clearDefaultExcept($id);
        }

        $limits = $this->normaliseLimits($data);
        $this->groupRepository->update($id, [
            'slug' => $data['slug'],
            'name' => $data['name'],
            'description' => $data['description'] ?? '',
            'is_default' => !empty($data['is_default']),
            'is_active' => $data['is_active'] ?? true,
            'allows_registration' => !empty($data['allows_registration']),
            'sort_order' => $data['sort_order'] ?? 0,
        ] + $limits);

        $this->auditLogService->logAction('user_group.updated', 'user_group', (string) $id, [
            'name' => $data['name'],
            'slug' => $data['slug'],
        ] + $limits);

        return [];
    }

    /**
     * Delete a user group.
     *
     * @return array<string, string|TranslatableMessage> Errors array (empty on success)
     */
    public function delete(int $id): array
    {
        $group = $this->groupRepository->findById($id);

        if ($group === null) {
            return ['id' => 'admin.user_group.not_found'];
        }

        $usersCount = $this->groupRepository->countUsers($id);
        if ($usersCount > 0) {
            return ['id' => 'admin.user_group.cannot_delete_with_users'];
        }

        if ($group['is_default']) {
            return ['id' => 'admin.user_group.cannot_delete_default'];
        }

        $this->groupRepository->delete($id);

        $this->auditLogService->logAction('user_group.deleted', 'user_group', (string) $id, [
            'name' => $group['name'],
        ]);

        return [];
    }

    /**
     * Validate group data.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, string|TranslatableMessage>
     */
    private function validate(array $data, ?int $excludeId = null): array
    {
        $errors = [];

        $name = trim($data['name'] ?? '');
        $slug = trim($data['slug'] ?? '');
        $description = trim($data['description'] ?? '');

        if ($name === '') {
            $errors['name'] = 'admin.user_group.name_required';
        } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $errors['name'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_NAME_LENGTH], 'validators');
        }

        if ($slug === '') {
            $errors['slug'] = 'admin.user_group.slug_required';
        } elseif (mb_strlen($slug) > self::MAX_SLUG_LENGTH) {
            $errors['slug'] = new TranslatableMessage('validator.slug.too_long', ['%max%' => self::MAX_SLUG_LENGTH], 'validators');
        } elseif (!ValidationHelper::isValidSlug($slug)) {
            $errors['slug'] = 'admin.user_group.slug_invalid';
        } elseif ($this->slugExists($slug, $excludeId)) {
            $errors['slug'] = 'admin.user_group.slug_exists';
        }

        if (mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH) {
            $errors['description'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_DESCRIPTION_LENGTH], 'validators');
        }

        foreach (self::LIMITS as $limit) {
            $value = trim((string) ($data[$limit] ?? ''));

            // Zero is refused rather than read as "unlimited" or "none": it has
            // meant both in panels of this kind, and an empty field is unambiguous.
            if ($value !== '' && (!ctype_digit($value) || (int) $value < 1 || (int) $value > self::MAX_LIMIT)) {
                $errors[$limit] = 'admin.user_group.limit_invalid';
            }
        }

        if (array_diff($data['features'] ?? [], self::FEATURES) !== []) {
            $errors['features'] = 'admin.user_group.features_unknown';
        }

        return $errors;
    }

    /**
     * The limit and feature columns present in validated $data, as stored: an
     * empty limit becomes null, and the complete feature set becomes null too, so
     * such a group also gets the features a later version adds.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, int|list<string>|null>
     */
    private function normaliseLimits(array $data): array
    {
        $limits = [];

        foreach (self::LIMITS as $limit) {
            if (\array_key_exists($limit, $data)) {
                $value = trim((string) $data[$limit]);
                $limits[$limit] = $value === '' ? null : (int) $value;
            }
        }

        if (\array_key_exists('features', $data)) {
            $features = $data['features'] === null
                ? self::FEATURES
                : array_values(array_intersect(self::FEATURES, $data['features']));
            $limits['features'] = $features === self::FEATURES ? null : $features;
        }

        return $limits;
    }
}
