<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\SettingsRepository;

/**
 * Central read/write store for runtime platform settings: the `settings`
 * key/value table surfaced as typed accessors plus the higher-level locale and
 * site-identity contract the rest of the app reads. Every
 * panel, controller, Twig helper and cron that needs an admin-configured value
 * (SMTP, enabled languages, site URL, appearance) goes through
 * here, so this is the most widely consumed service in the codebase.
 *
 * Keys are free-form dotted strings stored as text; the canonical admin-managed
 * set, their grouping and defaults live in the admin editor, not here. Each
 * read passes a caller-supplied default, so an absent key never fails.
 *
 * @see SettingsRepository the backing `settings` table store
 * @see \App\Controller\Admin\SystemSettingsController admin editor + DEFAULTS/SECTIONS contract
 */
class SettingsService
{
    /** What the audit log records instead of the value of a secret key (see isSecretKey()). */
    public const REDACTED = '[redacted]';

    /** Declared secrets: keys that are secret whatever their name says. */
    private const SECRET_KEYS = ['mailer.password'];

    /** A key whose last dotted segment equals one of these holds a secret. */
    private const SECRET_KEY_SUFFIXES = ['password', 'secret', 'token', 'key_json'];

    public function __construct(
        private SettingsRepository $settingsRepository,
        private AuditLogService $auditLogService,
        private string $appUrl,
    ) {
    }

    /**
     * Reads a setting as a string, returning $default when the key is absent.
     */
    public function get(string $key, string $default = ''): string
    {
        return $this->settingsRepository->get($key) ?? $default;
    }

    /**
     * Reads a setting cast to int (absent key returns $default).
     */
    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->settingsRepository->get($key);

        return $value !== null ? (int) $value : $default;
    }

    /**
     * Reads a setting as a bool. Truthy values are `1`, `true`, `yes`, `on`
     * (case-insensitive); anything else is false; an absent key returns $default.
     */
    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->settingsRepository->get($key);

        if ($value === null) {
            return $default;
        }

        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Reads a setting cast to float (absent key returns $default).
     */
    public function getFloat(string $key, float $default = 0.0): float
    {
        $value = $this->settingsRepository->get($key);

        return $value !== null ? (float) $value : $default;
    }

    /**
     * Alias of get(): reads a setting as a string with a fallback default.
     */
    public function getString(string $key, string $default = ''): string
    {
        return $this->get($key, $default);
    }

    /**
     * Persists a setting value and writes a `setting.update` audit-log entry.
     * Values are always stored as strings (booleans as `'0'`/`'1'`, etc.).
     *
     * The audit entry carries the key and the value, except for a secret key
     * (isSecretKey()), whose value is logged as REDACTED: the audit log is read
     * on the admin activity screen and travels with every database dump, so a
     * secret must never reach it. The stored setting itself is unchanged.
     */
    public function set(string $key, string $value): void
    {
        $this->settingsRepository->set($key, $value);

        $this->auditLogService->logAction('setting.update', 'setting', $key, [
            'key' => $key,
            'value' => self::isSecretKey($key) ? self::REDACTED : $value,
        ]);
    }

    /**
     * Whether a setting key holds a secret whose value must stay out of the
     * audit log. The rule is by name, so a future secret setting is covered
     * without touching this class: the last dotted segment equals `password`,
     * `secret`, `token` or `key_json` (`mailer.password`, `x.token`; not
     * `mailer.password_hint`, not `token.enabled`). SECRET_KEYS declares the
     * secrets whose name does not say so.
     */
    public static function isSecretKey(string $key): bool
    {
        if (in_array($key, self::SECRET_KEYS, true)) {
            return true;
        }

        $dot = strrpos($key, '.');
        $lastSegment = $dot === false ? $key : substr($key, $dot + 1);

        return in_array($lastSegment, self::SECRET_KEY_SUFFIXES, true);
    }

    /**
     * The UI languages an administrator enabled (`system.enabled_languages`),
     * `en` when the list is empty.
     *
     * @return list<string>
     */
    public function getEnabledLanguages(): array
    {
        $value = $this->get('system.enabled_languages', 'en,ru,de,tr,es,cs,pl,fr,it');
        $languages = array_values(array_filter(array_map('trim', explode(',', $value))));

        return $languages === [] ? ['en'] : $languages;
    }

    /**
     * Whether visitors may create accounts themselves (`registration.enabled`).
     * Off unless an administrator turns it on: by default the administrator
     * creates the users.
     */
    public function isRegistrationEnabled(): bool
    {
        return $this->getBool('registration.enabled', false);
    }

    /**
     * Alias of getPrimaryLanguage(): the default UI language.
     */
    public function getDefaultLanguage(): string
    {
        return $this->getPrimaryLanguage();
    }

    /**
     * The primary UI language (`system.primary_language`, default `en`),
     * guaranteed to be a member of getEnabledLanguages() - falls back to the
     * first enabled locale if the configured primary is not enabled.
     */
    public function getPrimaryLanguage(): string
    {
        $primary = $this->get('system.primary_language', 'en');
        $enabled = $this->getEnabledLanguages();

        // Ensure primary language is in the enabled list
        if (!in_array($primary, $enabled, true)) {
            return $enabled[0];
        }

        return $primary;
    }

    /**
     * Returns the configured website base URL without trailing slash.
     * Example: "https://dns.example.com"
     */
    public function getWebsiteUrl(): string
    {
        return rtrim($this->get('site.website_url', ''), '/');
    }

    /**
     * The host this installation answers on (e.g. `dns.example.com`), from
     * `APP_URL`; the API and the CLI installer live on `api.` and `get.` below it.
     *
     * Not `site.website_url`: that one is the link in mails and may name another site.
     */
    public function getSiteDomain(): string
    {
        return parse_url($this->appUrl, \PHP_URL_HOST) ?: '';
    }

    /**
     * Every setting as a key => value map (raw string values), for the admin
     * editor.
     *
     * @return array<string, mixed> `settings.key` => `settings.value`
     */
    public function getAll(): array
    {
        return $this->settingsRepository->getAll();
    }
}
