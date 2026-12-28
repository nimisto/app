import { execFileSync } from 'child_process';

// Rows written straight into the database must have the format the panel writes, or a test
// passes for the wrong reason. The key material stays in the PHP container.
function inPanel(code: string, value: string): string {
  const boot = `require 'vendor/autoload.php'; (new Symfony\\Component\\Dotenv\\Dotenv())->bootEnv('.env');`;

  return execFileSync(
    'docker',
    ['exec', '-w', '/var/www/html/nimisto', 'nimisto_php', 'php', '-r', `${boot} ${code}`, '--', value],
    { encoding: 'utf-8', timeout: 10_000 },
  ).trim();
}

/** The value of `api_keys.key_hash` for a plain API key. */
export function hashApiKey(plaintext: string): string {
  return inPanel(`echo hash_hmac('sha256', $argv[1], $_SERVER['APP_SECRET']);`, plaintext);
}

/** The value of `users.two_factor_secret` for a TOTP secret. */
export function encryptTotpSecret(secret: string): string {
  return inPanel(
    `echo (new App\\Service\\CredentialEncryptionService($_SERVER['APP_SECRET']))->encrypt(['secret' => $argv[1]]);`,
    secret,
  );
}
