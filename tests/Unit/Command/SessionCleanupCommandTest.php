<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\SessionCleanupCommand;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

class SessionCleanupCommandTest extends TestCase
{
    private Connection&MockObject $connection;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $command = new SessionCleanupCommand($this->connection, new NullLogger());
        $this->tester = new CommandTester($command);
    }

    public function testDeletesExpiredSessions(): void
    {
        $this->connection->expects($this->once())->method('executeStatement')
            ->willReturn(5);

        $this->tester->execute([]);

        $this->assertSame(0, $this->tester->getStatusCode());
        $this->assertStringContainsString('5', $this->tester->getDisplay());
    }

    public function testReportsZeroDeletedSessions(): void
    {
        $this->connection->method('executeStatement')->willReturn(0);

        $this->tester->execute([]);

        $this->assertSame(0, $this->tester->getStatusCode());
        $this->assertStringContainsString('0', $this->tester->getDisplay());
    }
}
