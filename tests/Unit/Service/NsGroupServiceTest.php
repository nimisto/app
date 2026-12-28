<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Repository\NsGroupRepository;
use App\Repository\NsGroupServerRepository;
use App\Repository\NsGroupUserGroupRepository;
use App\Repository\UserDomainRepository;
use App\Service\AuditLogService;
use App\Service\NsGroupService;
use App\Service\NsServerService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class NsGroupServiceTest extends TestCase
{
    private NsGroupRepository&MockObject $groupRepo;
    private NsGroupServerRepository&MockObject $serverRepo;
    private NsGroupUserGroupRepository&MockObject $userGroupRepo;
    private UserDomainRepository&MockObject $userDomainRepo;
    private NsServerService&MockObject $nsServerService;
    private AuditLogService&MockObject $auditLogService;
    private NsGroupService $service;

    protected function setUp(): void
    {
        $this->groupRepo = $this->createMock(NsGroupRepository::class);
        $this->serverRepo = $this->createMock(NsGroupServerRepository::class);
        $this->userGroupRepo = $this->createMock(NsGroupUserGroupRepository::class);
        $this->userDomainRepo = $this->createMock(UserDomainRepository::class);
        $this->nsServerService = $this->createMock(NsServerService::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);

        $this->service = new NsGroupService(
            $this->groupRepo,
            $this->serverRepo,
            $this->userGroupRepo,
            $this->userDomainRepo,
            $this->nsServerService,
            $this->auditLogService,
            $this->createMock(\App\Repository\ZoneNsGroupMigrationRepository::class),
        );
    }

    // --- CRUD delegation ---

    public function testGetAllGroupsDelegates(): void
    {
        $groups = [['id' => 1, 'name' => 'EU']];
        $this->groupRepo->method('findAll')->willReturn($groups);

        $this->assertSame($groups, $this->service->getAllGroups());
    }

    public function testGetGroupByIdReturnsGroup(): void
    {
        $group = ['id' => 1, 'name' => 'EU'];
        $this->groupRepo->expects($this->once())->method('findById')->with(1)->willReturn($group);

        $this->assertSame($group, $this->service->getGroupById(1));
    }

    public function testGetGroupByIdReturnsNull(): void
    {
        $this->groupRepo->method('findById')->willReturn(null);

        $this->assertNull($this->service->getGroupById(999));
    }

    public function testGetGroupBySlugReturnsGroup(): void
    {
        $group = ['id' => 1, 'slug' => 'eu'];
        $this->groupRepo->expects($this->once())->method('findBySlug')->with('eu')->willReturn($group);

        $this->assertSame($group, $this->service->getGroupBySlug('eu'));
    }

    public function testGetGroupServers(): void
    {
        $servers = [['id' => 1, 'hostname' => 'ns1.example.com']];
        $this->serverRepo->expects($this->once())->method('findServersByGroupId')->with(1)->willReturn($servers);

        $this->assertSame($servers, $this->service->getGroupServers(1));
    }

    // --- deleteGroup ---

    public function testDeleteGroupReturnsErrorWhenZonesExist(): void
    {
        $this->groupRepo->expects($this->once())->method('countZonesInGroup')->with(1)->willReturn(5);

        $result = $this->service->deleteGroup(1);

        $this->assertNotNull($result);
        $this->assertStringContainsString('delete', $result);
    }

    public function testDeleteGroupSucceedsWhenNoZones(): void
    {
        $this->groupRepo->expects($this->once())->method('countZonesInGroup')->with(1)->willReturn(0);
        $this->groupRepo->expects($this->once())->method('delete')->with(1);
        $this->auditLogService->expects($this->once())->method('logAction');

        $this->assertNull($this->service->deleteGroup(1));
    }

    // --- createGroup validation ---

    public function testCreateGroupReturnsErrorsForEmptyName(): void
    {
        $result = $this->service->createGroup('', 'eu', null, null, null, null, 3600, true, 0, []);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('name', $result);
    }

    public function testCreateGroupReturnsErrorsForEmptySlug(): void
    {
        $result = $this->service->createGroup('EU', '', null, null, null, null, 3600, true, 0, []);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('slug', $result);
    }

    public function testCreateGroupSucceeds(): void
    {
        $this->groupRepo->method('findBySlug')->willReturn(null);
        $this->groupRepo->method('create')->willReturn(10);

        $result = $this->service->createGroup('EU Group', 'eu', 'EU servers', null, null, null, 3600, true, 0, [1, 2]);

        $this->assertSame(10, $result);
    }

    // --- updateGroup re-sync triggers ---

    public function testUpdateGroupMarksZonesPendingWhenServerSetChanges(): void
    {
        $this->groupRepo->expects($this->once())->method('findById')->with(7)->willReturn(['id' => 7, 'master_server_ip' => '10.0.0.1']);
        $this->serverRepo->expects($this->once())->method('findServerIdsByGroupId')->with(7)->willReturn([1, 2]);

        $this->userDomainRepo->expects($this->once())->method('markGroupPending')->with(7);

        $result = $this->service->updateGroup(7, 'EU', 'eu', null, null, '10.0.0.1', null, 3600, true, 0, [1, 2, 3]);

        $this->assertSame([], $result);
    }

    public function testUpdateGroupMarksZonesPendingWhenMasterIpChanges(): void
    {
        $this->groupRepo->expects($this->once())->method('findById')->with(7)->willReturn(['id' => 7, 'master_server_ip' => '10.0.0.1']);
        $this->serverRepo->expects($this->once())->method('findServerIdsByGroupId')->with(7)->willReturn([1, 2]);

        $this->userDomainRepo->expects($this->once())->method('markGroupPending')->with(7);

        $this->service->updateGroup(7, 'EU', 'eu', null, null, '10.0.0.9', null, 3600, true, 0, [1, 2]);
    }

    public function testUpdateGroupMarksZonesPendingWhenMasterIpv6Changes(): void
    {
        $this->groupRepo->expects($this->once())->method('findById')->with(7)->willReturn(['id' => 7, 'master_server_ip' => '10.0.0.1', 'master_server_ipv6' => '2a01:4f8::1', 'default_ttl' => 3600]);
        $this->serverRepo->expects($this->once())->method('findServerIdsByGroupId')->with(7)->willReturn([1, 2]);

        $this->userDomainRepo->expects($this->once())->method('markGroupPending')->with(7);

        $this->service->updateGroup(7, 'EU', 'eu', null, null, '10.0.0.1', '2a01:4f8::2', 3600, true, 0, [1, 2]);
    }

    public function testUpdateGroupDoesNotMarkPendingWhenServerSetUnchanged(): void
    {
        // Same server set in a different order, same master IP and TTL: no re-sync.
        $this->groupRepo->expects($this->once())->method('findById')->with(7)->willReturn(['id' => 7, 'master_server_ip' => '10.0.0.1', 'default_ttl' => 3600]);
        $this->serverRepo->expects($this->once())->method('findServerIdsByGroupId')->with(7)->willReturn([2, 1]);

        $this->userDomainRepo->expects($this->never())->method('markGroupPending');
        $this->nsServerService->expects($this->never())->method('drainGroupFromServers');

        $this->service->updateGroup(7, 'EU Renamed', 'eu', 'new desc', null, '10.0.0.1', null, 3600, true, 5, [1, 2]);
    }

    public function testUpdateGroupMarksZonesPendingWhenDefaultTtlChanges(): void
    {
        $this->groupRepo->expects($this->once())->method('findById')->with(7)->willReturn(['id' => 7, 'master_server_ip' => '10.0.0.1', 'default_ttl' => 3600]);
        $this->serverRepo->expects($this->once())->method('findServerIdsByGroupId')->with(7)->willReturn([1, 2]);

        $this->userDomainRepo->expects($this->once())->method('markGroupPending')->with(7);

        $this->service->updateGroup(7, 'EU', 'eu', null, null, '10.0.0.1', null, 7200, true, 0, [1, 2]);
    }

    public function testUpdateGroupDrainsServersRemovedFromGroup(): void
    {
        // Server 3 dropped from the group: its stale slave zones must be drained.
        $this->groupRepo->expects($this->once())->method('findById')->with(7)->willReturn(['id' => 7, 'master_server_ip' => '10.0.0.1', 'default_ttl' => 3600]);
        $this->serverRepo->expects($this->once())->method('findServerIdsByGroupId')->with(7)->willReturn([1, 2, 3]);

        $this->nsServerService->expects($this->once())->method('drainGroupFromServers')->with(7, [3]);
        $this->userDomainRepo->expects($this->once())->method('markGroupPending')->with(7);

        $this->service->updateGroup(7, 'EU', 'eu', null, null, '10.0.0.1', null, 3600, true, 0, [1, 2]);
    }

    public function testCreateGroupRejectsInvalidMasterIpv6(): void
    {
        $this->groupRepo->method('findBySlug')->willReturn(null);

        $result = $this->service->createGroup('EU', 'eu', null, null, '10.0.0.1', 'not-a-v6', 3600, true, 0, [1]);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('master_server_ipv6', $result);
    }

    // --- availability ---

    public function testGetAvailableForUserGroupReturnsGroups(): void
    {
        $groups = [['id' => 1, 'name' => 'EU']];
        $this->groupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn($groups);

        $this->assertSame($groups, $this->service->getAvailableForUserGroup(5));
    }

    public function testIsAvailableToUserGroupDelegates(): void
    {
        $this->userGroupRepo->expects($this->once())->method('isNsGroupAvailableToUserGroup')->with(1, 5)->willReturn(true);

        $this->assertTrue($this->service->isAvailableToUserGroup(1, 5));
    }

    public function testGetAvailableForUserReturnsAllActiveGroupsForAdmin(): void
    {
        // An admin bypasses the user-group restriction even when assigned to one.
        $active = [['id' => 1, 'name' => 'EU'], ['id' => 7, 'name' => 'RU']];
        $this->groupRepo->method('findActive')->willReturn($active);
        $this->groupRepo->expects($this->never())->method('findAvailableForUserGroup');

        $this->assertSame($active, $this->service->getAvailableForUser($this->createUser('admin', 5)));
    }

    public function testGetAvailableForUserFiltersByUserGroup(): void
    {
        $available = [['id' => 7, 'name' => 'RU']];
        $this->groupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn($available);
        $this->groupRepo->expects($this->never())->method('findActive');

        $this->assertSame($available, $this->service->getAvailableForUser($this->createUser('user', 5)));
    }

    public function testGetAvailableForUserWithoutUserGroupReturnsAllActiveGroups(): void
    {
        $active = [['id' => 1, 'name' => 'EU']];
        $this->groupRepo->method('findActive')->willReturn($active);
        $this->groupRepo->expects($this->never())->method('findAvailableForUserGroup');

        $this->assertSame($active, $this->service->getAvailableForUser($this->createUser('user', null)));
    }

    private function createUser(string $role, ?int $userGroupId): User
    {
        return User::fromArray([
            'id' => 1,
            'uuid' => 'test-uuid',
            'email' => 'test@example.com',
            'password' => 'hashed',
            'name' => 'Test User',
            'role' => $role,
            'status' => 'active',
            'user_group_id' => $userGroupId,
        ]);
    }
}
