<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\EmailService;
use App\Service\SettingsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

class EmailServiceTest extends TestCase
{
    private MailerInterface&MockObject $mailer;
    private Environment&MockObject $twig;
    private TranslatorInterface&MockObject $translator;
    private SettingsService&MockObject $settingsService;

    protected function setUp(): void
    {
        $this->mailer = $this->createMock(MailerInterface::class);
        $this->twig = $this->createMock(Environment::class);
        $this->translator = $this->createMock(TranslatorInterface::class);
        $this->settingsService = $this->createMock(SettingsService::class);
    }

    public function testUsesDefaultMailerWhenNoDbConfig(): void
    {
        $this->settingsService->method('get')
            ->willReturnCallback(fn (string $key, string $default = '') => match ($key) {
                'mailer.from_address' => '',
                'mailer.host' => '',
                default => $default,
            });

        $this->mailer->expects($this->once())->method('send');
        $this->translator->method('trans')->willReturn('Subject');
        $this->twig->method('render')->willReturn('<p>Test</p>');

        $service = new EmailService(
            $this->mailer,
            $this->twig,
            $this->translator,
            $this->settingsService,
            new NullLogger(),
            'noreply@example.com',
            'https://panel.example.com',
        );

        $service->sendWelcomeEmail('user@example.com', 'Test User');
    }

    public function testUsesDbFromAddressWhenConfigured(): void
    {
        $this->settingsService->method('get')
            ->willReturnCallback(fn (string $key, string $default = '') => match ($key) {
                'mailer.from_address' => 'custom@example.com',
                'mailer.from_name' => 'Custom Sender',
                'mailer.host' => '',
                default => $default,
            });

        $this->mailer->expects($this->once())->method('send')
            ->with($this->callback(function (Email $email): bool {
                $from = $email->getFrom();
                return count($from) === 1
                    && $from[0]->getAddress() === 'custom@example.com'
                    && $from[0]->getName() === 'Custom Sender';
            }));

        $this->translator->method('trans')->willReturn('Subject');
        $this->twig->method('render')->willReturn('<p>Test</p>');

        $service = new EmailService(
            $this->mailer,
            $this->twig,
            $this->translator,
            $this->settingsService,
            new NullLogger(),
            'noreply@example.com',
            'https://panel.example.com',
        );

        $service->sendWelcomeEmail('user@example.com', 'Test User');
    }

    public function testVerificationEmailContainsToken(): void
    {
        $this->settingsService->method('get')->willReturn('');

        $capturedHtml = '';
        $this->twig->expects($this->once())->method('render')
            ->with('emails/verification.html.twig', $this->callback(function (array $params) use (&$capturedHtml): bool {
                return str_contains($params['verify_url'], 'test-token-123');
            }))
            ->willReturn('<p>Verify</p>');

        $this->translator->method('trans')->willReturn('Verify Email');
        $this->mailer->expects($this->once())->method('send');

        $service = new EmailService(
            $this->mailer,
            $this->twig,
            $this->translator,
            $this->settingsService,
            new NullLogger(),
            'noreply@example.com',
            'https://panel.example.com',
        );

        $service->sendVerificationEmail('user@example.com', 'Test', 'test-token-123');
    }

    public function testSentEmailIsLoggedWithTheMessageIdItCarries(): void
    {
        $this->settingsService->method('get')->willReturn('');
        $this->translator->method('trans')->willReturn('Welcome');
        $this->twig->method('render')->willReturn('<p>Hi</p>');

        $sent = null;
        $this->mailer->expects($this->once())->method('send')
            ->willReturnCallback(function (Email $email) use (&$sent): void {
                $sent = $email;
            });

        $logged = [];
        $this->service($this->recordingLogger($logged))->sendWelcomeEmail('user@example.com', 'Test User');

        $this->assertInstanceOf(Email::class, $sent);
        $this->assertCount(1, $logged);
        [$level, $message, $context] = $logged[0];
        $this->assertSame('info', $level);
        $this->assertSame('Email sent', $message);
        $this->assertSame('user@example.com', $context['to']);
        $this->assertSame('Welcome', $context['subject']);
        $this->assertSame($sent->getHeaders()->get('Message-ID')?->getBodyAsString(), '<' . $context['message_id'] . '>');
        $this->assertStringEndsWith('@example.com', $context['message_id']);
    }

    public function testTransportFailureIsLoggedAndRethrown(): void
    {
        $this->settingsService->method('get')->willReturn('');
        $this->translator->method('trans')->willReturn('Welcome');
        $this->twig->method('render')->willReturn('<p>Hi</p>');
        $this->mailer->method('send')->willThrowException(new TransportException('Connection refused'));

        $logged = [];
        try {
            $this->service($this->recordingLogger($logged))->sendWelcomeEmail('user@example.com', 'Test User');
            $this->fail('The transport failure must be rethrown.');
        } catch (TransportException) {
        }

        $this->assertCount(1, $logged);
        [$level, $message, $context] = $logged[0];
        $this->assertSame('error', $level);
        $this->assertSame('Email not sent', $message);
        $this->assertSame('user@example.com', $context['to']);
        $this->assertSame('Connection refused', $context['error']);
        $this->assertNotSame('', $context['message_id']);
    }

    public function testAnUnwritableLogDoesNotFailADeliveredEmail(): void
    {
        $this->settingsService->method('get')->willReturn('');
        $this->translator->method('trans')->willReturn('Reset your password');
        $this->twig->method('render')->willReturn('<p>Reset</p>');
        $this->mailer->expects($this->once())->method('send');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('log')->willThrowException(new \UnexpectedValueException('mail.log could not be opened'));

        $this->service($logger)->sendPasswordResetEmail('user@example.com', 'Test', 'token');
    }

    /**
     * A logger mock that appends every log() call to $logged as [level, message, context].
     *
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $logged
     */
    private function recordingLogger(array &$logged): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('log')->willReturnCallback(
            static function (string $level, string $message, array $context) use (&$logged): void {
                $logged[] = [$level, $message, $context];
            },
        );

        return $logger;
    }

    private function service(LoggerInterface $logger): EmailService
    {
        return new EmailService(
            $this->mailer,
            $this->twig,
            $this->translator,
            $this->settingsService,
            $logger,
            'noreply@example.com',
            'https://panel.example.com',
        );
    }
}
