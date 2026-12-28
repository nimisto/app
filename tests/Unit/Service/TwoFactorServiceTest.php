<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\RecoveryCodeRepository;
use App\Repository\UserRepository;
use App\Service\AuditLogService;
use App\Service\CredentialEncryptionService;
use App\Service\NotificationService;
use App\Service\TwoFactorService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;

class TwoFactorServiceTest extends TestCase
{
    private UserRepository&MockObject $userRepo;
    private RecoveryCodeRepository&MockObject $recoveryCodeRepo;
    private AuditLogService&MockObject $auditLogService;
    private TwoFactorService $service;

    protected function setUp(): void
    {
        $this->userRepo = $this->createMock(UserRepository::class);
        $this->recoveryCodeRepo = $this->createMock(RecoveryCodeRepository::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $encryption = $this->createMock(CredentialEncryptionService::class);
        $encryption->method('encrypt')->willReturn('enc:secret');

        $this->service = new TwoFactorService(
            $this->userRepo,
            $this->recoveryCodeRepo,
            $this->auditLogService,
            $this->createMock(NotificationService::class),
            $translator,
            new NullLogger(),
            $encryption,
        );
    }

    // --- generateSecret ---

    public function testGenerateSecretReturns32Base32Chars(): void
    {
        $secret = $this->service->generateSecret();

        $this->assertSame(32, strlen($secret));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]+$/', $secret);
    }

    public function testGenerateSecretIsUnique(): void
    {
        $s1 = $this->service->generateSecret();
        $s2 = $this->service->generateSecret();

        $this->assertNotSame($s1, $s2);
    }

    // --- getQrCodeUri ---

    public function testGetQrCodeUriContainsOtpAuth(): void
    {
        $secret = $this->service->generateSecret();
        $uri = $this->service->getQrCodeUri($secret, 'user@test.com');

        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('Nimisto', $uri);
        $this->assertStringContainsString('user%40test.com', $uri);
    }

    // --- verifyCode ---

    public function testVerifyCodeWithValidCode(): void
    {
        $secret = $this->service->generateSecret();
        $totp = \OTPHP\TOTP::createFromSecret($secret);
        $validCode = $totp->now();

        $this->assertTrue($this->service->verifyCode($secret, $validCode));
    }

    public function testVerifyCodeWithInvalidCode(): void
    {
        $secret = $this->service->generateSecret();

        $this->assertFalse($this->service->verifyCode($secret, '000000'));
    }

    // --- enable ---

    public function testEnableReturnsRecoveryCodes(): void
    {
        $secret = $this->service->generateSecret();

        // The secret must be stored encrypted, never as plaintext.
        $this->userRepo->expects($this->once())->method('update')
            ->with(1, $this->callback(fn(array $d) =>
                $d['two_factor_enabled'] === 1
                && $d['two_factor_secret'] === 'enc:secret'
                && $d['two_factor_secret'] !== $secret
            ));

        $codes = $this->service->enable(1, $secret);

        $this->assertCount(8, $codes);
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]+-[a-f0-9]+$/', $code);
        }
    }

    // --- disable ---

    public function testDisableClearsSecretAndDeletesCodes(): void
    {
        $this->userRepo->expects($this->once())->method('update')
            ->with(1, $this->callback(fn(array $d) =>
                $d['two_factor_enabled'] === 0 && $d['two_factor_secret'] === null
            ));

        $this->recoveryCodeRepo->expects($this->once())->method('deleteByUserId')->with(1);

        $this->service->disable(1);
    }

    // --- generateRecoveryCodes ---

    public function testGenerateRecoveryCodesReturns8Codes(): void
    {
        $this->recoveryCodeRepo->expects($this->once())->method('deleteByUserId')->with(1);
        $this->recoveryCodeRepo->expects($this->exactly(8))->method('create');

        $codes = $this->service->generateRecoveryCodes(1);

        $this->assertCount(8, $codes);
    }

    public function testGenerateRecoveryCodesLogsAuditWhenFlagged(): void
    {
        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('two_factor.recovery_codes_generated', 'user', $this->anything(), null, 1);

        $this->service->generateRecoveryCodes(1, true);
    }

    // --- verifyRecoveryCode ---

    public function testVerifyRecoveryCodeReturnsFalseForInvalidCode(): void
    {
        $this->recoveryCodeRepo->method('findUnusedByUserIdAndHash')->willReturn(null);

        $this->assertFalse($this->service->verifyRecoveryCode(1, 'invalid-code'));
    }

    // --- getRemainingRecoveryCodeCount ---

    public function testGetRemainingRecoveryCodeCount(): void
    {
        $this->recoveryCodeRepo->expects($this->once())->method('countUnused')->with(1)->willReturn(6);

        $this->assertSame(6, $this->service->getRemainingRecoveryCodeCount(1));
    }

    // --- verifyCodeWithReplayGuard ---

    public function testReplayGuardAcceptsThenRejectsSameStep(): void
    {
        $secret = $this->service->generateSecret();
        $totp = \OTPHP\TOTP::createFromSecret($secret);
        $code = $totp->now();
        $step = intdiv(time(), $totp->getPeriod());

        // First use returns the matched step.
        $this->assertSame($step, $this->service->verifyCodeWithReplayGuard($secret, $code, null));
        // Replaying a code whose step was already used is rejected.
        $this->assertNull($this->service->verifyCodeWithReplayGuard($secret, $code, $step));
    }

    public function testReplayGuardRejectsInvalidCode(): void
    {
        $secret = $this->service->generateSecret();

        $this->assertNull($this->service->verifyCodeWithReplayGuard($secret, '000000', null));
    }
}
