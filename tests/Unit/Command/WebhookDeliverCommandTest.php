<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\WebhookDeliverCommand;
use App\Service\WebhookDeliveryService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class WebhookDeliverCommandTest extends TestCase
{
    private WebhookDeliveryService&MockObject $deliveryService;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->deliveryService = $this->createMock(WebhookDeliveryService::class);
        $command = new WebhookDeliverCommand($this->deliveryService, new NullLogger());
        $this->tester = new CommandTester($command);
    }

    public function testProcessesDeliveriesWithDefaultBatchSize(): void
    {
        $this->deliveryService->expects($this->once())->method('processDeliveryQueue')
            ->with(50)
            ->willReturn(['processed' => 10, 'delivered' => 8, 'failed' => 1, 'cancelled' => 1]);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('10', $this->tester->getDisplay());
    }

    public function testProcessesWithCustomBatchSize(): void
    {
        $this->deliveryService->expects($this->once())->method('processDeliveryQueue')
            ->with(100)
            ->willReturn(['processed' => 0, 'delivered' => 0, 'failed' => 0, 'cancelled' => 0]);

        $this->tester->execute(['--batch-size' => '100']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }

    public function testClampsInvalidBatchSizeToDefault(): void
    {
        $this->deliveryService->expects($this->once())->method('processDeliveryQueue')
            ->with(50) // clamped from 999
            ->willReturn(['processed' => 0, 'delivered' => 0, 'failed' => 0, 'cancelled' => 0]);

        $this->tester->execute(['--batch-size' => '999']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }

    public function testClampsZeroBatchSizeToDefault(): void
    {
        $this->deliveryService->expects($this->once())->method('processDeliveryQueue')
            ->with(50)
            ->willReturn(['processed' => 0, 'delivered' => 0, 'failed' => 0, 'cancelled' => 0]);

        $this->tester->execute(['--batch-size' => '0']);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
    }

    public function testNoOutputWhenZeroProcessed(): void
    {
        $this->deliveryService->method('processDeliveryQueue')
            ->willReturn(['processed' => 0, 'delivered' => 0, 'failed' => 0, 'cancelled' => 0]);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringNotContainsString('Processed', $this->tester->getDisplay());
    }

    public function testReturnsFailureOnException(): void
    {
        $this->deliveryService->method('processDeliveryQueue')
            ->willThrowException(new \RuntimeException('Connection failed'));

        $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString('Connection failed', $this->tester->getDisplay());
    }
}
