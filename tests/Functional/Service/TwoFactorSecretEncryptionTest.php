<?php

declare(strict_types=1);

namespace App\Tests\Functional\Service;

use App\Service\TwoFactorService;
use App\Tests\Functional\FunctionalTestCase;

class TwoFactorSecretEncryptionTest extends FunctionalTestCase
{
    public function testTotpSecretIsEncryptedAtRest(): void
    {
        $user = $this->createTestUser('func-2fa-enc@test.local');

        /** @var TwoFactorService $svc */
        $svc = static::getContainer()->get(TwoFactorService::class);

        $secret = $svc->generateSecret();
        $svc->enable($user->getId(), $secret);

        $stored = $this->db->fetchOne(
            'SELECT two_factor_secret FROM users WHERE id = ?',
            [$user->getId()]
        );

        // The stored column must not be the plaintext secret...
        $this->assertNotEmpty($stored);
        $this->assertNotSame($secret, $stored);
        // ...but must decrypt back to it.
        $this->assertSame($secret, $svc->decryptSecret((string) $stored));
    }

    public function testAnUndecryptableSecretMatchesNoCode(): void
    {
        /** @var TwoFactorService $svc */
        $svc = static::getContainer()->get(TwoFactorService::class);

        $secret = $svc->decryptSecret('JBSWY3DPEHPK3PXP');

        $this->assertSame('', $secret);
        $this->assertNull($svc->verifyCodeWithReplayGuard($secret, \OTPHP\TOTP::createFromSecret('JBSWY3DPEHPK3PXP')->now(), null));
    }
}
