<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The status gate shared by all three firewalls (configured as `user_checker` on
 * main/api/compat). Runs after the user is loaded but before the credentials are
 * accepted, and rejects an account whose `users.status` forbids login with a
 * translatable message. {@see User::BLOCKED_AUTH_STATUSES} is the single source of
 * truth; the per-status branches here only map each blocked status to its own
 * message key, with a catch-all safety net for any future blocked status.
 *
 * @see User::canAuthenticate() the status predicate enforced here
 * @see UserProvider loads the user this checker then validates
 */
class UserChecker implements UserCheckerInterface
{
    /**
     * Reject blocked accounts before authentication completes.
     *
     * @throws CustomUserMessageAccountStatusException when the status is deleted,
     *         cancelled, suspended, or otherwise not authenticatable
     */
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        if ($user->getStatus() === 'deleted') {
            throw new CustomUserMessageAccountStatusException('auth.account_deleted');
        }

        if ($user->getStatus() === 'cancelled') {
            throw new CustomUserMessageAccountStatusException('auth.account_cancelled');
        }

        if ($user->getStatus() === 'suspended') {
            throw new CustomUserMessageAccountStatusException('auth.account_suspended');
        }

        // Safety net: any blocked status in User::BLOCKED_AUTH_STATUSES is rejected
        // here too, so the list stays the single source of truth across firewalls.
        if (!$user->canAuthenticate()) {
            throw new CustomUserMessageAccountStatusException('auth.account_suspended');
        }
    }

    /** No post-authentication checks: all status gating happens in {@see self::checkPreAuth()}. */
    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        // No post-auth checks needed
    }
}
