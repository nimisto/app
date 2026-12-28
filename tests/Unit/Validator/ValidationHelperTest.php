<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Validator\ValidationHelper;
use PHPUnit\Framework\TestCase;

class ValidationHelperTest extends TestCase
{
    // --- isValidEmail ---

    public function testValidEmail(): void
    {
        $this->assertTrue(ValidationHelper::isValidEmail('test@example.com'));
    }

    public function testInvalidEmail(): void
    {
        $this->assertFalse(ValidationHelper::isValidEmail('not-an-email'));
        $this->assertFalse(ValidationHelper::isValidEmail(''));
    }

    // --- isValidFqdn ---

    public function testValidFqdn(): void
    {
        $this->assertTrue(ValidationHelper::isValidFqdn('example.com'));
        $this->assertTrue(ValidationHelper::isValidFqdn('sub.example.com'));
        $this->assertTrue(ValidationHelper::isValidFqdn('a.b.c.d.example.com'));
    }

    public function testInvalidFqdn(): void
    {
        $this->assertFalse(ValidationHelper::isValidFqdn('-example.com'));
        $this->assertFalse(ValidationHelper::isValidFqdn(''));
    }

    // --- isValidIpAddress ---

    public function testValidIpv4(): void
    {
        $this->assertTrue(ValidationHelper::isValidIpAddress('192.168.1.1'));
        $this->assertTrue(ValidationHelper::isValidIpv4('10.0.0.1'));
    }

    public function testValidIpv6(): void
    {
        $this->assertTrue(ValidationHelper::isValidIpAddress('::1'));
        $this->assertTrue(ValidationHelper::isValidIpv6('2001:db8::1'));
    }

    public function testInvalidIp(): void
    {
        $this->assertFalse(ValidationHelper::isValidIpAddress('999.999.999.999'));
        $this->assertFalse(ValidationHelper::isValidIpAddress('not-an-ip'));
    }

    public function testIpv6RejectedWhenDisabled(): void
    {
        $this->assertFalse(ValidationHelper::isValidIpAddress('::1', false));
    }

    // --- isPublicIpAddress (the rule for slave master IPs) ---

    public function testPublicIpAddressAccepted(): void
    {
        $this->assertTrue(ValidationHelper::isPublicIpAddress('8.8.8.8'));
        $this->assertTrue(ValidationHelper::isPublicIpAddress('2001:4860:4860::8888'));
    }

    public function testPrivateAndReservedIpAddressesRejected(): void
    {
        // Each of these would make PowerDNS attempt an AXFR against an internal
        // host if it were accepted as a slave zone's master.
        $this->assertFalse(ValidationHelper::isPublicIpAddress('10.0.0.1'));       // RFC 1918
        $this->assertFalse(ValidationHelper::isPublicIpAddress('192.168.1.1'));    // RFC 1918
        $this->assertFalse(ValidationHelper::isPublicIpAddress('172.16.0.1'));     // RFC 1918
        $this->assertFalse(ValidationHelper::isPublicIpAddress('127.0.0.1'));      // loopback
        $this->assertFalse(ValidationHelper::isPublicIpAddress('169.254.169.254')); // link-local metadata
        $this->assertFalse(ValidationHelper::isPublicIpAddress('::1'));            // IPv6 loopback
        $this->assertFalse(ValidationHelper::isPublicIpAddress('fd00::1'));        // IPv6 unique-local
    }

    public function testMalformedIpAddressIsNotPublic(): void
    {
        $this->assertFalse(ValidationHelper::isPublicIpAddress('not-an-ip'));
        $this->assertFalse(ValidationHelper::isPublicIpAddress(''));
    }

    // --- isValidSlug ---

    public function testValidSlug(): void
    {
        $this->assertTrue(ValidationHelper::isValidSlug('my-slug'));
        $this->assertTrue(ValidationHelper::isValidSlug('a'));
        $this->assertTrue(ValidationHelper::isValidSlug('test123'));
    }

    public function testInvalidSlug(): void
    {
        $this->assertFalse(ValidationHelper::isValidSlug('My Slug'));
        $this->assertFalse(ValidationHelper::isValidSlug(''));
    }

    // --- containsHtml ---

    public function testContainsHtml(): void
    {
        $this->assertTrue(ValidationHelper::containsHtml('<script>alert(1)</script>'));
        $this->assertTrue(ValidationHelper::containsHtml('Hello <b>world</b>'));
    }

    public function testDoesNotContainHtml(): void
    {
        $this->assertFalse(ValidationHelper::containsHtml('Hello world'));
        $this->assertFalse(ValidationHelper::containsHtml('2 < 3'));
    }

    // --- isValidTtl ---

    public function testValidTtl(): void
    {
        $this->assertTrue(ValidationHelper::isValidTtl(3600));
        $this->assertTrue(ValidationHelper::isValidTtl(0));
    }

    public function testInvalidTtl(): void
    {
        $this->assertFalse(ValidationHelper::isValidTtl(-1));
    }

    // --- validatePasswordStrength ---

    public function testStrongPassword(): void
    {
        $this->assertTrue(ValidationHelper::validatePasswordStrength('MyStr0ng!Pass'));
    }

    public function testWeakPasswordTooShort(): void
    {
        $result = ValidationHelper::validatePasswordStrength('Ab1!');

        $this->assertIsString($result);
    }

    public function testWeakPasswordNoSpecialChar(): void
    {
        $result = ValidationHelper::validatePasswordStrength('MyPassword123');

        $this->assertIsString($result);
    }

    // --- isValidPort ---

    public function testValidPort(): void
    {
        $this->assertTrue(ValidationHelper::isValidPort(80));
        $this->assertTrue(ValidationHelper::isValidPort(443));
        $this->assertTrue(ValidationHelper::isValidPort(65535));
    }

    public function testInvalidPort(): void
    {
        $this->assertFalse(ValidationHelper::isValidPort(0));
        $this->assertFalse(ValidationHelper::isValidPort(70000));
    }
}
