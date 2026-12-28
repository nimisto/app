<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Validator\ValidCaaTag;
use App\Validator\ValidCaaTagValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

class ValidCaaTagValidatorTest extends TestCase
{
    private ValidCaaTagValidator $validator;
    private ExecutionContextInterface $context;

    protected function setUp(): void
    {
        $this->validator = new ValidCaaTagValidator();
        $this->context = $this->createMock(ExecutionContextInterface::class);
    }

    #[DataProvider('validTags')]
    public function testValidTags(string $tag): void
    {
        $this->context->expects($this->never())->method('buildViolation');
        $this->validator->validateInContext($tag, new ValidCaaTag(), $this->context);
    }

    #[DataProvider('invalidTags')]
    public function testInvalidTags(string $tag): void
    {
        $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
        $builder->expects($this->once())->method('addViolation');
        $this->context->expects($this->once())->method('buildViolation')->willReturn($builder);

        $this->validator->validateInContext($tag, new ValidCaaTag(), $this->context);
    }

    public function testNullSkipsValidation(): void
    {
        $this->context->expects($this->never())->method('buildViolation');
        $this->validator->validateInContext(null, new ValidCaaTag(), $this->context);
    }

    public static function validTags(): array
    {
        return [
            ['issue'],
            ['issuewild'],
            ['iodef'],
        ];
    }

    public static function invalidTags(): array
    {
        return [
            ['invalid'],
            ['ISSUE'],
            ['issueWild'],
            ['other'],
        ];
    }
}
