<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\PasswordResetRepository;
use App\Repository\UserGroupRepository;
use App\Repository\UserRepository;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Account lifecycle service for the auth controllers: registration, email
 * verification, and password reset. It owns password hashing (Argon2id via the
 * Symfony hasher), single-use token issuance (a random token returned to the caller,
 * only its SHA-256 hash stored), token expiry, user-group resolution at signup, and
 * the audit-log / admin-notification side effects. It is the service layer behind
 * {@see \App\Controller\Auth\RegisterController},
 * {@see \App\Controller\Auth\EmailVerificationController}, and
 * {@see \App\Controller\Auth\PasswordResetController}; the login/2FA steps are handled
 * by the firewall and {@see TwoFactorService}, not here.
 *
 * @see UserRepository the `users` table
 * @see PasswordResetRepository the `password_resets` token table
 * @see docs/features/01-user-management.md registration / verification flows
 */
class AuthService
{
    public function __construct(
        private UserRepository $userRepository,
        private PasswordResetRepository $passwordResetRepository,
        private UserGroupRepository $userGroupRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private AuditLogService $auditLogService,
        private NotificationService $notificationService,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Create a user account (status `pending` when verification is required, else
     * `active`), assigning the resolved or default user group, and emit the
     * registration audit-log entry and admin notification.
     *
     * @param string      $groupSlug          slug of the user group to join; a slug that is unknown, inactive or not open for registration leads to the default group
     * @param bool        $requireVerification when true the account starts `pending` until the email is verified
     * @return int the new user id
     * @throws \InvalidArgumentException if the email is already registered (message key `auth.email_already_exists`)
     */
    public function register(string $email, string $password, string $name, ?string $groupSlug = null, bool $requireVerification = true, string $locale = 'en'): int
    {
        if ($this->userRepository->emailExists($email)) {
            throw new \InvalidArgumentException('auth.email_already_exists');
        }

        // Hash password using a temporary object that implements the interface
        $hashedPassword = $this->passwordHasher->hashPassword(
            new class implements PasswordAuthenticatedUserInterface {
                public function getPassword(): ?string
                {
                    return null;
                }
            },
            $password,
        );

        // Resolve user group
        $userGroupId = null;
        $resolvedGroup = null;
        if ($groupSlug !== null && $groupSlug !== '') {
            $resolvedGroup = $this->userGroupRepository->findBySlug($groupSlug);
            if ($resolvedGroup !== null && $resolvedGroup['is_active'] && $resolvedGroup['allows_registration']) {
                $userGroupId = (int) $resolvedGroup['id'];
            } else {
                $resolvedGroup = null;
            }
        }

        // Fallback to default group if no valid group found
        if ($userGroupId === null) {
            $resolvedGroup = $this->userGroupRepository->findDefault();
            if ($resolvedGroup !== null) {
                $userGroupId = (int) $resolvedGroup['id'];
            }
        }

        // Use the locale from the registration request (determined by site language)
        $language = $locale;

        // Set status based on email verification requirement
        $status = $requireVerification ? 'pending' : 'active';

        $id = $this->userRepository->create([
            'uuid' => $this->generateUuid(),
            'email' => $email,
            'password' => $hashedPassword,
            'name' => $name,
            'role' => 'user',
            'status' => $status,
            'language' => $language,
            'timezone' => 'UTC',
            'user_group_id' => $userGroupId,
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('user.register', 'user', (string) $id, [
            'email' => $email,
            'name' => $name,
            'user_group_slug' => $groupSlug,
            'user_group_id' => $userGroupId,
        ]);

        $this->notificationService->notifyAdmins(
            'system',
            $this->translator->trans('notification.admin.new_registration_title'),
            $this->translator->trans('notification.admin.new_registration_message', [
                '%user%' => $name,
                '%email%' => $email,
            ]),
        );

        return $id;
    }

    /**
     * Issue an email-verification token for the account: stores its SHA-256 hash and
     * the send timestamp on the user.
     *
     * @return string|null the raw token to embed in the verification link, or null if no account has this email
     */
    public function createEmailVerificationToken(string $email): ?string
    {
        $user = $this->userRepository->findByEmail($email);

        if ($user === null) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        $this->userRepository->update((int) $user['id'], [
            'email_verification_token' => $tokenHash,
            'email_verification_sent_at' => $this->now(),
            'updated_at' => $this->now(),
        ]);

        return $token;
    }

    /**
     * Verify an email-verification token: on a valid, unexpired token (24-hour
     * lifetime) flip the account to `active`, clear the token, and emit audit-log +
     * admin notification.
     *
     * @return bool true if verified; false if the token is unknown or expired, or the account is not `pending`
     */
    public function verifyEmail(string $token): bool
    {
        $tokenHash = hash('sha256', $token);

        $user = $this->userRepository->findByVerificationToken($tokenHash);

        // A link left unused must not bring back an account that was suspended or deleted.
        if ($user === null || $user['status'] !== 'pending') {
            return false;
        }

        $sentAt = new \DateTimeImmutable($user['email_verification_sent_at'], new \DateTimeZone('UTC'));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        // Token expires after 24 hours
        if ($now->getTimestamp() - $sentAt->getTimestamp() > 86400) {
            return false;
        }

        $this->userRepository->update((int) $user['id'], [
            'status' => 'active',
            'email_verified_at' => $this->now(),
            'email_verification_token' => null,
            'email_verification_sent_at' => null,
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('user.email_verified', 'user', (string) $user['id'], [
            'email' => $user['email'],
        ], (int) $user['id']);

        $this->notificationService->notifyAdmins(
            'system',
            $this->translator->trans('notification.admin.email_verified_title'),
            $this->translator->trans('notification.admin.email_verified_message', [
                '%user%' => $user['name'],
                '%email%' => $user['email'],
            ]),
        );

        return true;
    }

    /**
     * Issue a password-reset token: replaces any existing tokens for the email and
     * stores only the SHA-256 hash in `password_resets`.
     *
     * @return string|null the raw token to embed in the reset link, or null if no account
     *         has this email or its status forbids login (suspended/deleted/cancelled)
     */
    public function createPasswordResetToken(string $email): ?string
    {
        $user = $this->userRepository->findByEmail($email);

        if ($user === null) {
            return null;
        }

        // Skip password reset for accounts that cannot log in
        if (in_array($user['status'], ['suspended', 'deleted', 'cancelled'], true)) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);

        // The stored address, never the typed one: the two may differ and still match in SQL.
        $this->passwordResetRepository->deleteByEmail($user['email']);
        $this->passwordResetRepository->create($user['email'], $tokenHash);

        return $token;
    }

    /**
     * Consume a password-reset token: on a valid, unexpired token (1-hour lifetime)
     * hash and store the new password, delete the token, and emit an audit-log entry.
     *
     * @return bool true if the password was reset; false if the token is unknown,
     *         expired, or its account no longer exists
     */
    public function resetPassword(string $token, string $newPassword): bool
    {
        $tokenHash = hash('sha256', $token);
        $reset = $this->passwordResetRepository->findByToken($tokenHash);

        if ($reset === null) {
            return false;
        }

        $createdAt = new \DateTimeImmutable($reset['created_at'], new \DateTimeZone('UTC'));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        if ($now->getTimestamp() - $createdAt->getTimestamp() > 3600) {
            return false;
        }

        $user = $this->userRepository->findByEmail($reset['email']);

        if ($user === null) {
            return false;
        }

        $hashedPassword = $this->passwordHasher->hashPassword(
            new class implements PasswordAuthenticatedUserInterface {
                public function getPassword(): ?string
                {
                    return null;
                }
            },
            $newPassword,
        );

        $this->userRepository->update((int) $user['id'], [
            'password' => $hashedPassword,
            'updated_at' => $this->now(),
        ]);

        $this->passwordResetRepository->deleteByEmail($reset['email']);

        $this->auditLogService->logAction('user.password_reset', 'user', (string) $user['id'], [
            'email' => $user['email'],
        ], (int) $user['id']);

        return true;
    }

    /** Generate a random RFC 4122 version-4 UUID for the new account. */
    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
