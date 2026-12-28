<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Validator\Hostname;
use App\Validator\HostnameValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

class HostnameValidatorTest extends TestCase
{
    private HostnameValidator $validator;
    private ExecutionContextInterface $context;

    protected function setUp(): void
    {
        $this->validator = new HostnameValidator();
        $this->context = $this->createMock(ExecutionContextInterface::class);
    }

    #[DataProvider('validHostnames')]
    public function testValidHostnames(string $hostname): void
    {
        $this->context->expects($this->never())->method('buildViolation');

        $this->validator->validateInContext($hostname, new Hostname(), $this->context);
    }

    #[DataProvider('invalidHostnames')]
    public function testInvalidHostnames(string $hostname): void
    {
        $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
        $builder->expects($this->once())->method('addViolation');
        $this->context->expects($this->once())->method('buildViolation')->willReturn($builder);

        $this->validator->validateInContext($hostname, new Hostname(), $this->context);
    }

    public function testNullSkipsValidation(): void
    {
        $this->context->expects($this->never())->method('buildViolation');
        $this->validator->validateInContext(null, new Hostname(), $this->context);
    }

    public function testStaticIsValidMethod(): void
    {
        $this->assertTrue(HostnameValidator::isValid('example.com'));
        $this->assertTrue(HostnameValidator::isValid('example.com.'));
        // Internationalized (national) hostnames validate too.
        $this->assertTrue(HostnameValidator::isValid('почта.педсайт.рф'));
        $this->assertTrue(HostnameValidator::isValid('педсайт.рф.'));
        $this->assertFalse(HostnameValidator::isValid(''));
        $this->assertFalse(HostnameValidator::isValid('-invalid.com'));
    }

    public static function validHostnames(): array
    {
        return [
            ['example.com'],
            ['example.com.'],
            ['sub.example.com'],
            ['ns1'],
            ['a'],
            ['test-host.example.com.'],
            // IDN: converted to ACE (trailing dot preserved), then matched.
            ['почта.педсайт.рф'],
            ['педсайт.рф.'],
        ];
    }

    public static function invalidHostnames(): array
    {
        return [
            ['-example.com'],
            ['example-.com'],
            ['exa mple.com'],
        ];
    }
}
