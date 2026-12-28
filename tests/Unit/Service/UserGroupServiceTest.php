<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\UserGroupRepository;
use App\Service\AuditLogService;
use App\Service\UserGroupService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class UserGroupServiceTest extends TestCase
{
    private UserGroupRepository&MockObject $groupRepo;
    private AuditLogService&MockObject $auditLogService;
    private UserGroupService $service;

    protected function setUp(): void
    {
        $this->groupRepo = $this->createMock(UserGroupRepository::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);

        $this->service = new UserGroupService(
            $this->groupRepo,
            $this->auditLogService,
        );
    }

    // --- CRUD delegation ---

    public function testGetByIdDelegates(): void
    {
        $group = ['id' => 1, 'name' => 'Default'];
        $this->groupRepo->expects($this->once())->method('findById')->with(1)->willReturn($group);

        $this->assertSame($group, $this->service->getById(1));
    }

    public function testGetBySlugDelegates(): void
    {
        $this->groupRepo->expects($this->once())->method('findBySlug')->with('default')->willReturn(['id' => 1]);

        $this->assertNotNull($this->service->getBySlug('default'));
    }

    public function testGetDefaultDelegates(): void
    {
        $this->groupRepo->method('findDefault')->willReturn(['id' => 1, 'is_default' => true]);

        $this->assertNotNull($this->service->getDefault());
    }

    public function testGetAllDelegates(): void
    {
        $this->groupRepo->method('findAll')->willReturn([['id' => 1], ['id' => 2]]);

        $this->assertCount(2, $this->service->getAll());
    }

    public function testGetActiveDelegates(): void
    {
        $this->groupRepo->method('findActive')->willReturn([['id' => 1]]);

        $this->assertCount(1, $this->service->getActive());
    }

    // --- delete ---

    public function testDeleteReturnsErrorWhenGroupNotFound(): void
    {
        $this->groupRepo->method('findById')->willReturn(null);

        $result = $this->service->delete(999);

        $this->assertArrayHasKey('id', $result);
    }

    public function testDeleteReturnsErrorWhenGroupHasUsers(): void
    {
        $this->groupRepo->method('findById')->willReturn(['id' => 1, 'is_default' => false]);
        $this->groupRepo->expects($this->once())->method('countUsers')->with(1)->willReturn(5);

        $result = $this->service->delete(1);

        $this->assertArrayHasKey('id', $result);
    }

    public function testDeleteReturnsErrorWhenGroupIsDefault(): void
    {
        $this->groupRepo->method('findById')->willReturn(['id' => 1, 'is_default' => true]);
        $this->groupRepo->method('countUsers')->willReturn(0);

        $result = $this->service->delete(1);

        $this->assertArrayHasKey('id', $result);
    }

    public function testDeleteSucceeds(): void
    {
        $this->groupRepo->method('findById')->willReturn(['id' => 2, 'is_default' => false, 'name' => 'Test']);
        $this->groupRepo->method('countUsers')->willReturn(0);
        $this->groupRepo->expects($this->once())->method('delete')->with(2);

        $result = $this->service->delete(2);

        $this->assertSame([], $result);
    }

    // --- countUsers ---

    public function testCountUsers(): void
    {
        $this->groupRepo->expects($this->once())->method('countUsers')->with(1)->willReturn(42);

        $this->assertSame(42, $this->service->countUsers(1));
    }

    // --- limits and features ---

    public function testAUserWithoutAGroupIsNotRestricted(): void
    {
        $this->groupRepo->method('findLimitsByUserId')->willReturn(null);

        $this->assertTrue($this->service->hasFeature(1, 'dnssec'));
        $this->assertNull($this->service->getMaxDomains(1));
        $this->assertNull($this->service->getMaxRecords(1));
        $this->assertNull($this->service->getApiRateLimit(1));
    }

    public function testNullColumnsMeanUnlimitedAndEveryFeature(): void
    {
        $this->groupRepo->method('findLimitsByUserId')->willReturn(self::limits());

        $this->assertTrue($this->service->hasFeature(1, 'slave_zones'));
        $this->assertNull($this->service->getMaxDomains(1));
    }

    public function testSetLimitsAndFeaturesAreReturned(): void
    {
        $this->groupRepo->expects($this->atLeastOnce())->method('findLimitsByUserId')->with(7)->willReturn(self::limits(5, 100, 60, ['dnssec']));

        $this->assertSame(5, $this->service->getMaxDomains(7));
        $this->assertSame(100, $this->service->getMaxRecords(7));
        $this->assertSame(60, $this->service->getApiRateLimit(7));
        $this->assertTrue($this->service->hasFeature(7, 'dnssec'));
        $this->assertFalse($this->service->hasFeature(7, 'api_access'));
    }

    public function testAnEmptyFeatureListGrantsNothing(): void
    {
        $this->groupRepo->method('findLimitsByUserId')->willReturn(self::limits(features: []));

        $this->assertFalse($this->service->hasFeature(1, 'dnssec'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidLimits(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'fraction' => ['1.5'];
        yield 'text' => ['ten'];
        yield 'beyond the column' => ['99999999999'];
    }

    #[DataProvider('invalidLimits')]
    public function testCreateRefusesAnInvalidLimit(string $value): void
    {
        $this->groupRepo->expects($this->never())->method('create');

        $result = $this->service->create(['name' => 'Group', 'slug' => 'group', 'max_domains' => $value]);

        $this->assertArrayHasKey('max_domains', $result['errors']);
    }

    public function testCreateRefusesAnUnknownFeature(): void
    {
        $this->groupRepo->expects($this->never())->method('create');

        $result = $this->service->create(['name' => 'Group', 'slug' => 'group', 'features' => ['dnssec', 'teleport']]);

        $this->assertArrayHasKey('features', $result['errors']);
    }

    public function testEmptyLimitsAndTheCompleteFeatureSetAreStoredAsNull(): void
    {
        $this->groupRepo->expects($this->once())->method('create')
            ->with($this->callback(static fn(array $data): bool => $data['max_domains'] === null
                && $data['max_records'] === 50
                && $data['features'] === null))
            ->willReturn(3);

        $result = $this->service->create([
            'name' => 'Group', 'slug' => 'group',
            'max_domains' => '', 'max_records' => '50',
            'features' => array_reverse(UserGroupService::FEATURES),
        ]);

        $this->assertSame(['id' => 3], $result);
    }

    public function testUpdateKeepsLimitsThatAreNotSubmitted(): void
    {
        $this->groupRepo->method('findById')->willReturn(['id' => 1, 'is_active' => true]);
        $this->groupRepo->expects($this->once())->method('update')
            ->with(1, $this->callback(static fn(array $data): bool => !\array_key_exists('max_domains', $data)
                && !\array_key_exists('features', $data)));

        $this->assertSame([], $this->service->update(1, ['name' => 'Group', 'slug' => 'group']));
    }

    /**
     * @param list<string>|null $features
     *
     * @return array{max_domains: int|null, max_records: int|null, api_rate_limit: int|null, features: list<string>|null}
     */
    private static function limits(?int $domains = null, ?int $records = null, ?int $rate = null, ?array $features = null): array
    {
        return ['max_domains' => $domains, 'max_records' => $records, 'api_rate_limit' => $rate, 'features' => $features];
    }
}
