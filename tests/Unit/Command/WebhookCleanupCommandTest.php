<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\WebhookCleanupCommand;
use App\Repository\WebhookDeliveryRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class WebhookCleanupCommandTest extends TestCase
{
    private WebhookDeliveryRepository&MockObject $repository;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(WebhookDeliveryRepository::class);
        $command = new WebhookCleanupCommand($this->repository, new NullLogger());
        $this->tester = new CommandTester($command);
    }

    public function testDeletesOldRecordsWithDefaultDays(): void
    {
        $this->repository->expects($this->once())->method('deleteOlderThan')
            ->willReturn(15);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('15', $this->tester->getDisplay());
    }

    public function testDeletesWithCustomDays(): void
    {
        $this->repository->expects($this->once())->method('deleteOlderThan')
            ->willReturn(5);

        $this->tester->execute(['--days' => '7']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }

    public function testClampsInvalidDaysToDefault(): void
    {
        $this->repository->expects($this->once())->method('deleteOlderThan')
            ->willReturn(0);

        $this->tester->execute(['--days' => '0']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }

    public function testNoOutputWhenZeroDeleted(): void
    {
        $this->repository->method('deleteOlderThan')->willReturn(0);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringNotContainsString('Deleted', $this->tester->getDisplay());
    }

    public function testReturnsFailureOnException(): void
    {
        $this->repository->method('deleteOlderThan')
            ->willThrowException(new \RuntimeException('DB error'));

        $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString('DB error', $this->tester->getDisplay());
    }
}
