<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\DnsNormalizeIdnCommand;
use App\Repository\UserDomainRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class DnsNormalizeIdnCommandTest extends TestCase
{
    private Connection&MockObject $connection;
    private UserDomainRepository&MockObject $userDomainRepo;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->userDomainRepo = $this->createMock(UserDomainRepository::class);
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new DnsNormalizeIdnCommand($this->userDomainRepo, $this->connection));
    }

    public function testDryRunListsButDoesNotWrite(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 7, 'domain_name' => 'педсайт.рф', 'sync_status' => 'failed'],
            ['id' => 8, 'domain_name' => 'example.com', 'sync_status' => 'synced'],
        ]);
        $this->userDomainRepo->method('existsGlobally')->willReturn(false);

        // Dry run must not issue any UPDATE.
        $this->connection->expects($this->never())->method('executeStatement');

        $tester = $this->tester();
        $tester->execute(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('педсайт.рф', $display);
        $this->assertStringContainsString('xn--80ahcs0aoj.xn--p1ai', $display);
        $this->assertStringContainsString('Would convert: 1', $display);
    }

    public function testRealRunConvertsAndRequeues(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 7, 'domain_name' => 'педсайт.рф', 'sync_status' => 'failed'],
        ]);
        $this->userDomainRepo->method('existsGlobally')->willReturn(false);

        $captured = null;
        $this->connection->expects($this->once())->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params) use (&$captured): int {
                $captured = ['sql' => $sql, 'params' => $params];

                return 1;
            });

        $tester = $this->tester();
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertNotNull($captured);
        $this->assertSame('xn--80ahcs0aoj.xn--p1ai', $captured['params']['ace']);
        $this->assertSame(7, $captured['params']['id']);
        $this->assertStringContainsString("sync_status = 'pending'", $captured['sql']);
        $this->assertStringContainsString('Converted: 1', $tester->getDisplay());
    }

    public function testIdempotentSecondRunReportsZero(): void
    {
        // After conversion the row is pure ASCII, so the scan returns no
        // non-ASCII rows on a second run.
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 7, 'domain_name' => 'xn--80ahcs0aoj.xn--p1ai', 'sync_status' => 'synced'],
        ]);
        $this->connection->expects($this->never())->method('executeStatement');

        $tester = $this->tester();
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('No non-ASCII zone names found', $tester->getDisplay());
    }

    public function testSkipsOnAceCollision(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 7, 'domain_name' => 'педсайт.рф', 'sync_status' => 'failed'],
        ]);
        // The ACE name is already taken by a different row.
        $this->userDomainRepo->method('existsGlobally')->willReturn(true);
        $this->connection->expects($this->never())->method('executeStatement');

        $tester = $this->tester();
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('already exists', $display);
        $this->assertStringContainsString('Converted: 0, Skipped: 1', $display);
    }
}
