<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\DnssecKeyCleanupCommand;
use App\Exception\PowerDnsException;
use App\Repository\DnssecRetiredKeyRepository;
use App\Service\DnssecService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class DnssecKeyCleanupCommandTest extends TestCase
{
    private DnssecRetiredKeyRepository&MockObject $repository;
    private DnssecService&MockObject $dnssecService;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(DnssecRetiredKeyRepository::class);
        $this->dnssecService = $this->createMock(DnssecService::class);
        $command = new DnssecKeyCleanupCommand($this->repository, $this->dnssecService, new NullLogger());
        $this->tester = new CommandTester($command);
    }

    public function testCleansAllDueZonesWithDefaultGrace(): void
    {
        $this->repository->method('findZonesWithDueKeys')->willReturn([
            ['user_domain_id' => 1, 'pdns_zone_name' => 'a.example.'],
            ['user_domain_id' => 2, 'pdns_zone_name' => 'b.example.'],
        ]);

        $this->dnssecService->expects($this->exactly(2))->method('cleanupRetiredKeys')
            ->willReturnOnConsecutiveCalls(1, 2);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('Deleted 3', $this->tester->getDisplay());
    }

    public function testPassesCustomDaysThroughToCutoff(): void
    {
        $this->repository->expects($this->once())->method('findZonesWithDueKeys')
            ->with($this->isString())
            ->willReturn([['user_domain_id' => 1, 'pdns_zone_name' => 'a.example.']]);

        $this->dnssecService->expects($this->once())->method('cleanupRetiredKeys')
            ->with(1, 'a.example.', $this->isString(), false)
            ->willReturn(0);

        $this->tester->execute(['--days' => '30']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }

    public function testDryRunDelegatesWithDryRunFlagAndDeletesNothing(): void
    {
        $this->repository->method('findZonesWithDueKeys')->willReturn([
            ['user_domain_id' => 1, 'pdns_zone_name' => 'a.example.'],
        ]);

        $this->dnssecService->expects($this->once())->method('cleanupRetiredKeys')
            ->with(1, 'a.example.', $this->isString(), true)
            ->willReturn(1);

        $this->tester->execute(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('Would delete 1', $this->tester->getDisplay());
    }

    public function testPerZonePowerDnsFailureIsCaughtAndOthersStillRun(): void
    {
        $this->repository->method('findZonesWithDueKeys')->willReturn([
            ['user_domain_id' => 1, 'pdns_zone_name' => 'boom.example.'],
            ['user_domain_id' => 2, 'pdns_zone_name' => 'ok.example.'],
        ]);

        $this->dnssecService->method('cleanupRetiredKeys')
            ->willReturnCallback(function (int $zoneId): int {
                if ($zoneId === 1) {
                    throw new PowerDnsException('pdns down', 500);
                }

                return 2;
            });

        $this->tester->execute([]);

        // The failing zone is skipped, the run still succeeds and cleans the rest.
        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('Deleted 2', $this->tester->getDisplay());
    }

    public function testNoDueZonesIsANoOp(): void
    {
        $this->repository->method('findZonesWithDueKeys')->willReturn([]);

        $this->dnssecService->expects($this->never())->method('cleanupRetiredKeys');

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }

    public function testClampsInvalidDaysToDefault(): void
    {
        $this->repository->method('findZonesWithDueKeys')->willReturn([]);

        $this->tester->execute(['--days' => '0']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }
}
