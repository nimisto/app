<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Dns\IdnNormalizer;
use App\Service\SettingsService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The panel's main Twig extension: the template-facing facade over settings and
 * date formatting. It owns no logic of its own.
 *
 * Filters: `user_time`, `user_date` (settings-driven, timezone-aware),
 * `dns_type_badge`, `idn` (ACE/punycode -> Unicode display of national domain
 * names). Functions: `setting`, `enabled_languages`, `primary_language`,
 * `site_domain`, `app_version`, `admin_user_url` (the admin edit URL of a user,
 * or null when the stored uuid cannot be routed). See getFilters()/getFunctions().
 *
 * @see SettingsService settings, enabled languages, primary language
 */
class AppExtension extends AbstractExtension
{
    public function __construct(
        private SettingsService $settingsService,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    private const TYPE_COLORS = [
        'A' => ['bg-blue-100', 'text-blue-700'],
        'AAAA' => ['bg-indigo-100', 'text-indigo-700'],
        'CNAME' => ['bg-purple-100', 'text-purple-700'],
        'ALIAS' => ['bg-purple-100', 'text-purple-700'],
        'DNAME' => ['bg-purple-100', 'text-purple-700'],
        'MX' => ['bg-yellow-100', 'text-yellow-800'],
        'TXT' => ['bg-gray-100', 'text-gray-600'],
        'NS' => ['bg-green-100', 'text-green-700'],
        'SRV' => ['bg-pink-100', 'text-pink-700'],
        'CAA' => ['bg-yellow-100', 'text-yellow-800'],
        'PTR' => ['bg-pink-100', 'text-pink-700'],
        'DS' => ['bg-red-100', 'text-red-700'],
        'TLSA' => ['bg-red-100', 'text-red-700'],
        'SOA' => ['bg-gray-100', 'text-gray-600'],
    ];

    public function getFilters(): array
    {
        return [
            new TwigFilter('user_time', $this->userTime(...)),
            new TwigFilter('user_date', $this->userDate(...)),
            new TwigFilter('dns_type_badge', $this->dnsTypeBadge(...), ['is_safe' => ['html']]),
            // ACE (punycode) -> Unicode for displaying national/IDN domain
            // names; storage and the API stay ACE. Safe no-op on ASCII input.
            new TwigFilter('idn', IdnNormalizer::toUnicode(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('setting', $this->getSetting(...)),
            new TwigFunction('enabled_languages', $this->getEnabledLanguages(...)),
            new TwigFunction('primary_language', $this->getPrimaryLanguage(...)),
            new TwigFunction('site_domain', $this->getSiteDomain(...)),
            new TwigFunction('app_version', $this->getAppVersion(...)),
            new TwigFunction('admin_user_url', $this->adminUserUrl(...)),
        ];
    }

    /**
     * The admin edit URL for a user, or **null** when the uuid cannot be routed.
     *
     * `admin_user_edit` constrains `{uuid}`, and `path()` throws when a value fails
     * that constraint – so a single corrupt `users.uuid` used to take down every
     * page that listed it, the dashboard included. Templates ask for the URL and
     * fall back to plain text when it is null, instead of each one repeating the
     * constraint.
     *
     * The generator is asked rather than the pattern re-tested, so the route stays
     * the only place the constraint is written down: widen or narrow the route and
     * this follows with no second definition to update.
     */
    public function adminUserUrl(?string $uuid): ?string
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }

        try {
            return $this->urlGenerator->generate('admin_user_edit', ['uuid' => $uuid]);
        } catch (\Symfony\Component\Routing\Exception\InvalidParameterException|\Symfony\Component\Routing\Exception\MissingMandatoryParametersException|\Symfony\Component\Routing\Exception\RouteNotFoundException) {
            return null;
        }
    }

    private ?string $cachedAppVersion = null;

    /**
     * Read the application's semver from the VERSION file at project root.
     * Used in schema.org SoftwareApplication.softwareVersion. Cached per-request.
     */
    public function getAppVersion(): string
    {
        if ($this->cachedAppVersion !== null) {
            return $this->cachedAppVersion;
        }

        $path = \dirname(__DIR__, 2) . '/VERSION';
        $raw = @file_get_contents($path);
        $this->cachedAppVersion = $raw !== false ? trim($raw) : '0.0.0';

        return $this->cachedAppVersion;
    }

    /**
     * `setting` function: reads an admin-configured setting value for templates,
     * returning $default when the key is unset.
     */
    public function getSetting(string $key, string $default = ''): string
    {
        return $this->settingsService->get($key, $default);
    }

    /**
     * @return list<string>
     */
    public function getEnabledLanguages(): array
    {
        return $this->settingsService->getEnabledLanguages();
    }

    /**
     * `primary_language` function: the instance's primary locale code, the one
     * whose `/{locale}` prefix may be hidden from URLs.
     */
    public function getPrimaryLanguage(): string
    {
        return $this->settingsService->getPrimaryLanguage();
    }

    /**
     * `site_domain` function: the bare hostname of the panel (e.g. `dns.example.com`),
     * for addresses built from it, such as the API on `api.`.
     */
    public function getSiteDomain(): string
    {
        return $this->settingsService->getSiteDomain();
    }

    /**
     * Format a datetime with timezone conversion.
     * If format is null, uses system date format setting with time.
     */
    public function userTime(string|\DateTimeImmutable|null $date, ?string $format = null, string $timezone = 'UTC', bool $showSeconds = false): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        if (is_string($date)) {
            try {
                $date = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
            } catch (\Exception) {
                return $date;
            }
        }

        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $tz = new \DateTimeZone('UTC');
        }

        // Use system date format if no specific format provided
        if ($format === null) {
            $dateFormat = $this->settingsService->get('appearance.date_format', 'Y-m-d');
            $timeFormat = $showSeconds ? 'H:i:s' : 'H:i';
            $format = $dateFormat . ' ' . $timeFormat;
        }

        return $date->setTimezone($tz)->format($format);
    }

    /**
     * Format a date (without time) with timezone conversion.
     * Uses system date format setting.
     */
    public function userDate(string|\DateTimeImmutable|null $date, string $timezone = 'UTC'): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        if (is_string($date)) {
            try {
                $date = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
            } catch (\Exception) {
                return $date;
            }
        }

        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $tz = new \DateTimeZone('UTC');
        }

        $format = $this->settingsService->get('appearance.date_format', 'Y-m-d');

        return $date->setTimezone($tz)->format($format);
    }

    /**
     * `dns_type_badge` filter: a coloured HTML badge for a DNS record type
     * (output is `is_safe=html`; the type is escaped).
     */
    public function dnsTypeBadge(string $type): string
    {
        $colors = self::TYPE_COLORS[$type] ?? ['bg-gray-100', 'text-gray-600'];

        return sprintf(
            '<span class="inline-flex items-center rounded-md %s px-2 py-1 text-xs font-medium %s">%s</span>',
            $colors[0],
            $colors[1],
            htmlspecialchars($type, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
        );
    }
}
