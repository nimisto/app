<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\SettingsRepository;
use App\Service\AuditLogService;
use App\Service\SettingsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SettingsServiceTest extends TestCase
{
    private SettingsRepository&MockObject $settingsRepo;
    private AuditLogService&MockObject $auditLogService;
    private SettingsService $service;

    protected function setUp(): void
    {
        $this->settingsRepo = $this->createMock(SettingsRepository::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);

        $this->service = new SettingsService($this->settingsRepo, $this->auditLogService, 'https://dns.example.com');
    }

    public function testGetReturnsValueFromRepository(): void
    {
        $this->settingsRepo->expects($this->once())->method('get')->with('site.name')->willReturn('Nimisto');

        $this->assertSame('Nimisto', $this->service->get('site.name'));
    }

    public function testGetReturnsDefaultWhenKeyMissing(): void
    {
        $this->settingsRepo->method('get')->willReturn(null);

        $this->assertSame('fallback', $this->service->get('missing.key', 'fallback'));
    }

    public function testGetIntCastsToInteger(): void
    {
        $this->settingsRepo->method('get')->willReturn('25');

        $this->assertSame(25, $this->service->getInt('pagination.per_page'));
    }

    public function testGetIntReturnsDefaultForMissing(): void
    {
        $this->settingsRepo->method('get')->willReturn(null);

        $this->assertSame(10, $this->service->getInt('missing', 10));
    }

    public function testGetBoolReturnsTrueForTruthyValues(): void
    {
        $this->settingsRepo->method('get')->willReturnCallback(fn(string $key) => match ($key) {
            'a' => '1', 'b' => 'true', 'c' => 'yes', 'd' => 'on', default => null,
        });

        $this->assertTrue($this->service->getBool('a'));
        $this->assertTrue($this->service->getBool('b'));
        $this->assertTrue($this->service->getBool('c'));
        $this->assertTrue($this->service->getBool('d'));
    }

    public function testGetBoolReturnsFalseForFalsyValues(): void
    {
        $this->settingsRepo->method('get')->willReturn('0');

        $this->assertFalse($this->service->getBool('disabled'));
    }

    public function testSetStoresValueAndLogs(): void
    {
        $this->settingsRepo->expects($this->once())->method('set')->with('site.name', 'New Name');
        $this->auditLogService->expects($this->once())->method('logAction');

        $this->service->set('site.name', 'New Name');
    }

    public function testSetRedactsSecretValuesInTheAuditLog(): void
    {
        $this->settingsRepo->expects($this->once())->method('set')->with('mailer.password', 'hunter2');
        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('setting.update', 'setting', 'mailer.password', ['key' => 'mailer.password', 'value' => '[redacted]']);

        $this->service->set('mailer.password', 'hunter2');
    }

    public function testSetKeepsOrdinaryValuesInTheAuditLog(): void
    {
        $this->auditLogService->expects($this->once())->method('logAction')
            ->with('setting.update', 'setting', 'site.name', ['key' => 'site.name', 'value' => 'New Name']);

        $this->service->set('site.name', 'New Name');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function secretKeyProvider(): iterable
    {
        yield 'declared' => ['mailer.password', true];
        yield 'token suffix' => ['api.token', true];
        yield 'secret suffix' => ['oauth.secret', true];
        yield 'key_json suffix' => ['google.key_json', true];
        yield 'plain key' => ['site.name', false];
        yield 'username' => ['mailer.username', false];
        yield 'suffix must be equal' => ['mailer.password_hint', false];
        yield 'only the last segment counts' => ['token.enabled', false];
    }

    #[DataProvider('secretKeyProvider')]
    public function testSecretKeyRule(string $key, bool $secret): void
    {
        $this->assertSame($secret, SettingsService::isSecretKey($key));
    }

    public function testGetEnabledLanguagesReturnsArray(): void
    {
        $this->settingsRepo->method('get')
            ->willReturnCallback(fn(string $key) => match ($key) {
                'system.enabled_languages' => 'en,ru,de',
                default => null,
            });

        $result = $this->service->getEnabledLanguages();

        $this->assertSame(['en', 'ru', 'de'], $result);
    }

    public function testGetEnabledLanguagesReturnsDefaultWhenNotSet(): void
    {
        $this->settingsRepo->method('get')->willReturn(null);

        $result = $this->service->getEnabledLanguages();

        $this->assertContains('en', $result);
    }

    public function testGetPrimaryLanguageReturnsConfiguredLanguage(): void
    {
        $this->settingsRepo->method('get')
            ->willReturnCallback(fn(string $key) => match ($key) {
                'system.enabled_languages' => 'en,ru,de',
                'system.primary_language' => 'en',
                default => null,
            });

        $this->assertSame('en', $this->service->getPrimaryLanguage());
    }

    public function testEnabledLanguagesDoNotDependOnTheDomain(): void
    {
        $this->settingsRepo->method('get')->willReturnCallback(fn(string $key) => match ($key) {
            'system.enabled_languages' => 'en, ru,de',
            'site.website_url' => 'https://dns.example.ru',
            default => null,
        });

        $this->assertSame(['en', 'ru', 'de'], $this->service->getEnabledLanguages());
    }

    public function testTheSiteDomainIsTheHostOfThePanelNotOfTheWebsite(): void
    {
        $this->settingsRepo->method('get')->willReturnCallback(fn(string $key) => match ($key) {
            'site.website_url' => 'https://www.example.org',
            default => null,
        });

        $this->assertSame('dns.example.com', $this->service->getSiteDomain());
    }

    public function testRegistrationIsOffUnlessTurnedOn(): void
    {
        $this->settingsRepo->method('get')->willReturn(null);

        $this->assertFalse($this->service->isRegistrationEnabled());
    }
}
