<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\SmokeTestCommand;
use App\Service\PowerDnsClient;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SmokeTestCommandTest extends TestCase
{
    private Connection&MockObject $connection;
    private PowerDnsClient&MockObject $pdnsClient;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->pdnsClient = $this->createMock(PowerDnsClient::class);

        // Set required env vars for the test
        $_ENV['APP_SECRET'] = 'test_secret';
        $_ENV['APP_URL'] = 'https://nimisto.local';
        $_ENV['DATABASE_URL'] = 'mysql://test@localhost/test';
        $_ENV['PDNS_API_URL'] = 'http://pdns:8081';
        $_ENV['PDNS_API_KEY'] = 'test-key';
        $_ENV['PUBLIC_ID_SALT'] = 'test-salt';

        $command = new SmokeTestCommand(
            $this->connection,
            $this->pdnsClient,
            new NullLogger(),
            sys_get_temp_dir(), // cacheDir – always exists
            '', // redisUrl – skip Redis in unit tests
            'smtp://user:pass@smtp.test:587', // mailerDsn
        );

        $this->tester = new CommandTester($command);
    }

    protected function tearDown(): void
    {
        // Clean up env vars
        unset($_ENV['APP_SECRET'], $_ENV['APP_URL'], $_ENV['DATABASE_URL'],
            $_ENV['PDNS_API_URL'], $_ENV['PDNS_API_KEY'], $_ENV['PUBLIC_ID_SALT']);
    }

    public function testAllChecksPass(): void
    {
        $this->connection->method('executeQuery')->willReturn($this->createMock(\Doctrine\DBAL\Result::class));
        $this->pdnsClient->method('getServerInfo')->willReturn(['version' => '4.9.0']);

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString('All smoke tests passed', $this->tester->getDisplay());
    }

    public function testMysqlFailureReturnsFailure(): void
    {
        $this->connection->method('executeQuery')
            ->willThrowException(new \RuntimeException('Connection refused'));
        $this->pdnsClient->method('getServerInfo')->willReturn(['version' => '4.9.0']);

        $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString('[FAIL] MySQL', $this->tester->getDisplay());
    }

    public function testPowerDnsFailureReturnsFailure(): void
    {
        $this->connection->method('executeQuery')->willReturn($this->createMock(\Doctrine\DBAL\Result::class));
        $this->pdnsClient->method('getServerInfo')
            ->willThrowException(new \RuntimeException('PowerDNS API unreachable'));

        $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString('[FAIL] PowerDNS', $this->tester->getDisplay());
    }

    public function testMissingEnvVarReturnsFailure(): void
    {
        $this->connection->method('executeQuery')->willReturn($this->createMock(\Doctrine\DBAL\Result::class));
        $this->pdnsClient->method('getServerInfo')->willReturn(['version' => '4.9.0']);

        unset($_ENV['APP_SECRET']);
        unset($_SERVER['APP_SECRET']);
        putenv('APP_SECRET');

        $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString('APP_SECRET', $this->tester->getDisplay());
    }

    public function testANullMailerIsOnlyAWarning(): void
    {
        $this->connection->method('executeQuery')->willReturn($this->createMock(\Doctrine\DBAL\Result::class));
        $this->pdnsClient->method('getServerInfo')->willReturn(['version' => '4.9.0']);

        $command = new SmokeTestCommand(
            $this->connection,
            $this->pdnsClient,
            new NullLogger(),
            sys_get_temp_dir(),
            '',
            'null://null', // default mailer
        );
        $tester = new CommandTester($command);

        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Mailer DSN', $tester->getDisplay());
    }

    public function testMissingCacheDirReturnsFailure(): void
    {
        $this->connection->method('executeQuery')->willReturn($this->createMock(\Doctrine\DBAL\Result::class));
        $this->pdnsClient->method('getServerInfo')->willReturn(['version' => '4.9.0']);

        $command = new SmokeTestCommand(
            $this->connection,
            $this->pdnsClient,
            new NullLogger(),
            '/nonexistent/cache/dir',
            '',
            'smtp://test@smtp:587',
        );
        $tester = new CommandTester($command);

        $tester->execute([]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('[FAIL] Symfony cache', $tester->getDisplay());
    }

    public function testPlaceholderSecretReturnsFailure(): void
    {
        $this->connection->method('executeQuery')->willReturn($this->createMock(\Doctrine\DBAL\Result::class));
        $this->pdnsClient->method('getServerInfo')->willReturn(['version' => '4.9.0']);

        $_ENV['APP_SECRET'] = 'change-me-in-env-local';

        $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString('placeholder', $this->tester->getDisplay());
        $this->assertStringContainsString('APP_SECRET', $this->tester->getDisplay());
    }
}
