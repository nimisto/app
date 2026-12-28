<?php

declare(strict_types=1);

namespace App\Tests\Unit\Exception;

use App\Exception\QuotaExceededException;
use PHPUnit\Framework\TestCase;

class QuotaExceededExceptionTest extends TestCase
{
    public function testConstructorAndGetters(): void
    {
        $exception = new QuotaExceededException('domains', 10);

        $this->assertSame('domains', $exception->getResource());
        $this->assertSame(10, $exception->getLimit());
        $this->assertStringContainsString('domains', $exception->getMessage());
        $this->assertStringContainsString('10', $exception->getMessage());
    }

    public function testWithPreviousException(): void
    {
        $previous = new \RuntimeException('Previous');
        $exception = new QuotaExceededException('records', 100, $previous);

        $this->assertSame($previous, $exception->getPrevious());
        $this->assertSame('records', $exception->getResource());
        $this->assertSame(100, $exception->getLimit());
    }

    public function testIsRuntimeException(): void
    {
        $exception = new QuotaExceededException('domains', 5);

        $this->assertInstanceOf(\RuntimeException::class, $exception);
    }
}
