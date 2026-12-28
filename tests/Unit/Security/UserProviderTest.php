<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\UserProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

class UserProviderTest extends TestCase
{
    private UserRepository&MockObject $userRepository;
    private UserProvider $provider;

    protected function setUp(): void
    {
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->provider = new UserProvider($this->userRepository);
    }

    public function testLoadUserByIdentifierReturnsUser(): void
    {
        $this->userRepository->expects($this->once())->method('findByEmail')
            ->with('test@example.com')
            ->willReturn([
                'id' => 1, 'uuid' => 'uuid', 'email' => 'test@example.com',
                'password' => 'hashed', 'name' => 'Test', 'role' => 'user', 'status' => 'active',
            ]);

        $user = $this->provider->loadUserByIdentifier('test@example.com');

        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('test@example.com', $user->getUserIdentifier());
    }

    public function testLoadUserByIdentifierThrowsWhenNotFound(): void
    {
        $this->userRepository->method('findByEmail')->willReturn(null);

        $this->expectException(UserNotFoundException::class);

        $this->provider->loadUserByIdentifier('nonexistent@example.com');
    }

    public function testRefreshUserReloadsFromDatabase(): void
    {
        $user = User::fromArray([
            'id' => 1, 'uuid' => 'uuid', 'email' => 'test@example.com',
            'password' => 'hashed', 'name' => 'Test', 'role' => 'user', 'status' => 'active',
        ]);

        $this->userRepository->expects($this->once())->method('findByEmail')
            ->with('test@example.com')
            ->willReturn([
                'id' => 1, 'uuid' => 'uuid', 'email' => 'test@example.com',
                'password' => 'new_hash', 'name' => 'Updated', 'role' => 'user', 'status' => 'active',
            ]);

        $refreshed = $this->provider->refreshUser($user);

        $this->assertInstanceOf(User::class, $refreshed);
    }

    public function testRefreshUserThrowsForNonUserInstance(): void
    {
        $user = $this->createMock(\Symfony\Component\Security\Core\User\UserInterface::class);

        $this->expectException(\InvalidArgumentException::class);

        $this->provider->refreshUser($user);
    }

    public function testSupportsClassReturnsTrueForUserClass(): void
    {
        $this->assertTrue($this->provider->supportsClass(User::class));
    }

    public function testSupportsClassReturnsFalseForOtherClass(): void
    {
        $this->assertFalse($this->provider->supportsClass(\stdClass::class));
    }

    public function testUpgradePasswordUpdatesHash(): void
    {
        $user = User::fromArray([
            'id' => 5, 'uuid' => 'uuid', 'email' => 'test@example.com',
            'password' => 'old_hash', 'name' => 'Test', 'role' => 'user', 'status' => 'active',
        ]);

        $this->userRepository->expects($this->once())->method('update')
            ->with(5, ['password' => 'new_hash']);

        $this->provider->upgradePassword($user, 'new_hash');
    }
}
