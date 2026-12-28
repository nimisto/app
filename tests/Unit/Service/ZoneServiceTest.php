<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Exception\DomainBlacklistedException;
use App\Exception\PowerDnsException;
use App\Exception\DomainConflictException;
use App\Exception\NsGroupUnavailableException;
use App\Exception\QuotaExceededException;
use App\Exception\ZoneAlreadyExistsException;
use App\Repository\NsGroupRepository;
use App\Repository\NsGroupServerRepository;
use App\Repository\UserDomainRepository;
use App\Repository\UserRepository;
use App\Repository\ZoneNsGroupMigrationRepository;
use App\Service\AuditLogService;
use App\Service\DnsBlacklistService;
use App\Service\NotificationService;
use App\Service\NsAliasService;
use App\Service\NsServerService;
use App\Service\PowerDnsClient;
use App\Service\RecordService;
use App\Service\SettingsService;
use App\Service\UserGroupService;
use App\Service\WebhookService;
use App\Service\ZoneService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;

class ZoneServiceTest extends TestCase
{
    private UserDomainRepository&MockObject $userDomainRepo;
    private NsGroupRepository&MockObject $nsGroupRepo;
    private NsGroupServerRepository&MockObject $nsGroupServerRepo;
    private NsServerService&MockObject $nsServerService;
    private PowerDnsClient&MockObject $powerDnsClient;
    private DnsBlacklistService&MockObject $blacklistService;
    private UserGroupService&MockObject $userGroupService;
    private AuditLogService&MockObject $auditLogService;
    private SettingsService&MockObject $settingsService;
    private NsAliasService&MockObject $nsAliasService;
    private WebhookService&MockObject $webhookService;
    private NotificationService&MockObject $notificationService;
    private UserRepository&MockObject $userRepo;
    private ZoneNsGroupMigrationRepository&MockObject $migrationRepo;
    private ZoneService $service;
    private RecordService&MockObject $recordService;

    protected function setUp(): void
    {
        $this->userDomainRepo = $this->createMock(UserDomainRepository::class);
        $this->nsGroupRepo = $this->createMock(NsGroupRepository::class);
        $this->nsGroupServerRepo = $this->createMock(NsGroupServerRepository::class);
        $this->nsServerService = $this->createMock(NsServerService::class);
        $this->powerDnsClient = $this->createMock(PowerDnsClient::class);
        $this->blacklistService = $this->createMock(DnsBlacklistService::class);
        $this->userGroupService = $this->createMock(UserGroupService::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);
        $this->settingsService = $this->createMock(SettingsService::class);

        $this->nsAliasService = $this->createMock(NsAliasService::class);
        // White-label SOA contact defaults to the NS-group admin email (2nd arg).
        $this->nsAliasService->method('getEffectiveSoaEmail')->willReturnArgument(1);
        $this->webhookService = $this->createMock(WebhookService::class);
        $this->userRepo = $this->createMock(UserRepository::class);
        $this->migrationRepo = $this->createMock(ZoneNsGroupMigrationRepository::class);

        $this->service = new ZoneService(
            $this->userDomainRepo,
            $this->nsGroupRepo,
            $this->nsGroupServerRepo,
            $this->nsServerService,
            $this->powerDnsClient,
            $this->blacklistService,
            $this->userGroupService,
            $this->auditLogService,
            $this->nsAliasService,
            $this->settingsService,
            $this->notificationService = $this->createMock(NotificationService::class),
            $this->webhookService,
            $this->createMock(TranslatorInterface::class),
            new NullLogger(),
            $this->createMock(Connection::class),
            $this->userRepo,
            $this->migrationRepo,
            $this->recordService = $this->createMock(RecordService::class),
        );
    }

    public function testACloneThatDoesNotFitLeavesNoEmptyZone(): void
    {
        $this->userDomainRepo->method('findById')->willReturn(['id' => 5, 'user_id' => 1, 'type' => 'master', 'domain_name' => 'a.example', 'ns_group_id' => 1]);
        $this->powerDnsClient->method('getZone')->willReturn(['rrsets' => []]);
        $this->recordService->method('withinRecordQuota')->willThrowException(new QuotaExceededException('records', 3));
        $this->userDomainRepo->expects($this->never())->method('create');

        $this->expectException(QuotaExceededException::class);
        $this->service->cloneZone(5, 'b.example', $this->createUser(1));
    }

    public function testCreateThrowsQuotaExceeded(): void
    {
        $user = $this->createUser(1);

        $this->userGroupService->method('getMaxDomains')->willReturn(5);
        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'Default']]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->userDomainRepo->method('countByUserIdForUpdate')->willReturn(5);

        $this->expectException(QuotaExceededException::class);

        $this->service->create($user, 'example.com', null);
    }

    public function testCreateAllowedWhenUnderQuota(): void
    {
        $user = $this->createUser(1);

        $this->userGroupService->method('getMaxDomains')->willReturn(10);
        $this->userDomainRepo->method('countByUserId')->willReturn(3);
        $this->userDomainRepo->method('existsForUser')->willReturn(false);
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'Default']]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);
        $this->userDomainRepo->method('create')->willReturn(1);

        $id = $this->service->create($user, 'example.com', null);

        $this->assertSame(1, $id);
    }

    public function testCreateUnlimitedQuota(): void
    {
        $user = $this->createUser(1);

        $this->userGroupService->method('getMaxDomains')->willReturn(null);
        $this->userDomainRepo->method('existsForUser')->willReturn(false);
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'Default']]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);
        $this->userDomainRepo->method('create')->willReturn(1);

        $id = $this->service->create($user, 'example.com', null);

        $this->assertSame(1, $id);
    }

    public function testCreateThrowsBlacklisted(): void
    {
        $user = $this->createUser(1);

        $this->blacklistService->method('checkDomain')
            ->willThrowException(new DomainBlacklistedException('example.com'));

        $this->expectException(DomainBlacklistedException::class);

        $this->service->create($user, 'example.com', null);
    }

    public function testOnlyAnAdministratorMayAddAPublicSuffix(): void
    {
        $this->blacklistService->expects($this->exactly(2))->method('checkPublicSuffix')->with('co.uk')
            ->willThrowException(new DomainBlacklistedException('co.uk'));
        $this->userGroupService->method('hasFeature')->willReturn(true);
        $refused = 0;

        foreach (['user', 'admin'] as $role) {
            $user = $this->createUser(1, $role);

            foreach ([fn () => $this->service->create($user, 'co.uk', null), fn () => $this->service->createSlaveZone($user, 'co.uk', '8.8.8.8', null)] as $create) {
                try {
                    $create();
                } catch (DomainBlacklistedException) {
                    ++$refused;
                } catch (\RuntimeException) {
                    // An administrator gets past the check, to the missing NS group.
                }
            }
        }

        $this->assertSame(2, $refused);
    }

    /**
     * PowerDNS reads `v\105ctim.com` as `victim.com`, the uniqueness checks do not.
     *
     * @param string $name a name that must never reach PowerDNS
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeZoneNames')]
    public function testANameThatIsNoPlainHostNameIsRefused(string $name): void
    {
        $this->userGroupService->method('hasFeature')->willReturn(true);
        $this->userDomainRepo->expects($this->never())->method('create');
        $refused = 0;

        foreach ([
            fn (): int => $this->service->create($this->createUser(1), $name, null),
            fn (): int => $this->service->createSlaveZone($this->createUser(1), $name, '8.8.8.8', null),
        ] as $create) {
            try {
                $create();
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }

        $this->assertSame(2, $refused);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeZoneNames(): iterable
    {
        yield 'escaped letter' => ['v\\105ctim.com'];
        yield 'escaped dot' => ['www\\.victim.com'];
        yield 'a top-level domain' => ['com'];
        yield 'space' => ['vic tim.com'];
        yield 'empty label' => ['victim..com'];
        yield 'line break' => ["victim.com\n."];
    }

    public function testAZoneAlreadyOnThePanelServerIsNotTakenOver(): void
    {
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'Default']]);
        $this->powerDnsClient->expects($this->once())->method('zoneExists')->with('example.com.')->willReturn(true);
        $this->userDomainRepo->expects($this->never())->method('create');

        $this->expectException(\App\Exception\ZoneExistsOnServerException::class);

        $this->service->create($this->createUser(1), 'example.com', null);
    }

    public function testCreateThrowsDuplicate(): void
    {
        $user = $this->createUser(1);

        $this->userDomainRepo->method('existsGlobally')->willReturn(true);

        $this->expectException(ZoneAlreadyExistsException::class);

        $this->service->create($user, 'example.com', null);
    }

    public function testCreateStoresIdnDomainAsAce(): void
    {
        $user = $this->createUser(1);

        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'Default']]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);

        $captured = null;
        $this->userDomainRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 1;
        });

        // The blacklist and uniqueness checks must see the ACE form.
        $blacklistSeen = null;
        $this->blacklistService->method('checkDomain')->willReturnCallback(function (string $domain) use (&$blacklistSeen): void {
            $blacklistSeen = $domain;
        });

        $this->service->create($user, 'педсайт.рф', null);

        $this->assertSame('xn--80ahcs0aoj.xn--p1ai', $captured['domain_name']);
        $this->assertSame('pending', $captured['sync_status']);
        $this->assertSame('xn--80ahcs0aoj.xn--p1ai', $blacklistSeen);
    }

    public function testCreateRejectsNonConvertibleDomain(): void
    {
        $user = $this->createUser(1);

        $this->expectException(\InvalidArgumentException::class);

        // A non-ASCII label that ICU cannot encode within the 63-octet limit.
        $this->service->create($user, str_repeat('пример', 12) . '.рф', null);
    }

    public function testCreateThrowsOnCrossUserConflict(): void
    {
        $user = $this->createUser(1);

        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        // A parent zone "example.com" is held by a different user (#7).
        $this->userDomainRepo->method('findCrossUserConflict')->willReturn([
            'id' => 42,
            'user_id' => 7,
            'domain_name' => 'example.com',
        ]);

        $this->expectException(DomainConflictException::class);

        $this->service->create($user, 'sub.example.com', null);
    }

    public function testCreateSlaveThrowsOnCrossUserConflict(): void
    {
        $user = $this->createUser(1);

        $this->userGroupService->method('hasFeature')->willReturn(true);
        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->userDomainRepo->method('findCrossUserConflict')->willReturn([
            'id' => 42,
            'user_id' => 7,
            'domain_name' => 'example.com',
        ]);

        $this->expectException(DomainConflictException::class);

        $this->service->createSlaveZone($user, 'sub.example.com', '192.0.2.1', null);
    }

    // --- NS group availability ---

    public function testCreateUsesFirstGroupAvailableToUserNotFirstActive(): void
    {
        // The user's user group only reaches group #7, while the globally first
        // active group is #1 – the old fallback would have published the zone
        // on nameservers the user is not entitled to.
        $user = $this->createUser(1, 'user', 5);

        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'EU']]);
        $this->nsGroupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn([['id' => 7, 'name' => 'RU']]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);

        $captured = null;
        $this->userDomainRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 1;
        });

        $this->service->create($user, 'example.com', null);

        $this->assertSame(7, $captured['ns_group_id']);
    }

    public function testCreateRejectsNsGroupNotAvailableToUser(): void
    {
        $user = $this->createUser(1, 'user', 5);

        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn([['id' => 7, 'name' => 'RU']]);

        $this->userDomainRepo->expects($this->never())->method('create');

        $this->expectException(NsGroupUnavailableException::class);

        $this->service->create($user, 'example.com', 1);
    }

    public function testCreateAcceptsAvailableNsGroupId(): void
    {
        $user = $this->createUser(1, 'user', 5);

        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn([
            ['id' => 7, 'name' => 'RU'],
            ['id' => 9, 'name' => 'EU'],
        ]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);

        $captured = null;
        $this->userDomainRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 1;
        });

        $this->service->create($user, 'example.com', 9);

        $this->assertSame(9, $captured['ns_group_id']);
    }

    public function testCreateAdminMayUseAnyActiveGroup(): void
    {
        // An admin assigned to a user group still picks from all active groups.
        $user = $this->createUser(1, 'admin', 5);

        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->method('findActive')->willReturn([
            ['id' => 1, 'name' => 'EU'],
            ['id' => 7, 'name' => 'RU'],
        ]);
        $this->nsGroupRepo->expects($this->never())->method('findAvailableForUserGroup');
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);

        $captured = null;
        $this->userDomainRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 1;
        });

        $this->service->create($user, 'example.com', 7);

        $this->assertSame(7, $captured['ns_group_id']);
    }

    public function testCreateThrowsRuntimeWhenNoGroupAvailable(): void
    {
        $user = $this->createUser(1, 'user', 5);

        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No NS group available. Please create an NS group first.');

        $this->service->create($user, 'example.com', null);
    }

    public function testCreateSlaveZoneUsesFirstGroupAvailableToUser(): void
    {
        $user = $this->createUser(1, 'user', 5);

        $this->userGroupService->method('hasFeature')->willReturn(true);
        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'EU']]);
        $this->nsGroupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn([['id' => 7, 'name' => 'RU']]);
        $this->nsGroupRepo->method('findById')->willReturn(['id' => 7, 'name' => 'RU', 'master_server_ip' => '203.0.113.1']);
        $this->nsGroupServerRepo->method('findMasterServerByGroupId')->willReturn(null);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);

        $captured = null;
        $this->userDomainRepo->method('create')->willReturnCallback(function (array $data) use (&$captured): int {
            $captured = $data;

            return 1;
        });

        $this->service->createSlaveZone($user, 'example.com', '198.51.100.9', null);

        $this->assertSame(7, $captured['ns_group_id']);
        $this->assertSame('slave', $captured['type']);
    }

    public function testCreateSlaveZoneRejectsUnavailableNsGroup(): void
    {
        $user = $this->createUser(1, 'user', 5);

        $this->userGroupService->method('hasFeature')->willReturn(true);
        $this->userDomainRepo->method('existsGlobally')->willReturn(false);
        $this->nsGroupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn([['id' => 7, 'name' => 'RU']]);

        $this->userDomainRepo->expects($this->never())->method('create');

        $this->expectException(NsGroupUnavailableException::class);

        $this->service->createSlaveZone($user, 'example.com', '198.51.100.9', 1);
    }

    // --- changeNsGroup ---

    /**
     * The headline authorization test. The owner's user group reaches group #7
     * only; an ADMIN actor submits #1, which is in findActive() but not in the
     * owner's list. Resolving availability against the actor instead of the
     * owner would accept it and park the zone in a group the customer could
     * never have chosen – and every future sync re-reads that group.
     */
    public function testChangeNsGroupRejectsGroupNotAvailableToOwner(): void
    {
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'EU']]);
        $this->nsGroupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn([['id' => 7, 'name' => 'RU']]);

        $this->userDomainRepo->expects($this->never())->method('update');

        $this->expectException(NsGroupUnavailableException::class);

        $this->service->changeNsGroup(1, 1, $this->createUser(99, 'admin'));
    }

    public function testChangeNsGroupRepointsTheZoneAndMarksItPending(): void
    {
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 9 => [11]]);

        $captured = null;
        $this->userDomainRepo->method('update')->willReturnCallback(function (int $id, array $data) use (&$captured): void {
            if (isset($data['ns_group_id'])) {
                $captured = $data;
            }
        });

        $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));

        $this->assertSame(9, $captured['ns_group_id']);
        $this->assertSame('pending', $captured['sync_status']);
    }

    public function testChangeNsGroupOpensADeferredDrainWhenTheNsSetChanges(): void
    {
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 9 => [11]]);

        $opened = [];
        $this->migrationRepo->method('open')->willReturnCallback(
            function (int $zoneId, int $old, int $new, string $drainAfter) use (&$opened): int {
                $opened[] = [$zoneId, $old, $new, $drainAfter];

                return 1;
            }
        );
        $this->nsServerService->expects($this->never())->method('removeZoneFromGroupServers');

        $result = $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));

        $this->assertCount(1, $opened);
        $this->assertSame([1, 7, 9], array_slice($opened[0], 0, 3));
        $this->assertFalse($result['drained_immediately']);
        $this->assertSame($opened[0][3], $result['drain_after']);
    }

    public function testChangeNsGroupDrainsImmediatelyWhenTheNsSetIsUnchanged(): void
    {
        // Both groups publish the same nameserver, so the delegation registered
        // at the registrar does not change and there is no lag to wait out.
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 9 => [10]]);

        $this->migrationRepo->expects($this->never())->method('open');
        $this->nsServerService->expects($this->once())->method('removeZoneFromGroupServers')
            ->with('example.com.', 7, [10])
            ->willReturn(['removed' => 0, 'failed' => 0]);

        $result = $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));

        $this->assertTrue($result['drained_immediately']);
        $this->assertNull($result['drain_after']);
    }

    public function testChangeNsGroupTracksAnImmediateDrainThatCouldNotFinish(): void
    {
        // The immediate branch has the cron's problem in miniature: the drain is
        // non-fatal per server, so an unreachable member keeps its copy and
        // nothing here would ever come back for it. The move opens a tracking
        // row due at once instead, and the nightly drain retries until every
        // member is clear.
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 9 => [10]]);

        $opened = [];
        $this->migrationRepo->method('open')->willReturnCallback(
            function (int $zoneId, int $old, int $new, string $drainAfter) use (&$opened): int {
                $opened[] = [$zoneId, $old, $new, $drainAfter];

                return 1;
            }
        );
        $this->nsServerService->method('removeZoneFromGroupServers')
            ->willReturn(['removed' => 1, 'failed' => 1]);

        $result = $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));

        $this->assertCount(1, $opened);
        $this->assertSame([1, 7, 9], array_slice($opened[0], 0, 3));
        $this->assertFalse($result['drained_immediately']);
        $this->assertSame($opened[0][3], $result['drain_after']);
    }

    public function testChangeNsGroupDispatchesZoneUpdated(): void
    {
        $this->givenZone(['ns_group_id' => 7, 'ns_group_slug' => 'ru']);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU', 'slug' => 'ru'], ['id' => 9, 'name' => 'EU', 'slug' => 'eu']], 5);
        $this->givenGroupServers([7 => [10], 9 => [11]]);

        $dispatched = [];
        $this->webhookService->method('dispatch')->willReturnCallback(
            function (string $event, array $data, ?int $userId) use (&$dispatched): void {
                $dispatched[] = [$event, $data, $userId];
            }
        );

        $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));

        $this->assertCount(1, $dispatched);
        $this->assertSame('zone.updated', $dispatched[0][0]);
        // Groups travel as slugs in the payload: the public identifier an API
        // consumer can act on, not the display name.
        $this->assertSame(['from' => 'ru', 'to' => 'eu'], $dispatched[0][1]['changes']['ns_group']);
        $this->assertSame('example.com', $dispatched[0][1]['zone']['name']);
        $this->assertSame(1, $dispatched[0][2]);
    }

    public function testChangeNsGroupAuditsOnTheOwnersTrailWhenAnAdminActs(): void
    {
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 9 => [11]]);

        $logged = null;
        $this->auditLogService->method('logAction')->willReturnCallback(
            function (string $action, string $type, string $id, array $data, ?int $userId) use (&$logged): void {
                if ($action === 'zone.ns_group_change') {
                    $logged = [$data, $userId];
                }
            }
        );

        $result = $this->service->changeNsGroup(1, 9, $this->createUser(99, 'admin'));

        $this->assertNotNull($logged);
        $this->assertSame(1, $logged[1], 'the entry belongs to the owner, not the acting admin');
        $this->assertSame('admin', $logged[0]['actor']);
        $this->assertSame('RU', $logged[0]['from']);
        $this->assertSame('EU', $logged[0]['to']);
        $this->assertSame('master', $logged[0]['zone_type']);
        $this->assertSame($result['drain_after'], $logged[0]['drain_after']);
    }

    public function testChangeNsGroupCapturesTheOldGroupUnderTheRowLock(): void
    {
        // A concurrent move landed between the unlocked load and the lock, so
        // the row is already on group #8. The drain has to be opened for #8 –
        // the group the zone is really leaving – not for the #7 the first read
        // saw, or #8's copies are stranded on its servers forever.
        $this->givenZone(['ns_group_id' => 7], ['ns_group_id' => 8]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 8, 'name' => 'US'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 8 => [12], 9 => [11]]);

        $opened = [];
        $this->migrationRepo->method('open')->willReturnCallback(
            function (int $zoneId, int $old, int $new) use (&$opened): int {
                $opened[] = [$old, $new];

                return 1;
            }
        );

        $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));

        $this->assertSame([[8, 9]], $opened);
    }

    public function testChangeNsGroupCancelsAnOpenDrainWhenMovingBack(): void
    {
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 9 => [11]]);

        $this->migrationRepo->expects($this->once())->method('deleteOpen')->with(1, 9)->willReturn(1);

        $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));
    }

    public function testChangeNsGroupRejectsTheCurrentGroup(): void
    {
        $this->givenZone(['ns_group_id' => 9]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 9, 'name' => 'EU']], 5);

        $this->userDomainRepo->expects($this->never())->method('update');

        $this->expectException(\InvalidArgumentException::class);

        $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));
    }

    public function testChangeNsGroupRejectsASuspendedZone(): void
    {
        $this->givenZone(['ns_group_id' => 7, 'status' => 'suspended']);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);

        $this->userDomainRepo->expects($this->never())->method('update');

        $this->expectException(\InvalidArgumentException::class);

        $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));
    }

    public function testChangeNsGroupRejectsAGroupWithNoServers(): void
    {
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        // Group #9 exists and is available, but has no member servers: the zone
        // would be served by the panel master alone.
        $this->givenGroupServers([7 => [10], 9 => []]);

        $this->userDomainRepo->expects($this->never())->method('update');

        $this->expectException(\RuntimeException::class);

        $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));
    }

    public function testChangeNsGroupOnASlaveZoneTriggersARetransfer(): void
    {
        $this->givenZone(['ns_group_id' => 7, 'type' => 'slave', 'master_ip' => '198.51.100.9']);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 9 => [11]]);

        $this->powerDnsClient->expects($this->once())->method('retransferZone')->with('example.com.');

        $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));
    }

    public function testChangeNsGroupDoesNotRevertOnASyncFailure(): void
    {
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->givenGroups([['id' => 7, 'name' => 'RU'], ['id' => 9, 'name' => 'EU']], 5);
        $this->givenGroupServers([7 => [10], 9 => [11]]);

        $this->powerDnsClient->method('zoneExists')->willThrowException(new PowerDnsException('pdns down'));

        $writes = [];
        $this->userDomainRepo->method('update')->willReturnCallback(function (int $id, array $data) use (&$writes): void {
            if (isset($data['ns_group_id'])) {
                $writes[] = (int) $data['ns_group_id'];
            }
        });

        $result = $this->service->changeNsGroup(1, 9, $this->createUser(1, 'user', 5));

        $this->assertFalse($result['synced']);
        $this->assertSame([9], $writes, 'ns_group_id must be written once, to the new group, and never reverted');
    }

    public function testGetAvailableNsGroupsForZoneUsesTheOwnersEntitlement(): void
    {
        // Queried as an admin would (no actor is passed at all): the list must
        // still be the restricted owner's, not every active group.
        $this->givenZone(['ns_group_id' => 7]);
        $this->givenOwner(1, 5);
        $this->nsGroupRepo->method('findActive')->willReturn([['id' => 1, 'name' => 'EU'], ['id' => 7, 'name' => 'RU']]);
        $this->nsGroupRepo->expects($this->once())->method('findAvailableForUserGroup')->with(5)->willReturn([['id' => 7, 'name' => 'RU']]);

        $this->assertSame([['id' => 7, 'name' => 'RU']], $this->service->getAvailableNsGroupsForZone(1));
    }

    public function testGetAvailableNsGroupsForZoneIsEmptyForAnUnknownZone(): void
    {
        $this->userDomainRepo->method('findById')->willReturn(null);

        $this->assertSame([], $this->service->getAvailableNsGroupsForZone(404));
    }

    // --- reconcileGroup ---

    public function testReconcileGroupDryRunReportsDriftWithoutWriting(): void
    {
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn(['id' => 5, 'slug' => 'eu', 'master_server_ip' => '10.0.0.1']);
        $this->userDomainRepo->expects($this->once())->method('findActiveByNsGroup')->with(5)->willReturn([
            ['id' => 1, 'domain_name' => 'example.com'],
        ]);
        $this->nsGroupServerRepo->expects($this->once())->method('findSlaveServersByGroupId')->with(5)->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0],
        ]);
        $this->nsServerService->method('getActiveServers')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0],
            ['id' => 20, 'hostname' => 'ns-old.tech', 'is_master' => 0],
        ]);

        $memberClient = $this->createMock(PowerDnsClient::class);
        $memberClient->method('zoneExists')->willReturn(false);   // zone absent on a current member
        $outsiderClient = $this->createMock(PowerDnsClient::class);
        $outsiderClient->method('zoneExists')->willReturn(true);  // zone still present on an ex-member
        $this->nsServerService->method('createClientForServer')->willReturnCallback(
            fn (array $s) => (int) $s['id'] === 20 ? $outsiderClient : $memberClient
        );

        // Dry-run must not mutate anything.
        $this->userDomainRepo->expects($this->never())->method('updateSyncStatus');
        $outsiderClient->expects($this->never())->method('deleteZone');

        $stats = $this->service->reconcileGroup(5, true);

        $this->assertSame(1, $stats['total']);
        $this->assertSame(0, $stats['synced']);
        $this->assertSame(0, $stats['pruned']);
        $this->assertCount(1, $stats['missing']);
        $this->assertSame('ns-eu.tech', $stats['missing'][0]['server']);
        $this->assertCount(1, $stats['orphans']);
        $this->assertSame('ns-old.tech', $stats['orphans'][0]['server']);
    }

    public function testReconcileGroupDoesNotPruneAZoneWithAnOpenMigration(): void
    {
        // The zone moved into group #5; its copy on group #3's server (#20) is
        // deliberately kept until the drain is due. Reconciling #5 finds #20
        // among the non-members – pruning it there would void the grace period
        // on a command run for entirely unrelated reasons.
        $zone = ['id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master'];

        $this->nsGroupRepo->method('findById')->willReturn(['id' => 5, 'slug' => 'eu', 'master_server_ip' => '10.0.0.1']);
        $this->userDomainRepo->method('findActiveByNsGroup')->willReturn([$zone]);
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn($zone);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
        ]);
        $this->nsServerService->method('getActiveServers')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0],
            ['id' => 20, 'hostname' => 'ns-old.tech', 'is_master' => 0],
        ]);

        $this->migrationRepo->expects($this->once())->method('findOpenGroupIdsByZone')->with(1)->willReturn([3]);
        $this->nsGroupServerRepo->expects($this->once())->method('findServerIdsByGroupId')->with(3)->willReturn([20]);

        $memberClient = $this->createMock(PowerDnsClient::class);
        $outsiderClient = $this->createMock(PowerDnsClient::class);
        $outsiderClient->method('zoneExists')->willReturn(true);
        $outsiderClient->expects($this->never())->method('deleteZone');
        $this->nsServerService->method('createClientForServer')->willReturnCallback(
            fn (array $s) => (int) $s['id'] === 20 ? $outsiderClient : $memberClient
        );

        $stats = $this->service->reconcileGroup(5, false);

        $this->assertSame(0, $stats['pruned']);
        $this->assertSame([], $stats['orphans']);
        $this->assertSame([['zone' => 'example.com', 'server' => 'ns-old.tech']], $stats['deferred']);
    }

    public function testDeleteAlsoDrainsGroupsWithAnOpenNsGroupMigration(): void
    {
        // The zone_ns_group_migrations FK cascades, so deleting the row destroys
        // the only record of the copies left on group #3 – they have to go with
        // the zone or they keep answering for a domain the customer sold on.
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'user_id' => 7, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'type' => 'master',
        ]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->migrationRepo->expects($this->once())->method('findOpenGroupIdsByZone')->with(1)->willReturn([3]);
        $this->nsGroupServerRepo->expects($this->once())->method('findServerIdsByGroupId')->with(5)->willReturn([10]);

        $this->nsServerService->expects($this->once())->method('removeZoneFromGroupServers')
            ->with('example.com.', 3, [10])
            ->willReturn(['removed' => 1, 'failed' => 0]);
        $this->migrationRepo->expects($this->once())->method('deleteOpen')->with(1, 3)->willReturn(1);

        $this->service->delete(1);
    }

    public function testDeleteClosesTheTrackingRowEvenWhenAServerWasUnreachable(): void
    {
        // Unlike the cron drain, the delete path cannot leave the row open: the
        // FK cascade destroys it with the zone either way, and there would be
        // nothing left for a retry to act on. The copy becomes an ordinary
        // orphan for app:dns:reconcile-group, and the failure is logged.
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'user_id' => 7, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'type' => 'master',
        ]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->migrationRepo->expects($this->once())->method('findOpenGroupIdsByZone')->with(1)->willReturn([3]);
        $this->nsGroupServerRepo->expects($this->once())->method('findServerIdsByGroupId')->with(5)->willReturn([10]);

        $this->nsServerService->method('removeZoneFromGroupServers')
            ->willReturn(['removed' => 0, 'failed' => 1]);

        $this->migrationRepo->expects($this->once())->method('deleteOpen')->with(1, 3)->willReturn(1);
        $this->userDomainRepo->expects($this->once())->method('delete')->with(1);

        $this->service->delete(1);
    }

    public function testMarkZonesForDeletionDrainsDeferredGroups(): void
    {
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'user_id' => 7, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'type' => 'master',
        ]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->migrationRepo->expects($this->once())->method('findOpenGroupIdsByZone')->with(1)->willReturn([3]);
        $this->nsGroupServerRepo->expects($this->once())->method('findServerIdsByGroupId')->with(5)->willReturn([10]);

        $this->nsServerService->expects($this->once())->method('removeZoneFromGroupServers')
            ->with('example.com.', 3, [10])
            ->willReturn(['removed' => 1, 'failed' => 0]);

        $this->assertSame(1, $this->service->markZonesForDeletion([1]));
    }

    public function testReconcileGroupApplyPrunesOrphans(): void
    {
        $zone = ['id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master'];

        $this->nsGroupRepo->method('findById')->willReturn(['id' => 5, 'slug' => 'eu', 'master_server_ip' => '10.0.0.1']);
        $this->userDomainRepo->method('findActiveByNsGroup')->willReturn([$zone]);
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn($zone);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
        ]);
        $this->nsServerService->method('getActiveServers')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0],
            ['id' => 20, 'hostname' => 'ns-old.tech', 'is_master' => 0],
        ]);

        $memberClient = $this->createMock(PowerDnsClient::class);
        $outsiderClient = $this->createMock(PowerDnsClient::class);
        $outsiderClient->method('zoneExists')->willReturn(true);
        // The orphan copy must be deleted from the ex-member.
        $outsiderClient->expects($this->once())->method('deleteZone')->with('example.com.');
        $this->nsServerService->method('createClientForServer')->willReturnCallback(
            fn (array $s) => (int) $s['id'] === 20 ? $outsiderClient : $memberClient
        );

        $stats = $this->service->reconcileGroup(5, false);

        $this->assertSame(1, $stats['pruned']);
        $this->assertCount(1, $stats['orphans']);
    }

    // --- dual-stack AXFR masters ---

    public function testSyncProvisionsSlaveZoneWithBothMasterIps(): void
    {
        // No is_master server in the group, so resolveMasterIps falls back to
        // the group's IPv4 + IPv6 master addresses – both must reach the slave.
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master',
        ]);
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn([
            'id' => 5, 'admin_email' => null, 'default_ttl' => 3600,
            'master_server_ip' => '203.0.113.1', 'master_server_ipv6' => '2a01:4f8::1',
        ]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findMasterServerByGroupId')->willReturn(null);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
        ]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);

        $captured = null;
        $slaveClient = $this->createMock(PowerDnsClient::class);
        $slaveClient->method('zoneExists')->willReturn(false);
        $slaveClient->method('createSlaveZone')->willReturnCallback(function (string $name, array $masters) use (&$captured): array {
            $captured = $masters;

            return [];
        });
        $this->nsServerService->method('createClientForServer')->willReturn($slaveClient);

        $this->service->syncZoneToPowerDns(1);

        $this->assertSame(['203.0.113.1', '2a01:4f8::1'], $captured);
    }

    public function testSyncMasterZoneNotifiesSlavesAfterProvisioningThem(): void
    {
        // The NOTIFY must go out after the slave zones exist, otherwise a slave
        // still being created misses it and sits on the old serial until its
        // refresh interval elapses.
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master',
        ]);
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn([
            'id' => 5, 'admin_email' => null, 'default_ttl' => 3600, 'master_server_ip' => '203.0.113.1',
        ]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findMasterServerByGroupId')->willReturn(null);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
        ]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);

        $order = [];
        $slaveClient = $this->createMock(PowerDnsClient::class);
        $slaveClient->method('zoneExists')->willReturn(false);
        $slaveClient->method('createSlaveZone')->willReturnCallback(function () use (&$order): array {
            $order[] = 'slave-created';

            return [];
        });
        $this->nsServerService->method('createClientForServer')->willReturn($slaveClient);

        $this->powerDnsClient->expects($this->once())->method('notifySlaves')
            ->with('example.com.')
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'notify';
            });

        $this->service->syncZoneToPowerDns(1);

        $this->assertSame(['slave-created', 'notify'], $order);
    }

    public function testSyncMasterZoneSurvivesAFailedNotify(): void
    {
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master',
        ]);
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn([
            'id' => 5, 'admin_email' => null, 'default_ttl' => 3600, 'master_server_ip' => '203.0.113.1',
        ]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findMasterServerByGroupId')->willReturn(null);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
        ]);
        $this->nsServerService->method('createClientForServer')->willReturn($this->createMock(PowerDnsClient::class));
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);
        $this->powerDnsClient->method('notifySlaves')->willThrowException(new PowerDnsException('notify failed'));

        // The master already holds the correct zone – a NOTIFY failure must not
        // flip the zone to failed or throw.
        $statuses = [];
        $this->userDomainRepo->method('updateSyncStatus')
            ->willReturnCallback(function (int $id, string $status) use (&$statuses): void {
                $statuses[] = $status;
            });

        $this->assertTrue($this->service->syncZoneToPowerDns(1));
        $this->assertSame(['syncing', 'synced'], $statuses);
    }

    public function testSyncMasterZoneSkipsNotifyWhenGroupHasNoSlaves(): void
    {
        // Single-server group (dev / master-only): nobody to notify, and the
        // master would burn the HTTP timeout resolving NS names for nothing.
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master',
        ]);
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn([
            'id' => 5, 'admin_email' => null, 'default_ttl' => 3600, 'master_server_ip' => '203.0.113.1',
        ]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findMasterServerByGroupId')->willReturn(null);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturn(['id' => 1]);

        $this->powerDnsClient->expects($this->never())->method('notifySlaves');

        $this->assertTrue($this->service->syncZoneToPowerDns(1));
    }

    public function testSyncSlaveZoneFansOutToGroupNameservers(): void
    {
        // A secondary (slave) zone: the panel master AXFRs from the upstream
        // master IP, and the group's other nameservers are in turn provisioned
        // as slaves of the panel master so the whole group serves the zone.
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7,
            'type' => 'slave', 'master_ip' => '198.51.100.9',
        ]);
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn([
            'id' => 5, 'master_server_ip' => '203.0.113.1', 'master_server_ipv6' => null,
        ]);
        $this->nsGroupServerRepo->method('findMasterServerByGroupId')->willReturn(null);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
        ]);

        // Panel master: a Slave zone whose master is the upstream (ISPmanager) IP.
        $masterCreate = null;
        $this->powerDnsClient->method('createZone')->willReturnCallback(function (array $payload) use (&$masterCreate): array {
            $masterCreate = $payload;

            return ['id' => 1];
        });

        // Group nameserver: a Slave zone whose master is the panel master's IP.
        $slaveMasters = null;
        $slaveClient = $this->createMock(PowerDnsClient::class);
        $slaveClient->method('zoneExists')->willReturn(false);
        $slaveClient->method('createSlaveZone')->willReturnCallback(function (string $name, array $masters) use (&$slaveMasters): array {
            $slaveMasters = $masters;

            return [];
        });
        $this->nsServerService->method('createClientForServer')->willReturn($slaveClient);

        $this->service->syncZoneToPowerDns(1);

        $this->assertSame('Slave', $masterCreate['kind'] ?? null);
        $this->assertSame(['198.51.100.9'], $masterCreate['masters'] ?? null);
        $this->assertSame(['203.0.113.1'], $slaveMasters);
    }

    public function testRetransferZoneFansOutToGroupNameservers(): void
    {
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'type' => 'slave',
        ]);
        $this->nsGroupServerRepo->expects($this->once())->method('findSlaveServersByGroupId')->with(5)->willReturn([
            ['id' => 10, 'hostname' => 'ns-eu.tech', 'is_master' => 0, 'api_url' => 'http://a', 'api_key' => 'k'],
        ]);

        // The panel master gets the retransfer...
        $this->powerDnsClient->expects($this->once())->method('retransferZone')->with('example.com.');

        // ...and so does each group nameserver.
        $slaveClient = $this->createMock(PowerDnsClient::class);
        $slaveClient->expects($this->once())->method('retransferZone')->with('example.com.');
        $this->nsServerService->method('createClientForServer')->willReturn($slaveClient);

        $this->service->retransferZone(1);
    }

    // --- SOA RNAME from group admin_email ---

    public function testSyncUsesGroupAdminEmailForSoaRname(): void
    {
        $captured = null;
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master',
        ]);
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn([
            'id' => 5, 'admin_email' => 'hostmaster@example.com', 'default_ttl' => 3600,
        ]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturnCallback(function (array $payload) use (&$captured): array {
            $captured = $payload;

            return ['id' => 1];
        });

        $this->service->syncZoneToPowerDns(1);

        $soa = $captured['rrsets'][0]['records'][0]['content'];
        $this->assertStringContainsString(' hostmaster.example.com. ', $soa);
        $this->assertStringNotContainsString('admin.example.com.', $soa);
    }

    public function testSyncFallsBackToAdminRnameWhenGroupHasNoEmail(): void
    {
        $captured = null;
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master',
        ]);
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn([
            'id' => 5, 'admin_email' => null, 'default_ttl' => 3600,
        ]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(false);
        $this->powerDnsClient->method('createZone')->willReturnCallback(function (array $payload) use (&$captured): array {
            $captured = $payload;

            return ['id' => 1];
        });

        $this->service->syncZoneToPowerDns(1);

        $soa = $captured['rrsets'][0]['records'][0]['content'];
        $this->assertStringContainsString(' admin.example.com. ', $soa);
    }

    /** The cron job runs every few minutes: only the first failure in a row is news. */
    #[\PHPUnit\Framework\Attributes\TestWith(['pending', 1])]
    #[\PHPUnit\Framework\Attributes\TestWith(['failed', 0])]
    public function testAFailingSyncIsReportedOnce(string $statusBefore, int $notifications): void
    {
        $this->userDomainRepo->method('findById')->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master', 'sync_status' => $statusBefore,
        ]);
        $this->nsGroupRepo->method('findById')->willThrowException(new \RuntimeException('down'));
        $this->notificationService->expects($this->exactly($notifications))->method('notify');
        $this->notificationService->expects($this->exactly($notifications))->method('notifyAdmins');

        $this->assertFalse($this->service->syncZoneToPowerDns(1));
    }

    public function testSyncSendsCurrentSerialOnUpdateSoPowerDnsBumpsIt(): void
    {
        $captured = null;
        $this->userDomainRepo->expects($this->once())->method('findById')->with(1)->willReturn([
            'id' => 1, 'domain_name' => 'example.com', 'ns_group_id' => 5, 'user_id' => 7, 'type' => 'master',
        ]);
        $this->nsGroupRepo->expects($this->once())->method('findById')->with(5)->willReturn(['id' => 5, 'admin_email' => null, 'default_ttl' => 3600]);
        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturn([]);
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturn([]);
        $this->powerDnsClient->method('zoneExists')->willReturn(true);
        $this->powerDnsClient->method('getZone')->willReturn(['id' => 42, 'serial' => 2026061402]);
        $this->powerDnsClient->expects($this->never())->method('createZone');
        $this->powerDnsClient->expects($this->once())->method('updateRecords')
            ->willReturnCallback(function (string $zone, array $rrsets) use (&$captured): array {
                $captured = $rrsets;

                return [];
            });

        $this->service->syncZoneToPowerDns(1);

        // We send the zone's current serial back (PowerDNS then increments it),
        // never the constant 1 that pinned and rolled the serial backwards.
        $soa = $captured[0]['records'][0]['content'];
        $this->assertStringContainsString(' 2026061402 ', $soa);
        $this->assertStringNotContainsString(' 1 10800 ', $soa);
    }

    /**
     * Zone #1, `example.com`, owned by user #1 and active unless overridden.
     * findByIdForUpdate() returns the same row, so the locked re-read inside
     * changeNsGroup() sees the same NS group the unlocked load did.
     *
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $lockedOverrides what the locked re-read sees
     *        instead – how a concurrent move that landed in between is expressed
     */
    private function givenZone(array $overrides = [], array $lockedOverrides = []): void
    {
        $zone = array_merge([
            'id' => 1,
            'user_id' => 1,
            'domain_name' => 'example.com',
            'type' => 'master', 'sync_status' => 'synced',
            'status' => 'active',
            'ns_group_id' => 7,
            'ns_group_name' => 'RU',
            'master_ip' => null,
        ], $overrides);

        // A successful move reads the row twice (changeNsGroup, then the sync);
        // a move rejected before the transaction never takes the row lock.
        $this->userDomainRepo->expects($this->atLeastOnce())->method('findById')->with(1)->willReturn($zone);
        $this->userDomainRepo->expects($this->atMost(1))->method('findByIdForUpdate')->with(1)->willReturn(array_merge($zone, $lockedOverrides));
    }

    /**
     * The `users` row changeNsGroup()/getAvailableNsGroupsForZone() hydrate the
     * zone's owner from. At most once: a suspended zone is rejected before the
     * owner is read.
     */
    private function givenOwner(int $id, ?int $userGroupId): void
    {
        $this->userRepo->expects($this->atMost(1))->method('findById')->with($id)->willReturn([
            'id' => $id,
            'uuid' => 'owner-uuid',
            'email' => 'owner@example.com',
            'password' => 'hashed',
            'name' => 'Owner',
            'role' => 'user',
            'status' => 'active',
            'user_group_id' => $userGroupId,
        ]);
    }

    /**
     * The NS groups available to a user group, plus their `findById()` rows.
     * The availability lookup runs at most once, and not at all for a zone
     * rejected on its status.
     *
     * @param list<array{id: int, name: string}> $groups
     */
    private function givenGroups(array $groups, int $userGroupId): void
    {
        $this->nsGroupRepo->expects($this->atMost(1))->method('findAvailableForUserGroup')->with($userGroupId)->willReturn($groups);
        $this->nsGroupRepo->method('findActive')->willReturn($groups);
        $this->nsGroupRepo->method('findById')->willReturnCallback(
            function (int $id) use ($groups): ?array {
                foreach ($groups as $group) {
                    if ($group['id'] === $id) {
                        return $group + ['admin_email' => null, 'default_ttl' => 3600, 'master_server_ip' => '203.0.113.1'];
                    }
                }

                return null;
            }
        );
    }

    /**
     * Member servers per group id, as `ns_servers` rows keyed by server id –
     * which is what makes two groups' effective NS hostnames equal or different,
     * and therefore whether the drain is immediate or deferred.
     *
     * @param array<int, list<int>> $serverIdsByGroup
     */
    private function givenGroupServers(array $serverIdsByGroup): void
    {
        $rowFor = static fn (int $serverId): array => [
            'id' => $serverId,
            'hostname' => 'ns' . $serverId . '.example.com',
            'is_master' => 0,
            'api_url' => 'http://ns' . $serverId,
            'api_key' => 'k',
        ];

        $this->nsGroupServerRepo->method('findServersByGroupId')->willReturnCallback(
            static fn (int $groupId): array => array_map($rowFor, $serverIdsByGroup[$groupId] ?? [])
        );
        $this->nsGroupServerRepo->method('findSlaveServersByGroupId')->willReturnCallback(
            static fn (int $groupId): array => array_map($rowFor, $serverIdsByGroup[$groupId] ?? [])
        );
        $this->nsGroupServerRepo->method('findServerIdsByGroupId')->willReturnCallback(
            static fn (int $groupId): array => $serverIdsByGroup[$groupId] ?? []
        );
        $this->nsGroupServerRepo->method('findMasterServerByGroupId')->willReturn(null);

        // The real hostname resolution: no aliases in these tests, so the
        // effective hostnames are the member servers' own, which is what makes
        // two groups sharing a member compare equal.
        $this->nsAliasService->method('getEffectiveNsHostnames')->willReturnCallback(
            static fn (int $userId, int $groupId, array $servers): array => array_map(
                static fn (array $server): string => rtrim((string) $server['hostname'], '.') . '.',
                $servers
            )
        );

        $this->nsServerService->method('createClientForServer')->willReturn($this->createMock(PowerDnsClient::class));
    }

    /**
     * A user double. The default has no user group, so NS-group resolution
     * falls through to findActive() – which is what the tests stubbing only
     * `findActive` rely on.
     */
    private function createUser(int $id, string $role = 'user', ?int $userGroupId = null): User
    {
        return User::fromArray([
            'id' => $id,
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
