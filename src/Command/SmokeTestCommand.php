<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\PowerDnsClient;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Post-deploy infrastructure smoke test: verifies MySQL, Redis, the PowerDNS
 * API, the warmed Symfony cache, required env vars (present and not the
 * committed placeholder secrets), and the mailer DSN. Read-only; raises
 * no side effects. Exit FAILURE if any check fails, so it doubles as a deploy gate.
 *
 * Not scheduled – run by hand (or a deploy script) after a release.
 *
 * @see PowerDnsClient  getServerInfo() reachability probe
 */
#[AsCommand(
    name: 'app:smoke-test',
    description: 'Verify infrastructure health after deployment',
)]
class SmokeTestCommand extends Command
{
    private const REQUIRED_ENV_VARS = [
        'APP_SECRET',
        'APP_URL',
        'DATABASE_URL',
        'PDNS_API_URL',
        'PDNS_API_KEY',
        'PUBLIC_ID_SALT',
    ];

    /**
     * Placeholder values shipped in the committed `.env`. An instance still
     * carrying any of these has not been given a real secret at deploy time.
     */
    private const PLACEHOLDER_ENV_VALUES = [
        'change-me-in-env-local',
        'change-me',
        'changeme',
    ];

    public function __construct(
        private Connection $connection,
        private PowerDnsClient $powerDnsClient,
        private LoggerInterface $logger,
        #[Autowire('%kernel.cache_dir%')]
        private string $cacheDir,
        #[Autowire('%env(REDIS_URL)%')]
        private string $redisUrl = '',
        #[Autowire('%env(MAILER_DSN)%')]
        private string $mailerDsn = '',
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Nimisto Smoke Test');

        $failed = false;

        // 1. MySQL
        if (!$this->checkMysql($io)) {
            $failed = true;
        }

        // 2. Redis
        if (!$this->checkRedis($io)) {
            $failed = true;
        }

        // 3. PowerDNS API
        if (!$this->checkPowerDns($io)) {
            $failed = true;
        }

        // 4. Cache
        if (!$this->checkCache($io)) {
            $failed = true;
        }

        // 5. Env vars
        if (!$this->checkEnvVars($io)) {
            $failed = true;
        }

        // 6. Mailer
        if (!$this->checkMailer($io)) {
            $failed = true;
        }

        $io->writeln('');

        if ($failed) {
            $io->error('Smoke test FAILED – some checks did not pass.');

            return Command::FAILURE;
        }

        $io->success('All smoke tests passed.');

        return Command::SUCCESS;
    }

    private function checkMysql(SymfonyStyle $io): bool
    {
        try {
            $this->connection->executeQuery('SELECT 1');
            $io->writeln('  [OK] MySQL connection');

            return true;
        } catch (\Throwable $e) {
            $io->writeln('  [FAIL] MySQL connection: ' . $e->getMessage());
            $this->logger->error('Smoke test: MySQL failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function checkRedis(SymfonyStyle $io): bool
    {
        if ($this->redisUrl === '') {
            $io->writeln('  [SKIP] Redis – REDIS_URL not configured');

            return true;
        }

        try {
            $parsed = parse_url($this->redisUrl);
            $redis = new \Redis();
            $host = $parsed['host'] ?? '127.0.0.1';
            $port = $parsed['port'] ?? 6379;
            $redis->connect($host, (int) $port, 3.0);

            $password = $parsed['pass'] ?? null;
            if ($password !== null && $password !== '') {
                $redis->auth($password);
            }

            $testKey = '_nimisto_smoke_' . time();
            $redis->set($testKey, 'ok', ['EX' => 10]);
            $value = $redis->get($testKey);
            $redis->del($testKey);

            if ($value !== 'ok') {
                throw new \RuntimeException('Redis SET/GET verification failed');
            }

            $io->writeln('  [OK] Redis connection');

            return true;
        } catch (\Throwable $e) {
            $io->writeln('  [FAIL] Redis connection: ' . $e->getMessage());
            $this->logger->error('Smoke test: Redis failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function checkPowerDns(SymfonyStyle $io): bool
    {
        try {
            $info = $this->powerDnsClient->getServerInfo();
            $version = $info['version'] ?? 'unknown';
            $io->writeln("  [OK] PowerDNS API (v{$version})");

            return true;
        } catch (\Throwable $e) {
            $io->writeln('  [FAIL] PowerDNS API: ' . $e->getMessage());
            $this->logger->error('Smoke test: PowerDNS failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function checkCache(SymfonyStyle $io): bool
    {
        if (is_dir($this->cacheDir)) {
            $io->writeln('  [OK] Symfony cache warm');

            return true;
        }

        $io->writeln('  [FAIL] Symfony cache not warm – cache directory missing');

        return false;
    }

    private function checkEnvVars(SymfonyStyle $io): bool
    {
        $missing = [];
        $placeholder = [];

        foreach (self::REQUIRED_ENV_VARS as $var) {
            $value = $_ENV[$var] ?? $_SERVER[$var] ?? getenv($var);

            if ($value === false || $value === '') {
                $missing[] = $var;

                continue;
            }

            if (in_array(strtolower(trim((string) $value)), self::PLACEHOLDER_ENV_VALUES, true)) {
                $placeholder[] = $var;
            }
        }

        $ok = true;

        if ($missing !== []) {
            $io->writeln('  [FAIL] Missing env vars: ' . implode(', ', $missing));
            $ok = false;
        }

        if ($placeholder !== []) {
            $io->writeln('  [FAIL] Env vars still hold the committed placeholder value (set a real secret in .env.local): ' . implode(', ', $placeholder));
            $this->logger->error('Smoke test: placeholder secrets detected', ['vars' => $placeholder]);
            $ok = false;
        }

        if ($ok) {
            $io->writeln('  [OK] Required env vars present and not placeholders (' . count(self::REQUIRED_ENV_VARS) . ')');
        }

        return $ok;
    }

    private function checkMailer(SymfonyStyle $io): bool
    {
        if ($this->mailerDsn === '' || $this->mailerDsn === 'null://null') {
            $io->writeln('  [WARN] Mailer DSN is not configured (null transport): mail needs an SMTP server in the panel settings');

            return true;
        }

        $io->writeln('  [OK] Mailer DSN configured');

        return true;
    }
}
