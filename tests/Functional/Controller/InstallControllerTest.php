<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Controller\Public\InstallController;
use App\Repository\SettingsRepository;
use App\Service\AuditLogService;
use App\Service\SettingsService;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * The CLI installer is piped into a shell, so what it is rendered with matters.
 */
final class InstallControllerTest extends FunctionalTestCase
{
    public function testAGuestGetsAScriptThatPointsAtThisPanel(): void
    {
        // The website of the operator may be another host than the panel.
        $this->givenSetting('site.website_url', 'https://www.example.org');
        $host = parse_url((string) $_SERVER['APP_URL'], \PHP_URL_HOST);

        $this->client->request('GET', '/cli');

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'text/plain; charset=utf-8');
        $script = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString("HOST=\"get.$host\"", $script);
        $this->assertStringContainsString("--api-url https://api.$host/v1", $script);
        $this->assertStringNotContainsString('example.org', $script);
        $this->assertStringNotContainsString('%site_domain%', $script);
    }

    #[DataProvider('unusableAppUrls')]
    public function testAnAppUrlWithoutAHostnameServesNoScript(string $appUrl): void
    {
        $settings = new SettingsService(
            static::getContainer()->get(SettingsRepository::class),
            static::getContainer()->get(AuditLogService::class),
            $appUrl,
        );
        $controller = new InstallController(
            static::getContainer()->getParameter('kernel.project_dir') . '/templates/public/install/cli.sh',
            '/nonexistent',
            $settings,
        );

        $this->expectException(ServiceUnavailableHttpException::class);
        $controller->cli();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableAppUrls(): iterable
    {
        yield 'command substitution' => ['https://a$(id).example'];
        yield 'quote' => ['https://a".example'];
        yield 'IPv6 literal' => ['https://[2001:db8::1]'];
        yield 'IPv4 address, before DNS is ready' => ['https://203.0.113.7'];
        yield 'empty' => [''];
    }
}
