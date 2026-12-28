<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\DnsSyncCommand;
use App\Service\ZoneService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class DnsSyncCommandTest extends TestCase
{
    private ZoneService&MockObject $zoneService;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->zoneService = $this->createMock(ZoneService::class);
        $command = new DnsSyncCommand($this->zoneService, new NullLogger());
        $this->tester = new CommandTester($command);
    }

    // --- Single zone sync ---

    public function testSyncSingleZoneSuccess(): void
    {
        $this->zoneService->expects($this->once())->method('getZoneById')->with(5)->willReturn([
            'id' => 5, 'domain_name' => 'example.com',
        ]);
        $this->zoneService->expects($this->once())->method('syncZoneToPowerDns')->with(5)->willReturn(true);

        $this->tester->execute(['--zone' => '5']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('example.com', $this->tester->getDisplay());
    }

    public function testSyncSingleZoneNotFound(): void
    {
        $this->zoneService->method('getZoneById')->willReturn(null);

        $this->tester->execute(['--zone' => '999']);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
    }

    public function testSyncSingleZoneFailure(): void
    {
        $this->zoneService->method('getZoneById')->willReturn([
            'id' => 5, 'domain_name' => 'example.com',
        ]);
        $this->zoneService->method('syncZoneToPowerDns')->willReturn(false);

        $this->tester->execute(['--zone' => '5']);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
    }

    // --- Batch sync ---

    public function testBatchSyncNoPendingZones(): void
    {
        $this->zoneService->method('getZonesPendingSync')->willReturn([]);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('No zones pending', $this->tester->getDisplay());
    }

    public function testBatchSyncAllSuccess(): void
    {
        $this->zoneService->method('getZonesPendingSync')->willReturn([
            ['id' => 1, 'domain_name' => 'a.com'],
            ['id' => 2, 'domain_name' => 'b.com'],
        ]);
        $this->zoneService->method('syncZoneToPowerDns')->willReturn(true);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('Synced: 2', $this->tester->getDisplay());
    }

    public function testBatchSyncPartialFailure(): void
    {
        $this->zoneService->method('getZonesPendingSync')->willReturn([
            ['id' => 1, 'domain_name' => 'a.com'],
            ['id' => 2, 'domain_name' => 'b.com'],
        ]);
        $this->zoneService->method('syncZoneToPowerDns')
            ->willReturnOnConsecutiveCalls(true, false);

        $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString('Synced: 1', $this->tester->getDisplay());
        $this->assertStringContainsString('Failed: 1', $this->tester->getDisplay());
    }

    public function testBatchSyncUsesLimitOption(): void
    {
        $this->zoneService->expects($this->once())->method('getZonesPendingSync')
            ->with(10)
            ->willReturn([]);

        $this->tester->execute(['--limit' => '10']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }
}
