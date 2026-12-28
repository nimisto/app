<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\UserRepository;
use App\Validator\ValidationHelper;
use Doctrine\DBAL\Connection;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin-facing lifecycle for user accounts: paginated listing/search, create,
 * update, suspend/resume, soft-delete, and group reassignment. Wraps
 * UserRepository with validation, password hashing, audit logging, and the
 * side effects each transition triggers (zone suspension, notifications,
 * account e-mails). The self-service "delete my account" flow funnels through
 * deleteUser() too.
 *
 * @see \App\Repository\UserRepository the underlying `users` table access
 * @see \App\Service\ZoneService zone suspend/reactivate/delete on status change
 * @see \App\Service\AuditLogService records every mutation
 * @see docs/features/01-user-management.md the user-facing model
 */
class UserManagementService
{
    private const MAX_NAME_LENGTH = 100;
    private const MAX_EMAIL_LENGTH = 180;
    private const DEFAULT_PER_PAGE = 25;

    public function __construct(
        private UserRepository $userRepository,
        private ZoneService $zoneService,
        private UserPasswordHasherInterface $passwordHasher,
        private AuditLogService $auditLogService,
        private EmailService $emailService,
        private SettingsService $settingsService,
        private NotificationService $notificationService,
        private TranslatorInterface $translator,
        private Connection $connection,
        private PasswordPolicyService $passwordPolicy,
    ) {
    }

    private function getPerPage(): int
    {
        return $this->settingsService->getInt('pagination.items_per_page', self::DEFAULT_PER_PAGE);
    }

    /**
     * One page of users matching the filters, plus pagination metadata. `page`
     * and `perPage` are clamped to valid bounds (perPage <= 0 falls back to the
     * configured page size; page is pinned to [1, total_pages]). Each `users`
     * entry is a `users` row – see UserRepository.
     *
     * @return array{users: list<array<string, mixed>>, page: int, per_page: int, total: int, total_pages: int}
     */
    public function getUsers(int $page, int $perPage, ?string $search, ?string $status, ?string $role = null, string $sort = 'newest', ?int $userGroupId = null): array
    {
        if ($perPage <= 0) {
            $perPage = $this->getPerPage();
        }
        if ($page < 1) {
            $page = 1;
        }

        $total = $this->userRepository->countAll($search, $status, $role, $userGroupId);
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $users = $this->userRepository->findPaginated($page, $perPage, $search, $status, $role, $sort, $userGroupId);

        return [
            'users' => $users,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * @return array<string, mixed>|null a `users` row – see UserRepository, or null
     */
    public function getUserById(int $id): ?array
    {
        return $this->userRepository->findById($id);
    }

    /**
     * @return array<string, mixed>|null a `users` row – see UserRepository, or null
     */
    public function getUserByUuid(string $uuid): ?array
    {
        return $this->userRepository->findByUuid($uuid);
    }

    /**
     * Validate and create an active user, hashing the password and audit-logging
     * the creation. An `admin` role forces the group to null (admins belong to no
     * group). Defaults: the primary language, timezone `UTC`, status `active`.
     *
     * @return int|array<string, string|TranslatableMessage> the new user id on success, or validation errors keyed by field name
     */
    public function createUser(string $name, string $email, string $password, string $role, ?int $userGroupId = null): int|array
    {
        $errors = [];

        $name = trim($name);
        $email = trim($email);

        if ($name === '') {
            $errors['name'] = 'auth.name_required';
        } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $errors['name'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_NAME_LENGTH], 'validators');
        } elseif (ValidationHelper::containsHtml($name)) {
            $errors['name'] = new TranslatableMessage('validator.string.contains_html', [], 'validators');
        }

        if ($email === '') {
            $errors['email'] = 'auth.email_required';
        } elseif (mb_strlen($email) > self::MAX_EMAIL_LENGTH) {
            $errors['email'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_EMAIL_LENGTH], 'validators');
        } elseif (!ValidationHelper::isValidEmail($email)) {
            $errors['email'] = 'auth.email_invalid';
        } elseif ($this->userRepository->emailExists($email)) {
            $errors['email'] = 'auth.email_already_exists';
        }

        if ($password === '') {
            $errors['password'] = 'auth.password_required';
        } else {
            $passwordCheck = ValidationHelper::validatePasswordStrength($password);
            if ($passwordCheck !== true) {
                $errors['password'] = new TranslatableMessage($passwordCheck, [], 'validators');
            } elseif ($this->passwordPolicy->isCompromised($password)) {
                $errors['password'] = new TranslatableMessage('validator.password.too_common', [], 'validators');
            }
        }

        if (!in_array($role, ['user', 'admin'], true)) {
            $errors['role'] = 'admin.users.invalid_role';
        }

        if ($errors !== []) {
            return $errors;
        }

        // Admins should not belong to any user group
        if ($role === 'admin') {
            $userGroupId = null;
        }

        // Hash password using a temporary user object
        $tempUser = \App\Entity\User::fromArray([
            'id' => 0,
            'uuid' => '',
            'email' => $email,
            'password' => '',
            'name' => $name,
            'role' => $role,
            'status' => 'active',
        ]);
        $hashedPassword = $this->passwordHasher->hashPassword($tempUser, $password);

        $id = $this->userRepository->create([
            'uuid' => Uuid::v4()->toRfc4122(),
            'email' => $email,
            'password' => $hashedPassword,
            'name' => $name,
            'role' => $role,
            'status' => 'active',
            'language' => $this->settingsService->getPrimaryLanguage(),
            'timezone' => 'UTC',
            'user_group_id' => $userGroupId,
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('user.create', 'user', (string) $id, [
            'email' => $email,
            'name' => $name,
            'role' => $role,
        ]);

        return $id;
    }

    /**
     * Update a user's name/email and, when a non-empty password is given, rehash
     * it. A null/empty password leaves the existing one. A missing user returns a
     * `general` error key.
     *
     * @return array<string, string|TranslatableMessage> validation errors keyed by field name (empty on success)
     */
    public function updateUser(int $id, string $name, string $email, ?string $password): array
    {
        $errors = [];
        $user = $this->userRepository->findById($id);

        if ($user === null) {
            return ['general' => 'admin.users.not_found'];
        }

        $name = trim($name);
        $email = trim($email);

        if ($name === '') {
            $errors['name'] = 'auth.name_required';
        } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $errors['name'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_NAME_LENGTH], 'validators');
        } elseif (ValidationHelper::containsHtml($name)) {
            $errors['name'] = new TranslatableMessage('validator.string.contains_html', [], 'validators');
        }

        if ($email === '') {
            $errors['email'] = 'auth.email_required';
        } elseif (mb_strlen($email) > self::MAX_EMAIL_LENGTH) {
            $errors['email'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_EMAIL_LENGTH], 'validators');
        } elseif (!ValidationHelper::isValidEmail($email)) {
            $errors['email'] = 'auth.email_invalid';
        } elseif ($email !== $user['email'] && $this->userRepository->emailExists($email)) {
            $errors['email'] = 'auth.email_already_exists';
        }

        if ($password !== null && $password !== '') {
            $passwordCheck = ValidationHelper::validatePasswordStrength($password);
            if ($passwordCheck !== true) {
                $errors['password'] = new TranslatableMessage($passwordCheck, [], 'validators');
            } elseif ($this->passwordPolicy->isCompromised($password)) {
                $errors['password'] = new TranslatableMessage('validator.password.too_common', [], 'validators');
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        $data = [
            'name' => $name,
            'email' => $email,
            'updated_at' => $this->now(),
        ];

        if ($password !== null && $password !== '') {
            $tempUser = \App\Entity\User::fromArray(array_merge($user, ['password' => '']));
            $data['password'] = $this->passwordHasher->hashPassword($tempUser, $password);
        }

        // A link sent to the old address must not verify the new one.
        if ($email !== $user['email']) {
            $data['email_verification_token'] = null;
        }

        $this->userRepository->update($id, $data);

        $this->auditLogService->logAction('user.update', 'user', (string) $id, [
            'email' => $email,
            'name' => $name,
        ]);

        return [];
    }

    /**
     * Suspend a user: set status `suspended`, suspend their zones, audit-log it,
     * and e-mail the account-suspended notice. Refuses to suspend the last
     * remaining admin or a deleted account.
     *
     * @return true|string true on success, or a translation key on failure
     *                     (`admin.users.not_found`, `admin.users.already_deleted`,
     *                     `admin.users.last_admin`)
     */
    public function suspendUser(int $id, ?string $reason = null): true|string
    {
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return 'admin.users.not_found';
        }

        // Suspended, it could be resumed, and a deleted account must not come back.
        if ($user['status'] === 'deleted') {
            return 'admin.users.already_deleted';
        }

        if ($this->userRepository->isLastActiveAdmin($user)) {
            return 'admin.users.last_admin';
        }

        $this->userRepository->update($id, [
            'status' => 'suspended',
            'suspension_reason' => $reason,
            'suspended_at' => $this->now(),
            'email_verification_token' => null,
            'updated_at' => $this->now(),
        ]);

        $this->zoneService->suspendZonesForUser($id);

        $this->auditLogService->logAction('user.suspend', 'user', (string) $id, [
            'email' => $user['email'],
        ]);

        $this->emailService->sendAccountSuspended(
            $user['email'],
            $user['name'],
            $user['language'] ?? 'en'
        );

        return true;
    }

    /**
     * Reverse a suspension: clear the suspension fields, reactivate the user's
     * zones, notify in-app and by e-mail. Returns false if the user is unknown.
     */
    public function resumeUser(int $id): bool
    {
        $user = $this->userRepository->findById($id);
        // Zones, keys and 2FA of a deleted account are gone; its address may be in use again.
        if ($user === null || $user['status'] === 'deleted') {
            return false;
        }

        $this->userRepository->update($id, [
            'status' => 'active',
            'suspension_reason' => null,
            'suspended_at' => null,
            'updated_at' => $this->now(),
        ]);

        $this->zoneService->reactivateZonesForUser($id);

        $this->auditLogService->logAction('user.resume', 'user', (string) $id, [
            'email' => $user['email'],
        ]);

        $this->notificationService->notify(
            $id,
            'account',
            $this->translator->trans('notification.account.reactivated_title'),
            $this->translator->trans('notification.account.reactivated_message'),
        );

        $this->emailService->sendAccountReactivated(
            $user['email'],
            $user['name'],
            $user['language'] ?? 'en'
        );

        return true;
    }

    /**
     * Soft-delete a user: status `deleted`, e-mail anonymised (and stashed in
     * `original_email`) to free it for reuse, 2FA wiped. Zones are hard-deleted
     * from PowerDNS and the panel DB; API keys, recovery codes and reset tokens
     * are purged. Refuses the last admin and a user already deleted.
     *
     * @return true|string true on success, or a translation key on failure
     *                     (`admin.users.not_found`, `admin.users.last_admin`,
     *                     `admin.users.already_deleted`)
     */
    public function deleteUser(int $id): true|string
    {
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return 'admin.users.not_found';
        }

        if ($this->userRepository->isLastActiveAdmin($user)) {
            return 'admin.users.last_admin';
        }

        if ($user['status'] === 'deleted') {
            return 'admin.users.already_deleted';
        }

        // Delete all zones from PowerDNS and database
        $zonesDeleted = $this->zoneService->deleteAllForUser($id);

        // Clean up API keys
        $this->connection->executeStatement('DELETE FROM api_keys WHERE user_id = :id', ['id' => $id]);

        // Clean up 2FA data
        $this->connection->executeStatement('DELETE FROM two_factor_recovery_codes WHERE user_id = :id', ['id' => $id]);

        // Sessions table uses PdoSessionHandler format (no user_id column) – skip session cleanup
        // Sessions will expire naturally via lifetime-based garbage collection

        // Clean up password reset tokens
        $this->connection->executeStatement('DELETE FROM password_resets WHERE email = :email', ['email' => $user['email']]);

        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $originalEmail = $user['email'];
        $anonymizedEmail = 'deleted_' . $id . '_' . bin2hex(random_bytes(4)) . '@deleted.local';

        $this->userRepository->update($id, [
            'status' => 'deleted',
            'email' => $anonymizedEmail,
            'original_email' => $originalEmail,
            'two_factor_enabled' => 0,
            'two_factor_secret' => null,
            'email_verification_token' => null,
            'deleted_at' => $now,
            'updated_at' => $now,
        ]);

        $this->auditLogService->logAction('user.delete', 'user', (string) $id, [
            'email' => $originalEmail,
            'zones_deleted' => $zonesDeleted,
            'soft_delete' => true,
        ]);

        return true;
    }

    /**
     * Reassign a user to a group (or to none when $userGroupId is null) and
     * audit-log the change. No-op if the user does not exist. $adminId is the acting admin, for the log.
     */
    public function updateUserGroup(int $userId, ?int $userGroupId, int $adminId): void
    {
        $user = $this->userRepository->findById($userId);
        if ($user === null) {
            return;
        }

        $oldGroupId = $user['user_group_id'] ?? null;

        $this->userRepository->update($userId, [
            'user_group_id' => $userGroupId,
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('user.group_changed', 'user', (string) $userId, [
            'old_group_id' => $oldGroupId,
            'new_group_id' => $userGroupId,
            'admin_id' => $adminId,
        ]);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
