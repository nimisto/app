<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Symmetric encryption for secrets stored at rest – webhook signing secrets,
 * TOTP secrets and the PowerDNS API keys of nameservers – using `sodium_crypto_secretbox` (XSalsa20-Poly1305) with a random
 * nonce per ciphertext. The key is derived at construction from the application
 * secret (the `APP_SECRET` environment variable, injected as `$appSecret`) via BLAKE2b;
 * the secret itself is never stored or logged. Encrypted values are
 * base64(nonce ‖ ciphertext), so they are self-contained and decrypt with the same
 * derived key.
 *
 * @see TwoFactorService encrypts/decrypts the stored TOTP secret
 * @see WebhookService encrypts the webhook signing secrets
 * @see NsServerService encrypts the PowerDNS API keys
 * @see docs/references/01-environment-variables.md `APP_SECRET`
 */
class CredentialEncryptionService
{
    private string $encryptionKey;

    public function __construct(
        private string $appSecret,
    ) {
        // Derive a 32-byte key from APP_SECRET using BLAKE2b
        $this->encryptionKey = sodium_crypto_generichash($this->appSecret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    /**
     * Encrypts an array of credentials to a base64-encoded string.
     *
     * @param array<string, string> $credentials
     */
    public function encrypt(array $credentials): string
    {
        $json = json_encode($credentials, JSON_THROW_ON_ERROR);

        // Generate a random nonce
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        // Encrypt
        $ciphertext = sodium_crypto_secretbox($json, $nonce, $this->encryptionKey);

        // Return nonce + ciphertext as base64
        return base64_encode($nonce . $ciphertext);
    }

    /**
     * Decrypts a base64-encoded string back to credentials array.
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException If decryption fails
     */
    public function decrypt(string $encrypted): array
    {
        $decoded = base64_decode($encrypted, true);

        if ($decoded === false) {
            throw new \RuntimeException('Invalid encrypted credential format');
        }

        if (\strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Encrypted data too short');
        }

        // Extract nonce and ciphertext
        $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        // Decrypt
        $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->encryptionKey);

        if ($plaintext === false) {
            throw new \RuntimeException('Failed to decrypt credentials');
        }

        $credentials = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);

        if (!\is_array($credentials)) {
            throw new \RuntimeException('Decrypted data is not a valid credentials array');
        }

        return $credentials;
    }

    /**
     * Masks a credential value for display (shows first 4 and last 4 characters).
     */
    public function mask(string $value): string
    {
        $length = \strlen($value);

        if ($length <= 8) {
            return str_repeat('*', $length);
        }

        return substr($value, 0, 4) . '····' . substr($value, -4);
    }
}
