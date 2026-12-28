<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\ZoneLifecycleCommand;
use App\Repository\NsGroupServerRepository;
use App\Repository\UserDomainRepository;
use App\Repository\ZoneNsGroupMigrationRepository;
use App\Service\NotificationService;
use App\Service\NsServerService;
use App\Service\SettingsService;
use App\Service\ZoneService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\Translation\TranslatorInterface;

class ZoneLifecycleCommandTest extends TestCase
{
    private UserDomainRepository&MockObject $userDomainRepo;
    private ZoneService&MockObject $zoneService;
    private SettingsService&MockObject $settingsService;
    private NotificationService&MockObject $notificationService;
    private ZoneNsGroupMigrationRepository&MockObject $migrationRepo;
    private NsServerService&MockObject $nsServerService;
    private NsGroupServerRepository&MockObject $nsGroupServerRepo;
    private MockClock $clock;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->userDomainRepo = $this->createMock(UserDomainRepository::class);
        $this->zoneService = $this->createMock(ZoneService::class);
        $this->settingsService = $this->createMock(SettingsService::class);
        $this->notificationService = $this->createMock(NotificationService::class);
        $this->migrationRepo = $this->createMock(ZoneNsGroupMigrationRepository::class);
        $this->nsServerService = $this->createMock(NsServerService::class);
        $this->nsGroupServerRepo = $this->createMock(NsGroupServerRepository::class);
        $this->clock = new MockClock();

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $command = new ZoneLifecycleCommand(
            $this->userDomainRepo,
            $this->createMock(\App\Repository\UserRepository::class),
            $this->zoneService,
            $this->settingsService,
            $this->notificationService,
            $this->createMock(\App\Service\EmailService::class),
            $translator,
            new NullLogger(),
            $this->clock,
            $this->migrationRepo,
            $this->nsServerService,
            $this->nsGroupServerRepo,
        );
        $this->tester = new CommandTester($command);
    }

    /**
     * The blanket `settingsService->get()` stub every test here uses answers the
     * two retention windows. Step 3 reads no setting at all - the NS-group drain
     * grace period is a ZoneService constant - so the blanket stub is harmless
     * for it rather than accidentally load-bearing.
     */
    private function givenRetentionWindows(string $days): void
    {
        $this->settingsService->method('get')->willReturn($days);
        $this->userDomainRepo->method('findByStatus')->willReturn([]);
    }

    public function testNothingToProcessReturnsSuccess(): void
    {
        $this->settingsService->method('get')->willReturn('7');
        $this->userDomainRepo->method('findByStatus')->willReturn([]);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('0 marked for deletion', $this->tester->getDisplay());
    }

    public function testMarksSuspendedZonesForDeletion(): void
    {
        $this->settingsService->method('get')->willReturn('7');
        $this->userDomainRepo->method('findByStatus')
            ->willReturnCallback(fn(string $status) => match ($status) {
                'suspended' => [
                    ['id' => 1, 'domain_name' => 'old.com'],
                    ['id' => 2, 'domain_name' => 'expired.com'],
                ],
                'pending_delete' => [],
            });

        $this->zoneService->expects($this->once())->method('markZonesForDeletion')
            ->with([1, 2])
            ->willReturn(2);

        $this->notificationService->expects($this->exactly(2))->method('notifyAdmins');

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('2 marked for deletion', $this->tester->getDisplay());
    }

    public function testPurgesPendingDeleteZones(): void
    {
        $this->settingsService->method('get')->willReturn('0');
        $this->userDomainRepo->method('findByStatus')
            ->willReturnCallback(fn(string $status) => match ($status) {
                'suspended' => [],
                'pending_delete' => [['id' => 3, 'domain_name' => 'purge.com']],
            });

        $this->zoneService->expects($this->once())->method('purgeZones')
            ->with([3])
            ->willReturn(1);

        $this->tester->execute([]);

        $this->assertStringContainsString('1 purged', $this->tester->getDisplay());
    }

    public function testDryRunDoesNotModifyData(): void
    {
        $this->settingsService->method('get')->willReturn('7');
        $this->userDomainRepo->method('findByStatus')
            ->willReturnCallback(fn(string $status) => match ($status) {
                'suspended' => [['id' => 1, 'domain_name' => 'test.com']],
                'pending_delete' => [['id' => 2, 'domain_name' => 'old.com']],
            });

        $this->zoneService->expects($this->never())->method('markZonesForDeletion');
        $this->zoneService->expects($this->never())->method('purgeZones');
        $this->notificationService->expects($this->never())->method('notifyAdmins');

        $this->tester->execute(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('dry-run', $this->tester->getDisplay());
        $this->assertStringContainsString('test.com', $this->tester->getDisplay());
        $this->assertStringContainsString('old.com', $this->tester->getDisplay());
    }

    // --- Step 3: the deferred NS-group drain ---

    public function testDrainsDueNsGroupMigrations(): void
    {
        $this->givenRetentionWindows('7');

        $this->migrationRepo->method('findDue')->willReturn([
            [
                'id' => 11,
                'user_domain_id' => 1,
                'domain_name' => 'moved.com',
                'old_ns_group_id' => 3,
                'new_ns_group_id' => 5,
            ],
        ]);
        // The new group's members are excluded: two groups may share a server,
        // and that server still has to answer for the zone.
        $this->nsGroupServerRepo->expects($this->once())->method('findServerIdsByGroupId')->with(5)->willReturn([10]);

        $this->nsServerService->expects($this->once())->method('removeZoneFromGroupServers')
            ->with('moved.com.', 3, [10])
            ->willReturn(['removed' => 1, 'failed' => 0]);
        $this->migrationRepo->expects($this->once())->method('markDrained')->with(11, $this->anything());

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('Drained 1 NS group migration(s).', $this->tester->getDisplay());
        $this->assertStringNotContainsString('Left open', $this->tester->getDisplay());
    }

    /**
     * The defect this test exists for: the drain primitive is non-fatal per
     * server, so a nameserver that is down during the nightly run is logged and
     * skipped and the call returns normally. Stamping `drained_at` anyway
     * retired the row while that server kept answering authoritatively for a
     * zone that no longer lists it – and once the row is gone, nothing brings
     * anyone back to it. The row must stay open (`drained_at` NULL is what puts
     * it back in findDue()) until every server it asked about is clear.
     */
    public function testAPartiallyFailedDrainLeavesTheMigrationOpen(): void
    {
        $this->givenRetentionWindows('7');

        $this->migrationRepo->method('findDue')->willReturn([
            [
                'id' => 11,
                'user_domain_id' => 1,
                'domain_name' => 'moved.com',
                'old_ns_group_id' => 3,
                'new_ns_group_id' => 5,
            ],
        ]);
        $this->nsGroupServerRepo->expects($this->once())->method('findServerIdsByGroupId')->with(5)->willReturn([10]);

        // One of the old group's two servers was unreachable: the copy is gone
        // from one and still live on the other.
        $this->nsServerService->expects($this->once())->method('removeZoneFromGroupServers')
            ->with('moved.com.', 3, [10])
            ->willReturn(['removed' => 1, 'failed' => 1]);

        $this->migrationRepo->expects($this->never())->method('markDrained');

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('Drained 0 NS group migration(s).', $this->tester->getDisplay());
        $this->assertStringContainsString('Left open (a nameserver could not be reached): 1.', $this->tester->getDisplay());
        $this->assertStringContainsString('1 still open', $this->tester->getDisplay());
    }

    public function testDoesNotDrainAMigrationBeforeItsDrainAfter(): void
    {
        $this->givenRetentionWindows('7');

        // findDue() is asked for rows due at "now", and the repository's
        // drain_after <= :now predicate is what keeps a future one out. The
        // command must pass the clock's now, not a wider bound of its own.
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->migrationRepo->expects($this->once())->method('findDue')
            ->with($now, 200)
            ->willReturn([]);

        $this->nsServerService->expects($this->never())->method('removeZoneFromGroupServers');
        $this->migrationRepo->expects($this->never())->method('markDrained');

        $this->tester->execute([]);

        $this->assertStringContainsString('Drained 0 NS group migration(s).', $this->tester->getDisplay());
    }

    public function testDryRunDoesNotDrain(): void
    {
        $this->givenRetentionWindows('7');

        $this->migrationRepo->method('findDue')->willReturn([
            [
                'id' => 11,
                'user_domain_id' => 1,
                'domain_name' => 'moved.com',
                'old_ns_group_id' => 3,
                'new_ns_group_id' => 5,
            ],
        ]);

        $this->nsServerService->expects($this->never())->method('removeZoneFromGroupServers');
        $this->migrationRepo->expects($this->never())->method('markDrained');

        $this->tester->execute(['--dry-run' => true]);

        $this->assertStringContainsString('[dry-run] Would drain: moved.com', $this->tester->getDisplay());
    }

    public function testAFailingDrainDoesNotStallTheRest(): void
    {
        $this->givenRetentionWindows('7');

        $this->migrationRepo->method('findDue')->willReturn([
            ['id' => 11, 'user_domain_id' => 1, 'domain_name' => 'dead.com', 'old_ns_group_id' => 3, 'new_ns_group_id' => 5],
            ['id' => 12, 'user_domain_id' => 2, 'domain_name' => 'ok.com', 'old_ns_group_id' => 3, 'new_ns_group_id' => 5],
        ]);
        $this->nsGroupServerRepo->method('findServerIdsByGroupId')->willReturn([]);

        $this->nsServerService->method('removeZoneFromGroupServers')->willReturnCallback(
            /** @return array{removed: int, failed: int} */
            static function (string $pdnsName): array {
                if ($pdnsName === 'dead.com.') {
                    throw new \RuntimeException('nameserver unreachable');
                }

                return ['removed' => 1, 'failed' => 0];
            }
        );

        // Only the row that actually drained is closed; the other stays open for
        // the next nightly run.
        $this->migrationRepo->expects($this->once())->method('markDrained')->with(12, $this->anything());

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('Drained 1 NS group migration(s).', $this->tester->getDisplay());
    }
}
