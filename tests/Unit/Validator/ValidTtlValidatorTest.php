<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Validator\ValidTtl;
use App\Validator\ValidTtlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

class ValidTtlValidatorTest extends TestCase
{
    private ValidTtlValidator $validator;
    private ExecutionContextInterface $context;

    protected function setUp(): void
    {
        $this->validator = new ValidTtlValidator();
        $this->context = $this->createMock(ExecutionContextInterface::class);
    }

    #[DataProvider('validTtlValues')]
    public function testValidTtlValues(mixed $ttl): void
    {
        $this->context->expects($this->never())->method('buildViolation');
        $this->validator->validateInContext($ttl, new ValidTtl(), $this->context);
    }

    #[DataProvider('invalidTtlValues')]
    public function testInvalidTtlValues(mixed $ttl): void
    {
        $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
        $builder->expects($this->once())->method('addViolation');
        $this->context->expects($this->once())->method('buildViolation')->willReturn($builder);

        $this->validator->validateInContext($ttl, new ValidTtl(), $this->context);
    }

    public function testNullSkipsValidation(): void
    {
        $this->context->expects($this->never())->method('buildViolation');
        $this->validator->validateInContext(null, new ValidTtl(), $this->context);
    }

    public static function validTtlValues(): array
    {
        return [
            [0],
            [1],
            [3600],
            [86400],
            [2147483647],
        ];
    }

    public static function invalidTtlValues(): array
    {
        return [
            [-1],
            [2147483648],
        ];
    }
}
