<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AuditLogService;
use App\Service\NotificationService;
use App\Service\ProfileService;
use App\Service\SettingsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class ProfileServiceTest extends TestCase
{
    private UserRepository&MockObject $userRepo;
    private UserPasswordHasherInterface&MockObject $passwordHasher;
    private AuditLogService&MockObject $auditLogService;
    private SettingsService&MockObject $settingsService;
    private ProfileService $service;

    protected function setUp(): void
    {
        $this->userRepo = $this->createMock(UserRepository::class);
        $this->passwordHasher = $this->createMock(UserPasswordHasherInterface::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);
        $this->settingsService = $this->createMock(SettingsService::class);
        $this->settingsService->method('getEnabledLanguages')->willReturn(['en', 'ru', 'de', 'es', 'tr', 'cs']);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $this->service = new ProfileService(
            $this->userRepo,
            $this->passwordHasher,
            $this->auditLogService,
            $this->createMock(NotificationService::class),
            $this->settingsService,
            $translator,
            $this->createMock(\App\Service\PasswordPolicyService::class),
        );
    }

    private function createUser(): User
    {
        return User::fromArray([
            'id' => 1, 'uuid' => 'uuid', 'email' => 'test@test.com',
            'password' => 'hashed', 'name' => 'Test User', 'role' => 'user',
            'status' => 'active', 'language' => 'en', 'timezone' => 'UTC',
        ]);
    }

    // --- updateProfile ---

    public function testUpdateProfileReturnsEmptyOnSuccess(): void
    {
        $user = $this->createUser();

        $this->userRepo->expects($this->once())->method('update');

        $errors = $this->service->updateProfile($user, 'New Name', 'ru', 'Europe/Prague');

        $this->assertSame([], $errors);
    }

    public function testUpdateProfileReturnsErrorForEmptyName(): void
    {
        $user = $this->createUser();

        $errors = $this->service->updateProfile($user, '', 'en', 'UTC');

        $this->assertArrayHasKey('name', $errors);
    }

    public function testUpdateProfileReturnsErrorForInvalidLanguage(): void
    {
        $user = $this->createUser();

        $errors = $this->service->updateProfile($user, 'Name', 'xx', 'UTC');

        $this->assertArrayHasKey('language', $errors);
    }

    // --- changePassword ---

    public function testChangePasswordReturnsErrorForWrongCurrentPassword(): void
    {
        $user = $this->createUser();
        $this->passwordHasher->method('isPasswordValid')->willReturn(false);

        $errors = $this->service->changePassword($user, 'wrong', 'NewPass123!', 'NewPass123!');

        $this->assertArrayHasKey('current_password', $errors);
    }

    public function testChangePasswordReturnsErrorForMismatchedPasswords(): void
    {
        $user = $this->createUser();
        $this->passwordHasher->method('isPasswordValid')->willReturn(true);

        $errors = $this->service->changePassword($user, 'current', 'NewPass123!', 'Different123!');

        $this->assertArrayHasKey('confirm_password', $errors);
    }

    public function testChangePasswordSucceeds(): void
    {
        $user = $this->createUser();
        $this->passwordHasher->method('isPasswordValid')->willReturn(true);
        $this->passwordHasher->method('hashPassword')->willReturn('new_hash');

        $this->userRepo->expects($this->once())->method('update')
            ->with(1, $this->callback(fn(array $d) => $d['password'] === 'new_hash'));

        $errors = $this->service->changePassword($user, 'current', 'NewPass123!', 'NewPass123!');

        $this->assertSame([], $errors);
    }

    // --- getSupportedLanguages ---

    public function testGetSupportedLanguages(): void
    {
        $languages = $this->service->getSupportedLanguages();

        $this->assertContains('en', $languages);
        $this->assertContains('ru', $languages);
    }

    // --- getSupportedTimezones ---

    public function testGetSupportedTimezonesContainsUtc(): void
    {
        $timezones = ProfileService::getSupportedTimezones();

        $this->assertContains('UTC', $timezones);
        $this->assertNotEmpty($timezones);
    }

    // --- getTimezoneChoices ---

    public function testGetTimezoneChoicesReturnsNonEmptyArray(): void
    {
        $choices = ProfileService::getTimezoneChoices();

        $this->assertNotEmpty($choices);
        $this->assertIsArray($choices);
    }
}
