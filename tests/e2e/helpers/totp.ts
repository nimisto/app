import * as OTPAuth from 'otpauth';

/**
 * Generate a TOTP code from a Base32 secret.
 */
export function generateTotpCode(secret: string): string {
  const totp = new OTPAuth.TOTP({
    issuer: 'Nimisto',
    label: 'test',
    algorithm: 'SHA1',
    digits: 6,
    period: 30,
    secret: OTPAuth.Secret.fromBase32(secret),
  });
  return totp.generate();
}

/**
 * Extract the TOTP secret from a QR code URI or setup page.
 * The otpauth:// URI format is: otpauth://totp/Label?secret=BASE32SECRET&issuer=Issuer
 */
export function extractSecretFromUri(otpauthUri: string): string | null {
  const match = otpauthUri.match(/secret=([A-Z2-7]+)/i);
  return match ? match[1] : null;
}

/**
 * Generate a previous TOTP code (for testing expired codes).
 */
export function generateExpiredTotpCode(secret: string): string {
  const totp = new OTPAuth.TOTP({
    issuer: 'Nimisto',
    label: 'test',
    algorithm: 'SHA1',
    digits: 6,
    period: 30,
    secret: OTPAuth.Secret.fromBase32(secret),
  });
  // Generate code for 2 periods ago
  const timestamp = Date.now() - 60_000;
  return totp.generate({ timestamp });
}
