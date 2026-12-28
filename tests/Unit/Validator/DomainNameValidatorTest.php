<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Validator\DomainName;
use App\Validator\DomainNameValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

class DomainNameValidatorTest extends TestCase
{
    private DomainNameValidator $validator;
    private ExecutionContextInterface $context;

    protected function setUp(): void
    {
        $this->validator = new DomainNameValidator();
        $this->context = $this->createMock(ExecutionContextInterface::class);
    }

    #[DataProvider('validDomainNames')]
    public function testValidDomainNames(string $domain): void
    {
        $this->context->expects($this->never())->method('buildViolation');

        $this->validator->validateInContext($domain, new DomainName(), $this->context);
    }

    #[DataProvider('invalidDomainNames')]
    public function testInvalidDomainNames(string $domain): void
    {
        $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
        $builder->expects($this->once())->method('addViolation');
        $this->context->expects($this->once())->method('buildViolation')->willReturn($builder);

        $this->validator->validateInContext($domain, new DomainName(), $this->context);
    }

    public function testNullValueSkipsValidation(): void
    {
        $this->context->expects($this->never())->method('buildViolation');

        $this->validator->validateInContext(null, new DomainName(), $this->context);
    }

    public function testEmptyStringSkipsValidation(): void
    {
        $this->context->expects($this->never())->method('buildViolation');

        $this->validator->validateInContext('', new DomainName(), $this->context);
    }

    public function testStaticIsValidMethod(): void
    {
        $this->assertTrue(DomainNameValidator::isValid('example.com'));
        $this->assertTrue(DomainNameValidator::isValid('sub.example.co.uk'));
        // Internationalized (national) domain names validate too.
        $this->assertTrue(DomainNameValidator::isValid('педсайт.рф'));
        $this->assertTrue(DomainNameValidator::isValid('пример.中国'));
        $this->assertFalse(DomainNameValidator::isValid(''));
        $this->assertFalse(DomainNameValidator::isValid('-example.com'));
    }

    public static function validDomainNames(): array
    {
        return [
            ['example.com'],
            ['sub.example.com'],
            ['deep.sub.example.com'],
            ['example.co.uk'],
            ['123.example.com'],
            ['test-domain.org'],
            ['EXAMPLE.COM'],
            // IDN: converted to ACE, then matched against the FQDN pattern.
            ['педсайт.рф'],
            ['пример.中国'],
            ['почта.педсайт.рф'],
        ];
    }

    public static function invalidDomainNames(): array
    {
        return [
            ['-example.com'],
            ['example-.com'],
            ['example.c'],
            ['example'],
            ['.example.com'],
            ['example..com'],
            ['exa mple.com'],
        ];
    }
}
