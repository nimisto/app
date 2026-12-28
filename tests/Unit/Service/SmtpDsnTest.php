<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\EmailService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

class SmtpDsnTest extends TestCase
{
    public function testStarttlsIsDemandedAndNotOnlyOffered(): void
    {
        $transport = Transport::fromDsn(EmailService::smtpDsn('mail.example.com', '587', 'tls', 'a@b', 'p: +w', true));

        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertTrue($transport->isTlsRequired());
        $this->assertSame(['a@b', 'p: +w'], [$transport->getUsername(), $transport->getPassword()]);
    }

    public function testTheOtherModes(): void
    {
        $this->assertSame('smtps://mail.example.com:465', EmailService::smtpDsn('mail.example.com', '465', 'ssl', '', '', true));
        $this->assertSame('smtp://mail.example.com:25?verify_peer=0', EmailService::smtpDsn('mail.example.com', '25', 'none', '', '', false));
    }
}
