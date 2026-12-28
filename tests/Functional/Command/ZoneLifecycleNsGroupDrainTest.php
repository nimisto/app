<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Command\ZoneLifecycleCommand;
use App\Repository\NsGroupServerRepository;
use App\Repository\UserDomainRepository;
use App\Repository\UserRepository;
use App\Repository\ZoneNsGroupMigrationRepository;
use App\Service\EmailService;
use App\Service\NotificationService;
use App\Service\NsServerService;
use App\Service\SettingsService;
use App\Service\ZoneService;
use App\Tests\Functional\FunctionalTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The NS-group drain closes a tracking row only when the removal cleared every
 * server it asked about – and the proof has to reach the database, because
 * "stays open" means exactly "`drained_at` is still NULL, so `findDue()` returns
 * it again tomorrow", and that predicate lives in SQL where a mocked repository
 * would answer whatever it is told.
 *
 * The dev stack has one PowerDNS (the panel master, which is never drained), so
 * a genuinely half-failed drain cannot be staged against real nameservers. What
 * is stubbed here is therefore exactly one thing – the per-server outcome the
 * removal primitive reports – while the tracking row, the `drain_after <= :now
 * AND drained_at IS NULL` selection and the command's own decision are real.
 *
 * The first two lifecycle steps are stubbed to "nothing to do": the test
 * database is shared with every other functional test, and a real run would mark
 * and purge whatever suspended zones their fixtures hold at that moment.
 */
class ZoneLifecycleNsGroupDrainTest extends FunctionalTestCase
{
    private const OLD_GROUP_ID = 424242;
    private const NEW_GROUP_ID = 424243;

    private ZoneNsGroupMigrationRepository $repository;
    private int $zoneId;
    private string $domainName;

    /** How many servers the stubbed removal primitive reports it could not reach. */
    private int $failedServers = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = static::getContainer()->get(ZoneNsGroupMigrationRepository::class);

        $user = $this->createTestUser('func-zng-drain@test.local');
        $this->domainName = 'zngdrain-' . self::testToken() . '.test';
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$user->getId(), $this->domainName, $this->nsGroupId(), 'active']
        );
        $this->zoneId = (int) $this->db->lastInsertId();
    }

    public function testAPartiallyFailedDrainKeepsTheRowDueOnTheNextRun(): void
    {
        $migrationId = $this->repository->open(
            $this->zoneId,
            self::OLD_GROUP_ID,
            self::NEW_GROUP_ID,
            '2020-01-01 00:00:00'
        );

        // Night one: one of the old group's nameservers is down.
        $this->failedServers = 1;
        $display = $this->runNightlyCron();

        $this->assertContains($migrationId, $this->myDueIds(), 'the row must still be due after an incomplete drain');
        $this->assertNull($this->drainedAt($migrationId), 'drained_at must stay NULL while a copy is still out there');
        $this->assertSame([self::OLD_GROUP_ID], $this->repository->findOpenGroupIdsByZone($this->zoneId));
        $this->assertStringContainsString('Left open (a nameserver could not be reached): 1.', $display);

        // Night two: the nameserver is back, so the same row drains and closes.
        $this->failedServers = 0;
        $display = $this->runNightlyCron();

        $this->assertNotContains($migrationId, $this->myDueIds(), 'a completed drain must retire the row');
        $this->assertNotNull($this->drainedAt($migrationId));
        $this->assertSame([], $this->repository->findOpenGroupIdsByZone($this->zoneId));
        $this->assertStringContainsString('Drained 1 NS group migration(s).', $display);
    }

    /**
     * One nightly run, in its own command instance: the real cron is a fresh
     * process each night, and LockableTrait holds its lock for the lifetime of
     * the instance, so reusing one would make the second run a no-op.
     *
     * @return string the console output
     */
    private function runNightlyCron(): string
    {
        $tester = new CommandTester($this->buildCommand());
        $tester->execute([]);
        $display = $tester->getDisplay();

        // Dropping the last reference releases the command's lock.
        unset($tester);
        gc_collect_cycles();

        return $display;
    }

    /**
     * The command with the two suspension steps neutralised and the removal
     * primitive stubbed; the tracking repository is the real one.
     */
    private function buildCommand(): ZoneLifecycleCommand
    {
        $userDomainRepository = $this->createMock(UserDomainRepository::class);
        $userDomainRepository->method('findByStatus')->willReturn([]);

        $settings = $this->createMock(SettingsService::class);
        $settings->method('get')->willReturn('7');

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $nsServerService = $this->createMock(NsServerService::class);
        $nsServerService->method('removeZoneFromGroupServers')->willReturnCallback(
            /** @return array{removed: int, failed: int} */
            function (string $pdnsName): array {
                // Never report success for another test's row: the test
                // database is shared, and closing a row that is not ours would
                // be a side effect, not an assertion.
                if ($pdnsName !== $this->domainName . '.') {
                    return ['removed' => 0, 'failed' => 1];
                }

                return ['removed' => 1, 'failed' => $this->failedServers];
            }
        );

        $nsGroupServerRepository = $this->createMock(NsGroupServerRepository::class);
        $nsGroupServerRepository->method('findServerIdsByGroupId')->willReturn([]);

        return new ZoneLifecycleCommand(
            $userDomainRepository,
            $this->createMock(UserRepository::class),
            $this->createMock(ZoneService::class),
            $settings,
            $this->createMock(NotificationService::class),
            $this->createMock(EmailService::class),
            $translator,
            new NullLogger(),
            new MockClock(),
            $this->repository,
            $nsServerService,
            $nsGroupServerRepository,
        );
    }

    /**
     * The ids of this test's own due rows – the suite shares the development
     * database, so a global assertion would be answering for other processes.
     *
     * @return list<int>
     */
    private function myDueIds(): array
    {
        $due = array_filter(
            $this->repository->findDue((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')),
            fn (array $row): bool => $row['user_domain_id'] === $this->zoneId
        );

        return array_values(array_map(static fn (array $row): int => $row['id'], $due));
    }

    private function drainedAt(int $migrationId): ?string
    {
        $value = $this->db->fetchOne('SELECT drained_at FROM zone_ns_group_migrations WHERE id = ?', [$migrationId]);

        return $value === false || $value === null ? null : (string) $value;
    }

    protected function tearDown(): void
    {
        // The FK cascades the tracking rows away with the zone; the zone rows
        // themselves go with this process's users.
        $this->deleteTestRows('user_domains');

        parent::tearDown();
    }
}
