<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Service\SettingsService;
use App\Twig\AppExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class AppExtensionTest extends TestCase
{
    private AppExtension $extension;
    private SettingsService&MockObject $settingsService;
    private UrlGeneratorInterface&MockObject $urlGenerator;

    protected function setUp(): void
    {
        $this->settingsService = $this->createMock(SettingsService::class);

        $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);

        $this->extension = new AppExtension($this->settingsService, $this->urlGenerator);
    }

    public function testUserTimeConvertsTimezone(): void
    {
        $result = $this->extension->userTime('2024-01-15 12:00:00', 'Y-m-d H:i', 'Europe/Moscow');

        $this->assertSame('2024-01-15 15:00', $result);
    }

    public function testUserTimeDefaultsToUtc(): void
    {
        $result = $this->extension->userTime('2024-01-15 12:00:00', 'Y-m-d H:i');

        $this->assertSame('2024-01-15 12:00', $result);
    }

    public function testUserTimeWithDateTimeInterface(): void
    {
        $date = new \DateTimeImmutable('2024-01-15 12:00:00', new \DateTimeZone('UTC'));
        $result = $this->extension->userTime($date, 'Y-m-d H:i', 'America/New_York');

        $this->assertSame('2024-01-15 07:00', $result);
    }

    public function testUserTimeWithNullReturnsEmpty(): void
    {
        $this->assertSame('', $this->extension->userTime(null));
    }

    public function testUserTimeWithEmptyStringReturnsEmpty(): void
    {
        $this->assertSame('', $this->extension->userTime(''));
    }

    public function testUserTimeWithInvalidTimezone(): void
    {
        $result = $this->extension->userTime('2024-01-15 12:00:00', 'Y-m-d H:i', 'Invalid/Zone');

        $this->assertSame('2024-01-15 12:00', $result);
    }

    public function testDnsTypeBadgeBlue(): void
    {
        $result = $this->extension->dnsTypeBadge('A');

        $this->assertStringContainsString('bg-blue-100', $result);
        $this->assertStringContainsString('text-blue-700', $result);
        $this->assertStringContainsString('>A</span>', $result);
    }

    public function testDnsTypeBadgePurple(): void
    {
        $result = $this->extension->dnsTypeBadge('CNAME');

        $this->assertStringContainsString('bg-purple-100', $result);
        $this->assertStringContainsString('text-purple-700', $result);
    }

    public function testDnsTypeBadgeMx(): void
    {
        $result = $this->extension->dnsTypeBadge('MX');

        $this->assertStringContainsString('bg-yellow-100', $result);
        $this->assertStringContainsString('text-yellow-800', $result);
    }

    public function testDnsTypeBadgeUnknownType(): void
    {
        $result = $this->extension->dnsTypeBadge('UNKNOWN');

        $this->assertStringContainsString('bg-gray-100', $result);
        $this->assertStringContainsString('text-gray-600', $result);
        $this->assertStringContainsString('>UNKNOWN</span>', $result);
    }

    public function testDnsTypeBadgeEscapesHtml(): void
    {
        $result = $this->extension->dnsTypeBadge('<script>');

        $this->assertStringNotContainsString('<script>', $result);
        $this->assertStringContainsString('&lt;script&gt;', $result);
    }

    public function testGetFiltersReturnsExpectedFilters(): void
    {
        $filters = $this->extension->getFilters();

        $this->assertCount(4, $filters);

        $names = array_map(fn ($f) => $f->getName(), $filters);
        $this->assertContains('user_time', $names);
        $this->assertContains('user_date', $names);
        $this->assertContains('dns_type_badge', $names);
        $this->assertContains('idn', $names);
    }

    public function testIdnFilterConvertsAceToUnicode(): void
    {
        $filters = $this->extension->getFilters();
        $idn = null;
        foreach ($filters as $filter) {
            if ($filter->getName() === 'idn') {
                $idn = $filter->getCallable();
                break;
            }
        }

        $this->assertNotNull($idn);
        // ACE -> Unicode for display; ASCII is a safe no-op.
        $this->assertSame('педсайт.рф', ($idn)('xn--80ahcs0aoj.xn--p1ai'));
        $this->assertSame('example.com', ($idn)('example.com'));
    }

    public function testUserTimeUsesSystemFormatWhenNoFormatProvided(): void
    {
        $this->settingsService->method('get')
            ->willReturnCallback(fn (string $key, string $default) => match ($key) {
                'appearance.date_format' => 'd.m.Y',
                default => $default,
            });

        $result = $this->extension->userTime('2024-01-15 12:00:00');

        $this->assertSame('15.01.2024 12:00', $result);
    }

    public function testAdminUserUrlReturnsTheGeneratedUrl(): void
    {
        $this->urlGenerator->expects($this->once())->method('generate')
            ->with('admin_user_edit', ['uuid' => '11111111-2222-3333-4444-555555555555'])
            ->willReturn('/admin/users/11111111-2222-3333-4444-555555555555/edit');

        self::assertSame(
            '/admin/users/11111111-2222-3333-4444-555555555555/edit',
            $this->extension->adminUserUrl('11111111-2222-3333-4444-555555555555'),
        );
    }

    /**
     * The defect this exists for: a uuid that fails the route constraint made
     * path() throw, which took down every page that listed the row.
     */
    public function testAdminUserUrlIsNullWhenTheUuidFailsTheRouteConstraint(): void
    {
        $this->urlGenerator->method('generate')
            ->willThrowException(new InvalidParameterException('bad uuid'));

        self::assertNull($this->extension->adminUserUrl('664158ec34569855abcec8c4c94d5719'));
    }

    public function testAdminUserUrlIsNullWhenTheRouteIsMissing(): void
    {
        $this->urlGenerator->method('generate')
            ->willThrowException(new RouteNotFoundException('no such route'));

        self::assertNull($this->extension->adminUserUrl('11111111-2222-3333-4444-555555555555'));
    }

    public function testAdminUserUrlIsNullForAnEmptyUuidWithoutAskingTheGenerator(): void
    {
        $this->urlGenerator->expects($this->never())->method('generate');

        self::assertNull($this->extension->adminUserUrl(null));
        self::assertNull($this->extension->adminUserUrl(''));
    }
}
