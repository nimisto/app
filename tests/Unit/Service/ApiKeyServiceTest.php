<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\ApiKeyRepository;
use App\Service\ApiKeyService;
use App\Service\AuditLogService;
use App\Service\NotificationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

class ApiKeyServiceTest extends TestCase
{
    private ApiKeyRepository&MockObject $apiKeyRepo;
    private AuditLogService&MockObject $auditLogService;
    private NotificationService&MockObject $notificationService;
    private ApiKeyService $service;

    protected function setUp(): void
    {
        $this->apiKeyRepo = $this->createMock(ApiKeyRepository::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);
        $this->notificationService = $this->createMock(NotificationService::class);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $this->service = new ApiKeyService(
            $this->apiKeyRepo,
            $this->auditLogService,
            $this->notificationService,
            $translator,
            'test_app_secret',
        );
    }

    // --- getKeysForUser ---

    public function testGetKeysForUserDecodesPermissions(): void
    {
        $this->apiKeyRepo->method('findByUserId')->willReturn([
            ['id' => 1, 'name' => 'Key 1', 'permissions' => '["zones.read","zones.write"]'],
        ]);

        $keys = $this->service->getKeysForUser(1);

        $this->assertCount(1, $keys);
        $this->assertSame(['zones.read', 'zones.write'], $keys[0]['permissions']);
    }

    // --- createKey ---

    public function testCreateKeyReturnsIdAndKey(): void
    {
        $this->apiKeyRepo->expects($this->once())->method('create')->willReturn(10);

        $result = $this->service->createKey(1, 'My Key', ['zones.read'], null);

        $this->assertSame(10, $result['id']);
        $this->assertStringStartsWith('nim_', $result['key']);
        $this->assertSame(44, strlen($result['key'])); // nim_ + 40 chars
        $this->assertSame(8, strlen($result['key_prefix']));
    }

    public function testAKeyWorksThroughItsLastDay(): void
    {
        $this->apiKeyRepo->expects($this->once())->method('create')
            ->with($this->callback(static fn (array $row): bool => $row['expires_at'] === '2027-12-31 23:59:59'))
            ->willReturn(10);

        $this->service->createKey(1, 'My Key', ['zones.read'], '2027-12-31');
    }

    public function testCreateKeyLogsAudit(): void
    {
        $this->apiKeyRepo->method('create')->willReturn(10);

        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('api_key.create', 'api_key', '10', $this->anything());

        $this->service->createKey(1, 'My Key', ['zones.read'], null);
    }

    public function testCreateKeyNotifiesUser(): void
    {
        $this->apiKeyRepo->method('create')->willReturn(10);

        $this->notificationService->expects($this->once())->method('notify')
            ->with(1, 'security', $this->anything(), $this->anything());

        $this->service->createKey(1, 'My Key', ['zones.read'], null);
    }

    // --- revokeKey ---

    public function testRevokeKeyReturnsFalseWhenNotFound(): void
    {
        $this->apiKeyRepo->method('findByIdAndUserId')->willReturn(null);

        $this->assertFalse($this->service->revokeKey(999, 1));
    }

    public function testRevokeKeyDeletesAndLogsAction(): void
    {
        $this->apiKeyRepo->method('findByIdAndUserId')->willReturn([
            'id' => 5, 'name' => 'Old Key',
        ]);

        $this->apiKeyRepo->expects($this->once())->method('delete')->with(5);
        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('api_key.revoke', 'api_key', '5', $this->anything());

        $this->assertTrue($this->service->revokeKey(5, 1));
    }

    // --- validateCreate ---

    public function testValidateCreateReturnsErrorForEmptyName(): void
    {
        $errors = $this->service->validateCreate('', ['zones.read'], null);

        $this->assertArrayHasKey('name', $errors);
    }

    public function testValidateCreateReturnsErrorForLongName(): void
    {
        $errors = $this->service->validateCreate(str_repeat('x', 256), ['zones.read'], null);

        $this->assertArrayHasKey('name', $errors);
    }

    public function testValidateCreateReturnsErrorForHtmlInName(): void
    {
        $errors = $this->service->validateCreate('<script>alert(1)</script>', ['zones.read'], null);

        $this->assertArrayHasKey('name', $errors);
    }

    public function testValidateCreateReturnsErrorForEmptyPermissions(): void
    {
        $errors = $this->service->validateCreate('Key', [], null);

        $this->assertArrayHasKey('permissions', $errors);
    }

    public function testValidateCreateReturnsErrorForInvalidPermissions(): void
    {
        $errors = $this->service->validateCreate('Key', ['invalid.permission'], null);

        $this->assertArrayHasKey('permissions', $errors);
    }

    public function testValidateCreateReturnsErrorForPastExpiration(): void
    {
        $errors = $this->service->validateCreate('Key', ['zones.read'], '2020-01-01');

        $this->assertArrayHasKey('expires_at', $errors);
    }

    public function testValidateCreateReturnsErrorForInvalidDateFormat(): void
    {
        $errors = $this->service->validateCreate('Key', ['zones.read'], 'not-a-date');

        $this->assertArrayHasKey('expires_at', $errors);
    }

    public function testValidateCreateReturnsEmptyForValidData(): void
    {
        $errors = $this->service->validateCreate('My API Key', ['zones.read', 'records.write'], '2099-12-31');

        $this->assertSame([], $errors);
    }

    public function testValidateCreateAllowsNullExpiration(): void
    {
        $errors = $this->service->validateCreate('Key', ['zones.read'], null);

        $this->assertSame([], $errors);
    }

    // --- hashKey ---

    public function testHashKeyProducesConsistentResult(): void
    {
        $hash1 = $this->service->hashKey('nim_test_key_123');
        $hash2 = $this->service->hashKey('nim_test_key_123');

        $this->assertSame($hash1, $hash2);
    }

    // --- getAvailablePermissions ---

    public function testGetAvailablePermissionsReturnsExpected(): void
    {
        $permissions = ApiKeyService::getAvailablePermissions();

        $this->assertContains('zones.read', $permissions);
        $this->assertContains('zones.write', $permissions);
        $this->assertContains('records.read', $permissions);
        $this->assertContains('records.write', $permissions);
        $this->assertContains('webhooks.read', $permissions);
        $this->assertContains('webhooks.write', $permissions);
    }

    // --- getSelectablePermissions ---

    public function testGetSelectablePermissionsForAdminIncludesOperatorScopes(): void
    {
        $permissions = ApiKeyService::getSelectablePermissions(true);

        $this->assertContains('zones.read', $permissions);
        $this->assertContains('admin', $permissions);
    }

    public function testGetSelectablePermissionsForNonAdminHidesOperatorScopes(): void
    {
        $permissions = ApiKeyService::getSelectablePermissions(false);

        // Client scopes remain offered...
        $this->assertContains('zones.read', $permissions);
        $this->assertContains('webhooks.write', $permissions);
        // ...but operator-only scopes are hidden.
        $this->assertNotContains('admin', $permissions);
    }
}
