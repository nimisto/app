<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * The user provider for all three firewalls (main/api/compat): loads the {@see User}
 * identity from the `users` table by email and re-loads it from the database on each
 * request (`refreshUser`), so a status or password change takes effect immediately.
 * As a {@see PasswordUpgraderInterface} it also persists rehashed passwords when the
 * hasher upgrades the Argon2id parameters.
 *
 * @see UserRepository the `users` table access
 * @see User::fromArray() row → identity hydration
 * @see UserChecker status gate applied after this provider loads the user
 *
 * @implements UserProviderInterface<User>
 */
class UserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(
        private UserRepository $userRepository,
    ) {
    }

    /**
     * Load the identity for a login email.
     *
     * @throws UserNotFoundException when no `users` row matches the email
     */
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $data = $this->userRepository->findByEmail($identifier);

        if ($data === null) {
            $exception = new UserNotFoundException();
            $exception->setUserIdentifier($identifier);
            throw $exception;
        }

        return User::fromArray($data);
    }

    /**
     * Re-load the identity from the database on each request.
     *
     * @throws \InvalidArgumentException if the token holds a non-{@see User} instance
     * @throws UserNotFoundException     if the account no longer exists (logs the session out)
     */
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof User) {
            throw new \InvalidArgumentException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    /** Whether this provider can load and refresh identities of the given class. */
    public function supportsClass(string $class): bool
    {
        return $class === User::class || is_subclass_of($class, User::class);
    }

    /** Persist a rehashed password when the hasher upgrades it; ignores non-{@see User} instances. */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            return;
        }

        $this->userRepository->update($user->getId(), [
            'password' => $newHashedPassword,
        ]);
    }
}
