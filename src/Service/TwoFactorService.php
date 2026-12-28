<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\RecoveryCodeRepository;
use App\Repository\UserRepository;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use OTPHP\TOTP;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * TOTP two-factor authentication: secret generation and provisioning (QR/otpauth
 * URI), code verification with replay protection, enable/disable, and single-use
 * recovery codes. The TOTP secret is stored encrypted at rest via
 * {@see CredentialEncryptionService}; recovery codes are stored only as SHA-256
 * hashes and verified in constant time. The login-time verification step lives in
 * {@see \App\Controller\Auth\TwoFactorController}; enrolment and management UI live in
 * the Settings 2FA controller.
 *
 * @see RecoveryCodeRepository the `two_factor_recovery_codes` table
 * @see CredentialEncryptionService secret encryption at rest
 * @see \App\Controller\Auth\TwoFactorController login second-factor step
 */
class TwoFactorService
{
    private const RECOVERY_CODE_COUNT = 8;
    private const ISSUER = 'Nimisto';
    private const SESSION_KEY = 'two_factor_verified';

    public function __construct(
        private UserRepository $userRepository,
        private RecoveryCodeRepository $recoveryCodeRepository,
        private AuditLogService $auditLogService,
        private NotificationService $notificationService,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private CredentialEncryptionService $encryption,
    ) {
    }

    /**
     * The account whose second factor protects this login: the user, or the
     * administrator behind an impersonated user.
     */
    public static function accountToVerify(?TokenInterface $token): ?User
    {
        if ($token instanceof SwitchUserToken) {
            $token = $token->getOriginalToken();
        }
        $user = $token?->getUser();

        return $user instanceof User ? $user : null;
    }

    /** Forgets the proof, so that a new login has to give its own. */
    public static function forgetVerification(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
    }

    /**
     * Records in the session that this account has proved its second factor.
     * The account's id is stored, so another login in the same session does not
     * inherit the proof.
     */
    public static function markVerified(SessionInterface $session, int $userId): void
    {
        $session->set(self::SESSION_KEY, $userId);
    }

    /** Whether this account has proved its second factor in this session. */
    public static function isVerified(SessionInterface $session, int $userId): bool
    {
        return $session->get(self::SESSION_KEY) === $userId;
    }

    /**
     * Decrypt a stored TOTP secret; empty when it cannot be decrypted, for example
     * after `APP_SECRET` changed. No code matches an empty secret, a recovery code
     * or a reset by an administrator still works.
     */
    public function decryptSecret(string $stored): string
    {
        if ($stored === '') {
            return '';
        }

        try {
            return $this->encryption->decrypt($stored)['secret'] ?? '';
        } catch (\Throwable) {
            return '';
        }
    }

    /** Generate a fresh Base32-encoded 160-bit TOTP secret for enrolment. */
    public function generateSecret(): string
    {
        // Generate a 160-bit secret (32 Base32 characters) - standard for SHA-1 TOTP
        // OTPHP default is 512 bits which is too long, so we generate our own
        $bytes = random_bytes(20); // 160 bits

        return $this->base32Encode($bytes);
    }

    private function base32Encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $binary = '';

        foreach (str_split($data) as $char) {
            $binary .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $result = '';
        foreach (str_split($binary, 5) as $chunk) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $result .= $alphabet[bindec($chunk)];
        }

        return $result;
    }

    /** Build the `otpauth://` provisioning URI (issuer Nimisto, label = email) for an authenticator app. */
    public function getQrCodeUri(string $secret, string $email): string
    {
        $totp = TOTP::createFromSecret($secret);
        $totp->setLabel($email);
        $totp->setIssuer(self::ISSUER);

        return $totp->getProvisioningUri();
    }

    /**
     * Generate QR code as SVG markup for the TOTP provisioning URI.
     */
    public function generateQrCodeSvg(string $secret, string $email): string
    {
        $uri = $this->getQrCodeUri($secret, $email);

        $options = new QROptions();
        $options->outputInterface = \chillerlan\QRCode\Output\QRMarkupSVG::class;
        $options->outputBase64 = false;
        $options->drawLightModules = false;
        $options->addQuietzone = true;
        $options->scale = 5;

        $svg = (new QRCode($options))->render($uri);

        // Strip XML declaration for inline HTML embedding
        return preg_replace('/<\?xml[^?]*\?>\s*/i', '', $svg) ?? $svg;
    }

    /**
     * Verify a TOTP code against the secret with +/-1 step leeway. No replay
     * protection – use {@see self::verifyCodeWithReplayGuard()} for the login step.
     */
    public function verifyCode(string $secret, string $code): bool
    {
        $totp = TOTP::createFromSecret($secret);

        return $totp->verify($code, null, 1);
    }

    /**
     * Verify a TOTP code with replay protection. Returns the matched time
     * step (so the caller can persist it) or null when the code is invalid or has
     * already been used (its step is <= the last accepted step). Uses the same
     * +/-1 step leeway as verifyCode().
     */
    public function verifyCodeWithReplayGuard(string $secret, string $code, ?int $lastUsedStep): ?int
    {
        if ($secret === '') {
            return null;
        }

        $totp = TOTP::createFromSecret($secret);
        $period = $totp->getPeriod();
        $current = intdiv(time(), $period);

        foreach ([$current - 1, $current, $current + 1] as $step) {
            if (hash_equals($totp->at($step * $period), $code)) {
                if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                    return null;
                }

                return $step;
            }
        }

        return null;
    }

    /**
     * Enable 2FA for the user: store the secret encrypted, mark it enabled, generate
     * a fresh set of recovery codes, and audit-log + notify.
     *
     * @return list<string> the plaintext recovery codes to show the user once
     */
    public function enable(int $userId, string $secret): array
    {
        $now = $this->now();

        $this->userRepository->update($userId, [
            // Store the TOTP secret encrypted at rest (sodium secretbox).
            'two_factor_secret' => $this->encryption->encrypt(['secret' => $secret]),
            'two_factor_enabled' => 1,
            'updated_at' => $now,
        ]);

        $recoveryCodes = $this->generateRecoveryCodes($userId);

        $this->logger->info('Two-factor authentication enabled.', ['user_id' => $userId]);

        $this->auditLogService->logAction('two_factor.enable', 'user', (string) $userId, null, $userId);

        $this->notificationService->notify(
            $userId,
            'security',
            $this->translator->trans('notification.security.two_factor_enabled_title'),
            $this->translator->trans('notification.security.two_factor_enabled_message'),
        );

        return $recoveryCodes;
    }

    /** Disable 2FA for the user: clear the secret/flag, delete recovery codes, audit-log and notify. */
    public function disable(int $userId): void
    {
        $now = $this->now();

        $this->userRepository->update($userId, [
            'two_factor_secret' => null,
            'two_factor_enabled' => 0,
            'updated_at' => $now,
        ]);

        $this->recoveryCodeRepository->deleteByUserId($userId);

        $this->logger->info('Two-factor authentication disabled.', ['user_id' => $userId]);

        $this->auditLogService->logAction('two_factor.disable', 'user', (string) $userId, null, $userId);

        $this->notificationService->notify(
            $userId,
            'security',
            $this->translator->trans('notification.security.two_factor_disabled_title'),
            $this->translator->trans('notification.security.two_factor_disabled_message'),
        );
    }

    /**
     * Replace the user's recovery codes with a fresh set, storing only their hashes.
     *
     * @param bool $logAudit emit a `two_factor.recovery_codes_generated` audit entry (skipped during initial enable)
     * @return list<string> the plaintext recovery codes to show the user once
     */
    public function generateRecoveryCodes(int $userId, bool $logAudit = false): array
    {
        $this->recoveryCodeRepository->deleteByUserId($userId);

        $now = $this->now();
        $codes = [];

        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $code = $this->generateSingleRecoveryCode();
            $codes[] = $code;

            $this->recoveryCodeRepository->create([
                'user_id' => $userId,
                'code_hash' => hash('sha256', $code),
                'used_at' => null,
                'created_at' => $now,
            ]);
        }

        if ($logAudit) {
            $this->auditLogService->logAction('two_factor.recovery_codes_generated', 'user', (string) $userId, null, $userId);
        }

        return $codes;
    }

    /**
     * Verify and consume a single-use recovery code (constant-time hash comparison).
     * On success marks the code used, audit-logs and notifies.
     *
     * @return bool true if the code matched an unused code for the user
     */
    public function verifyRecoveryCode(int $userId, string $code): bool
    {
        $codeHash = hash('sha256', $code);

        // Always query DB to avoid timing leak on user existence
        $record = $this->recoveryCodeRepository->findUnusedByUserIdAndHash($userId, $codeHash);

        if ($record === null) {
            // Constant-time: mimic the cost of a successful verification
            $_ = hash_equals(str_repeat('0', 64), $codeHash);

            return false;
        }

        // Constant-time comparison to prevent timing side-channel
        if (!hash_equals($record['code_hash'], $codeHash)) {
            return false;
        }

        $this->recoveryCodeRepository->markUsed((int) $record['id'], $this->now());

        $this->logger->info('Recovery code used.', ['user_id' => $userId]);

        $this->auditLogService->logAction('two_factor.recovery_code_used', 'user', (string) $userId, null, $userId);

        $this->notificationService->notify(
            $userId,
            'security',
            $this->translator->trans('notification.security.recovery_code_used_title'),
            $this->translator->trans('notification.security.recovery_code_used_message'),
        );

        return true;
    }

    /** Count the user's remaining (unused) recovery codes. */
    public function getRemainingRecoveryCodeCount(int $userId): int
    {
        return $this->recoveryCodeRepository->countUnused($userId);
    }

    private function generateSingleRecoveryCode(): string
    {
        // 5 bytes per half = 80 bits of entropy per recovery code.
        return sprintf(
            '%s-%s',
            bin2hex(random_bytes(5)),
            bin2hex(random_bytes(5))
        );
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
