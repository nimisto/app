<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\PasswordResetRepository;
use App\Repository\UserGroupRepository;
use App\Repository\UserRepository;
use App\Service\AuditLogService;
use App\Service\AuthService;
use App\Service\NotificationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class AuthServiceTest extends TestCase
{
    private UserRepository&MockObject $userRepo;
    private PasswordResetRepository&MockObject $passwordResetRepo;
    private UserGroupRepository&MockObject $userGroupRepo;
    private UserPasswordHasherInterface&MockObject $passwordHasher;
    private AuditLogService&MockObject $auditLogService;
    private AuthService $service;

    protected function setUp(): void
    {
        $this->userRepo = $this->createMock(UserRepository::class);
        $this->passwordResetRepo = $this->createMock(PasswordResetRepository::class);
        $this->userGroupRepo = $this->createMock(UserGroupRepository::class);
        $this->passwordHasher = $this->createMock(UserPasswordHasherInterface::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $this->service = new AuthService(
            $this->userRepo,
            $this->passwordResetRepo,
            $this->userGroupRepo,
            $this->passwordHasher,
            $this->auditLogService,
            $this->createMock(NotificationService::class),
            $translator,
        );
    }

    // --- register ---

    public function testRegisterThrowsForDuplicateEmail(): void
    {
        $this->userRepo->expects($this->once())->method('emailExists')->with('test@test.com')->willReturn(true);

        $this->expectException(\InvalidArgumentException::class);

        $this->service->register('test@test.com', 'Pass123!', 'Test');
    }

    public function testRegisterCreatesUserWithDefaultGroup(): void
    {
        $this->userRepo->method('emailExists')->willReturn(false);
        $this->passwordHasher->method('hashPassword')->willReturn('hashed');
        $this->userGroupRepo->method('findDefault')->willReturn(['id' => 1, 'is_active' => true]);

        $this->userRepo->expects($this->once())->method('create')
            ->with($this->callback(fn(array $d) =>
                $d['email'] === 'new@test.com' && $d['status'] === 'pending'
            ))
            ->willReturn(42);

        $id = $this->service->register('new@test.com', 'Pass123!', 'New User');

        $this->assertSame(42, $id);
    }

    public function testRegisterUsesGroupSlugWhenProvided(): void
    {
        $this->userRepo->method('emailExists')->willReturn(false);
        $this->passwordHasher->method('hashPassword')->willReturn('hashed');
        $this->userGroupRepo->expects($this->once())->method('findBySlug')
            ->with('enterprise')
            ->willReturn(['id' => 5, 'is_active' => true, 'allows_registration' => true]);

        $this->userRepo->expects($this->once())->method('create')
            ->with($this->callback(fn(array $d) => $d['user_group_id'] === 5))
            ->willReturn(43);

        $this->service->register('user@test.com', 'Pass123!', 'User', 'enterprise');
    }

    public function testALinkToAGroupThatIsNotOpenLeadsToTheDefaultGroup(): void
    {
        $this->userRepo->method('emailExists')->willReturn(false);
        $this->passwordHasher->method('hashPassword')->willReturn('hashed');
        $this->userGroupRepo->method('findBySlug')->willReturn(['id' => 5, 'is_active' => true, 'allows_registration' => false]);
        $this->userGroupRepo->expects($this->once())->method('findDefault')->willReturn(['id' => 1, 'is_active' => true]);

        $this->userRepo->expects($this->once())->method('create')
            ->with($this->callback(fn(array $d) => $d['user_group_id'] === 1))
            ->willReturn(43);

        $this->service->register('user@test.com', 'Pass123!', 'User', 'enterprise');
    }

    public function testRegisterWithoutVerificationSetsActiveStatus(): void
    {
        $this->userRepo->method('emailExists')->willReturn(false);
        $this->passwordHasher->method('hashPassword')->willReturn('hashed');
        $this->userGroupRepo->method('findDefault')->willReturn(['id' => 1, 'is_active' => true]);

        $this->userRepo->expects($this->once())->method('create')
            ->with($this->callback(fn(array $d) => $d['status'] === 'active'))
            ->willReturn(44);

        $this->service->register('active@test.com', 'Pass123!', 'Active', null, false);
    }

    // --- verifyEmail ---

    public function testVerifyEmailReturnsFalseForInvalidToken(): void
    {
        $this->userRepo->method('findByVerificationToken')->willReturn(null);

        $this->assertFalse($this->service->verifyEmail('invalid_token'));
    }

    public function testVerifyEmailReturnsFalseForExpiredToken(): void
    {
        $this->userRepo->method('findByVerificationToken')->willReturn([
            'id' => 1, 'status' => 'pending', 'email_verification_sent_at' => '2020-01-01 00:00:00',
        ]);

        $this->assertFalse($this->service->verifyEmail('expired_token'));
    }

    // --- createPasswordResetToken ---

    public function testCreatePasswordResetTokenReturnsNullForNonExistentEmail(): void
    {
        $this->userRepo->method('findByEmail')->willReturn(null);

        $this->assertNull($this->service->createPasswordResetToken('no@test.com'));
    }

    public function testCreatePasswordResetTokenReturnsNullForSuspendedUser(): void
    {
        $this->userRepo->method('findByEmail')->willReturn([
            'id' => 1, 'email' => 'test@test.com', 'status' => 'suspended',
        ]);

        $this->assertNull($this->service->createPasswordResetToken('test@test.com'));
    }

    public function testCreatePasswordResetTokenReturnsTokenForActiveUser(): void
    {
        $this->userRepo->method('findByEmail')->willReturn([
            'id' => 1, 'email' => 'test@test.com', 'status' => 'active',
        ]);

        $this->passwordResetRepo->expects($this->once())->method('create');

        $token = $this->service->createPasswordResetToken('test@test.com');

        $this->assertNotNull($token);
        $this->assertNotEmpty($token);
    }

    // --- resetPassword ---

    public function testResetPasswordReturnsFalseForInvalidToken(): void
    {
        $this->passwordResetRepo->method('findByToken')->willReturn(null);

        $this->assertFalse($this->service->resetPassword('bad_token', 'NewPass123!'));
    }

    public function testResetPasswordReturnsFalseForExpiredToken(): void
    {
        $this->passwordResetRepo->method('findByToken')->willReturn([
            'email' => 'test@test.com', 'created_at' => '2020-01-01 00:00:00',
        ]);

        $this->assertFalse($this->service->resetPassword('expired_token', 'NewPass123!'));
    }
}
