<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\CredentialEncryptionService;
use PHPUnit\Framework\TestCase;

class CredentialEncryptionServiceTest extends TestCase
{
    private CredentialEncryptionService $service;

    protected function setUp(): void
    {
        $this->service = new CredentialEncryptionService('test_app_secret_key_for_testing');
    }

    // --- encrypt / decrypt round-trip ---

    public function testEncryptAndDecryptRoundTrip(): void
    {
        $credentials = ['secret_key' => 'sk_test_123', 'publishable_key' => 'pk_test_456'];

        $encrypted = $this->service->encrypt($credentials);
        $decrypted = $this->service->decrypt($encrypted);

        $this->assertSame($credentials, $decrypted);
    }

    public function testEncryptProducesDifferentOutputEachTime(): void
    {
        $credentials = ['key' => 'value'];

        $encrypted1 = $this->service->encrypt($credentials);
        $encrypted2 = $this->service->encrypt($credentials);

        // Different nonces should produce different ciphertexts
        $this->assertNotSame($encrypted1, $encrypted2);
    }

    public function testEncryptProducesBase64String(): void
    {
        $encrypted = $this->service->encrypt(['key' => 'value']);

        $this->assertNotFalse(base64_decode($encrypted, true));
    }

    // --- decrypt errors ---

    public function testDecryptThrowsOnInvalidBase64(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid encrypted credential format');

        $this->service->decrypt('not-valid-base64!!!');
    }

    public function testDecryptThrowsOnTooShortData(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Encrypted data too short');

        $this->service->decrypt(base64_encode('short'));
    }

    public function testDecryptThrowsOnCorruptedData(): void
    {
        $credentials = ['key' => 'value'];
        $encrypted = $this->service->encrypt($credentials);

        // Corrupt the encrypted data
        $decoded = base64_decode($encrypted, true);
        $corrupted = $decoded;
        $corrupted[strlen($corrupted) - 1] = chr(ord($corrupted[strlen($corrupted) - 1]) ^ 0xFF);
        $corruptedEncoded = base64_encode($corrupted);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to decrypt credentials');

        $this->service->decrypt($corruptedEncoded);
    }

    public function testDecryptFailsWithDifferentKey(): void
    {
        $service1 = new CredentialEncryptionService('secret_key_1');
        $service2 = new CredentialEncryptionService('secret_key_2');

        $encrypted = $service1->encrypt(['key' => 'value']);

        $this->expectException(\RuntimeException::class);

        $service2->decrypt($encrypted);
    }

    // --- mask ---

    public function testMaskLongValue(): void
    {
        $result = $this->service->mask('abcd_example_7890');

        $this->assertSame('abcd····7890', $result);
    }

    public function testMaskShortValue(): void
    {
        $result = $this->service->mask('short');

        $this->assertSame('*****', $result);
    }

    public function testMaskExactlyEightChars(): void
    {
        $result = $this->service->mask('12345678');

        $this->assertSame('********', $result);
    }

    public function testMaskNineChars(): void
    {
        $result = $this->service->mask('123456789');

        $this->assertSame('1234····6789', $result);
    }

    public function testMaskEmptyString(): void
    {
        $result = $this->service->mask('');

        $this->assertSame('', $result);
    }

    // --- encrypt empty credentials ---

    public function testEncryptEmptyArray(): void
    {
        $encrypted = $this->service->encrypt([]);
        $decrypted = $this->service->decrypt($encrypted);

        $this->assertSame([], $decrypted);
    }

    // --- encrypt special characters ---

    public function testEncryptWithSpecialCharacters(): void
    {
        $credentials = [
            'key' => 'value with "quotes" & <special> chars',
            'unicode' => 'тест кириллица',
        ];

        $encrypted = $this->service->encrypt($credentials);
        $decrypted = $this->service->decrypt($encrypted);

        $this->assertSame($credentials, $decrypted);
    }
}
