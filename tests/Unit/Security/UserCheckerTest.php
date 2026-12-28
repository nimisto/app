<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\User;
use App\Security\UserChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserInterface;

class UserCheckerTest extends TestCase
{
    private UserChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new UserChecker();
    }

    public function testCheckPreAuthAllowsActiveUser(): void
    {
        $user = $this->createUser('active');

        $this->checker->checkPreAuth($user);

        $this->addToAssertionCount(1);
    }

    public function testCheckPreAuthAllowsPendingUser(): void
    {
        $user = $this->createUser('pending');

        $this->checker->checkPreAuth($user);

        $this->addToAssertionCount(1);
    }

    public function testCheckPreAuthBlocksDeletedUser(): void
    {
        $user = $this->createUser('deleted');

        $this->expectException(CustomUserMessageAccountStatusException::class);
        $this->expectExceptionMessage('auth.account_deleted');

        $this->checker->checkPreAuth($user);
    }

    public function testCheckPreAuthBlocksCancelledUser(): void
    {
        $user = $this->createUser('cancelled');

        $this->expectException(CustomUserMessageAccountStatusException::class);
        $this->expectExceptionMessage('auth.account_cancelled');

        $this->checker->checkPreAuth($user);
    }

    public function testCheckPreAuthBlocksSuspendedUser(): void
    {
        $user = $this->createUser('suspended');

        $this->expectException(CustomUserMessageAccountStatusException::class);
        $this->expectExceptionMessage('auth.account_suspended');

        $this->checker->checkPreAuth($user);
    }

    public function testCheckPreAuthIgnoresNonUserInterface(): void
    {
        $user = $this->createMock(UserInterface::class);

        $this->checker->checkPreAuth($user);

        $this->addToAssertionCount(1);
    }

    public function testCheckPostAuthDoesNothing(): void
    {
        $user = $this->createUser('active');

        $this->checker->checkPostAuth($user);

        $this->addToAssertionCount(1);
    }

    private function createUser(string $status): User
    {
        return User::fromArray([
            'id' => 1,
            'uuid' => 'test-uuid',
            'email' => 'test@example.com',
            'password' => 'hashed',
            'name' => 'Test User',
            'role' => 'user',
            'status' => $status,
        ]);
    }
}
