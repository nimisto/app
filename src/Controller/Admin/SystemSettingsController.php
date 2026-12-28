<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Service\EmailService;
use App\Service\PasswordPolicyService;
use App\Service\SettingsService;
use App\Validator\ValidationHelper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Panel UI for global system settings: the `/admin/settings` route group – a
 * tabbed editor over the `settings` store, one section per tab (general,
 * localization, email, accounts, appearance), plus an AJAX SMTP test. Section
 * slugs are whitelisted (`SECTION_PATTERN`) for routing; each section owns a
 * fixed key list (`SECTIONS`) with defaults and checkbox/password rules. The
 * mailer password is preserved when submitted blank; the localization tab
 * rebuilds `system.enabled_languages` from per-language checkboxes and forces the
 * primary language into that list. Operator-only (`^/admin` firewall +
 * `ROLE_ADMIN`).
 *
 * @see \App\Service\SettingsService the persisted settings store
 */
#[IsGranted('ROLE_ADMIN')]
class SystemSettingsController extends AbstractController
{
    private const ALL_LANGUAGES = ['en', 'ru', 'de', 'tr', 'es', 'cs', 'pl', 'fr', 'it'];

    /**
     * Whitelist of section slugs, used both for routing requirements and to map
     * each settings page to the keys it owns.
     */
    private const SECTION_PATTERN = 'general|localization|email|accounts|appearance';

    /**
     * @var array<string, string[]>
     */
    private const SECTIONS = [
        'general' => [
            'site.name',
            'site.support_email',
            'alerts.email',
            'site.website_url',
            'site.company_name',
            'site.company_address',
            'system.maintenance_mode',
        ],
        'localization' => [
            'system.enabled_languages',
            'system.primary_language',
        ],
        'email' => [
            'mailer.from_address',
            'mailer.from_name',
            'mailer.host',
            'mailer.port',
            'mailer.encryption',
            'mailer.verify_peer',
            'mailer.username',
            'mailer.password',
        ],
        'accounts' => [
            'registration.enabled',
            'registration.email_verification',
            PasswordPolicyService::BREACH_CHECK_SETTING,
            'zone.delete_dns_after_days',
            'zone.delete_data_after_days',
        ],
        'appearance' => [
            'pagination.items_per_page',
            'appearance.date_format',
        ],
    ];

    private const CHECKBOX_KEYS = [
        'system.maintenance_mode',
        'mailer.verify_peer',
        'registration.enabled',
        'registration.email_verification',
        PasswordPolicyService::BREACH_CHECK_SETTING,
    ];

    private const DEFAULTS = [
        'system.maintenance_mode' => '0',
        'system.enabled_languages' => 'en,ru,de,tr,es,cs,pl,fr,it',
        'system.primary_language' => 'en',
        'site.name' => 'Nimisto',
        'site.support_email' => '',
        'alerts.email' => '',
        'site.website_url' => '',
        'site.company_name' => '',
        'site.company_address' => '',
        'pagination.items_per_page' => '25',
        'appearance.date_format' => 'Y-m-d',
        'mailer.from_address' => '',
        'mailer.from_name' => '',
        'mailer.host' => '',
        'mailer.port' => '587',
        'mailer.encryption' => 'tls',
        'mailer.verify_peer' => '1',
        'mailer.username' => '',
        'mailer.password' => '',
        'registration.enabled' => '0',
        'registration.email_verification' => '1',
        PasswordPolicyService::BREACH_CHECK_SETTING => '1',
        'zone.delete_dns_after_days' => '7',
        'zone.delete_data_after_days' => '0',
    ];

    public function __construct(
        private SettingsService $settingsService,
    ) {
    }

    /** Redirect the bare settings URL to the general section. */
    #[Route('/admin/settings', name: 'admin_settings', methods: ['GET'])]
    public function index(): Response
    {
        return $this->redirectToRoute('admin_settings_section', ['section' => 'general']);
    }

    /**
     * Render one settings section. All known keys are loaded (defaults filled in)
     * so the shared template can show any section; `section` (route-whitelisted)
     * picks which tab renders.
     */
    #[Route('/admin/settings/{section}', name: 'admin_settings_section', methods: ['GET'], requirements: ['section' => self::SECTION_PATTERN])]
    public function section(string $section): Response
    {
        $allSettings = $this->settingsService->getAll();
        $settings = [];

        foreach (self::DEFAULTS as $key => $default) {
            $settings[$key] = $allSettings[$key] ?? $default;
        }

        return $this->render('admin/settings/section.html.twig', [
            'section' => $section,
            'settings' => $settings,
        ]);
    }

    /**
     * Persist one section. Validates the `admin_settings` CSRF token and the
     * section-specific rules (`validateSection`); on error it flashes each
     * message and redirects without writing. Localization is saved by
     * `saveLocalization()`, every other section key-by-key via `saveKey()`.
     */
    #[Route('/admin/settings/{section}', name: 'admin_settings_update', methods: ['POST'], requirements: ['section' => self::SECTION_PATTERN])]
    public function update(string $section, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_settings', $request->getPayload()->getString('_csrf_token'))) {
            $this->addFlash('error', 'auth.invalid_csrf');

            return $this->redirectToRoute('admin_settings_section', ['section' => $section]);
        }

        $errors = $this->validateSection($section, $request);

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('admin_settings_section', ['section' => $section]);
        }

        if ($section === 'localization') {
            $this->saveLocalization($request);
        } else {
            foreach (self::SECTIONS[$section] as $key) {
                $this->saveKey($key, $request);
            }
        }

        $this->addFlash('success', 'admin.settings.updated');

        return $this->redirectToRoute('admin_settings_section', ['section' => $section]);
    }

    /**
     * Persist a single setting key from the request, applying checkbox and
     * password-preservation rules.
     */
    private function saveKey(string $key, Request $request): void
    {
        $paramName = str_replace('.', '_', $key);

        if (in_array($key, self::CHECKBOX_KEYS, true)) {
            $this->settingsService->set($key, $request->getPayload()->has($paramName) ? '1' : '0');

            return;
        }

        $value = $request->getPayload()->getString($paramName);

        // The stored password belongs to the stored server: with another host it has to be entered again.
        if ($key === 'mailer.host' && $value !== $this->settingsService->get('mailer.host', '')) {
            $this->settingsService->set('mailer.password', '');
        }

        // Password fields: preserve existing value if submitted empty
        if ($key === 'mailer.password' && $value === '') {
            return;
        }

        $this->settingsService->set($key, $value);
    }

    /**
     * Persist the localization section: enabled languages are rebuilt from the
     * individual checkboxes and the primary language is forced into that list.
     */
    private function saveLocalization(Request $request): void
    {
        $enabledLanguages = [];
        foreach (self::ALL_LANGUAGES as $lang) {
            if ($request->getPayload()->has('lang_' . $lang)) {
                $enabledLanguages[] = $lang;
            }
        }

        // At least one language must be enabled
        if ($enabledLanguages === []) {
            $enabledLanguages = ['en'];
        }

        // Ensure primary language is in the enabled list
        $primaryLanguage = $request->getPayload()->getString('system_primary_language', 'en');
        if (!in_array($primaryLanguage, $enabledLanguages, true)) {
            $primaryLanguage = $enabledLanguages[0];
        }

        $this->settingsService->set('system.enabled_languages', implode(',', $enabledLanguages));
        $this->settingsService->set('system.primary_language', $primaryLanguage);
    }

    /**
     * @return string[] Validation errors
     */
    private function validateSection(string $section, Request $request): array
    {
        return match ($section) {
            'general' => $this->validateGeneral($request),
            'email' => $this->validateEmail($request),
            'accounts' => $this->validateAccounts($request),
            'appearance' => $this->validateAppearance($request),
            default => [],
        };
    }

    /**
     * @return string[]
     */
    private function validateGeneral(Request $request): array
    {
        $errors = [];

        $siteName = trim($request->getPayload()->getString('site_name'));
        if ($siteName !== '' && mb_strlen($siteName) > 100) {
            $errors[] = 'admin.settings.site_name_too_long';
        }

        $supportEmail = trim($request->getPayload()->getString('site_support_email'));
        if ($supportEmail !== '' && !ValidationHelper::isValidEmail($supportEmail)) {
            $errors[] = 'admin.settings.support_email_invalid';
        }

        $alertsEmail = trim($request->getPayload()->getString('alerts_email'));
        if ($alertsEmail !== '' && !ValidationHelper::isValidEmail($alertsEmail)) {
            $errors[] = 'admin.settings.alerts_email_invalid';
        }

        $websiteUrl = trim($request->getPayload()->getString('site_website_url'));
        if ($websiteUrl !== '' && !ValidationHelper::isValidUrl($websiteUrl)) {
            $errors[] = 'admin.settings.website_url_invalid';
        }

        return $errors;
    }

    /**
     * @return string[]
     */
    private function validateEmail(Request $request): array
    {
        $errors = [];

        $mailerFrom = trim($request->getPayload()->getString('mailer_from_address'));
        if ($mailerFrom !== '' && !ValidationHelper::isValidEmail($mailerFrom)) {
            $errors[] = 'admin.settings.mailer_from_invalid';
        }

        $mailerPort = $request->getPayload()->getString('mailer_port');
        if ($mailerPort !== '') {
            $port = (int) $mailerPort;
            if (!ValidationHelper::isValidPort($port)) {
                $errors[] = 'admin.settings.mailer_port_invalid';
            }
        }

        return $errors;
    }

    /**
     * @return string[]
     */
    private function validateAppearance(Request $request): array
    {
        $errors = [];

        $itemsPerPage = $request->getPayload()->getString('pagination_items_per_page');
        if ($itemsPerPage !== '') {
            $items = (int) $itemsPerPage;
            if ($items < 5 || $items > 100) {
                $errors[] = 'admin.settings.items_per_page_invalid';
            }
        }

        return $errors;
    }

    /**
     * Both periods are required. The DNS period starts at one day: zero would let
     * the next nightly run remove the zones of an account suspended by mistake,
     * and neither the records nor the DNSSEC keys can be restored.
     *
     * @return string[]
     */
    private function validateAccounts(Request $request): array
    {
        $errors = [];

        $deleteDnsAfterDays = $request->getPayload()->getString('zone_delete_dns_after_days');
        if (!ctype_digit($deleteDnsAfterDays) || (int) $deleteDnsAfterDays < 1 || (int) $deleteDnsAfterDays > 365) {
            $errors[] = 'admin.settings.delete_dns_days_invalid';
        }

        $deleteDataAfterDays = $request->getPayload()->getString('zone_delete_data_after_days');
        if (!ctype_digit($deleteDataAfterDays) || (int) $deleteDataAfterDays > 365) {
            $errors[] = 'admin.settings.delete_data_days_invalid';
        }

        return $errors;
    }

    /**
     * AJAX SMTP test. Builds a DSN from the posted host/port/encryption/username
     * (a blank password falls back to the stored one, for the stored host only), opens and closes the
     * SMTP transport, and returns `{success}` or `{success:false, error}` as JSON.
     * The posted `verify_peer` flag mirrors the settings checkbox: when `'0'` the
     * DSN gets `verify_peer=0` so the test uses the same relaxed TLS-certificate
     * verification the runtime relay will. Any `\Throwable` is caught into the JSON
     * error – never propagates.
     */
    #[Route('/admin/settings/test-smtp', name: 'admin_settings_test_smtp', methods: ['POST'])]
    public function testSmtp(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('admin_test_smtp', $request->getPayload()->getString('_csrf_token'))) {
            return $this->json(['success' => false, 'error' => 'Invalid CSRF token.']);
        }

        $host = $request->getPayload()->getString('host');
        $port = $request->getPayload()->getString('port', '587');
        $encryption = $request->getPayload()->getString('encryption', 'tls');
        $verifyPeer = $request->getPayload()->getString('verify_peer', '1');
        $username = $request->getPayload()->getString('username');
        $password = $request->getPayload()->getString('password');

        if ($host === '') {
            return $this->json(['success' => false, 'error' => 'SMTP host is required.']);
        }

        // The stored password goes to the stored server only, never to a host typed into the form.
        if ($password === '' && $host === $this->settingsService->get('mailer.host', '')) {
            $password = $this->settingsService->get('mailer.password', '');
        }

        $dsn = EmailService::smtpDsn($host, $port, $encryption, $username, $password, $verifyPeer !== '0');

        try {
            $transport = Transport::fromDsn($dsn);

            if ($transport instanceof SmtpTransport) {
                $transport->start();
                $transport->stop();
            }

            return $this->json(['success' => true]);
        } catch (\Throwable $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()]);
        }
    }
}
