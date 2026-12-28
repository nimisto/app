<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\PasswordPolicyService;
use App\Service\SettingsService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class PasswordPolicyServiceTest extends TestCase
{
    public function testCompromisedWhenValidatorReportsViolation(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn(
            new ConstraintViolationList([$this->createMock(ConstraintViolationInterface::class)])
        );

        $this->assertTrue($this->policy($validator)->isCompromised('breached'));
    }

    public function testNotCompromisedWhenNoViolations(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList([]));

        $this->assertFalse($this->policy($validator)->isCompromised('unique-passphrase'));
    }

    public function testFailsOpenWhenValidatorThrows(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willThrowException(new \RuntimeException('HIBP unreachable'));

        // Must not block the password change when the breach service is down.
        $this->assertFalse($this->policy($validator)->isCompromised('anything'));
    }

    public function testNothingIsSentWhenTheCheckIsOff(): void
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())->method('validate');

        $this->assertFalse($this->policy($validator, enabled: false)->isCompromised('breached'));
    }

    private function policy(ValidatorInterface $validator, bool $enabled = true): PasswordPolicyService
    {
        $settings = $this->createMock(SettingsService::class);
        $settings->method('getBool')->willReturn($enabled);

        return new PasswordPolicyService($validator, $settings);
    }
}
