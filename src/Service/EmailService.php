<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Renders and sends every email: account lifecycle (welcome, verification,
 * password reset, suspension), removed zones, and administrator alerts
 * (NS-server health, generic system alert).
 *
 * Each message is a Twig template under `templates/emails/` with subjects from
 * the `emails` translation domain. User mail goes out in the recipient's
 * locale; admin alert mail has no per-user recipient, so it uses the instance
 * primary language (`system.primary_language`). The transport is the admin-configured SMTP relay (settings
 * `mailer.*`) when present, otherwise the framework mailer; in dev the DB
 * transport is bypassed (see `$useDbMailerConfig`). Every send attempt is
 * logged on the `mail` channel – see send().
 *
 * @see SettingsService runtime mailer config, site identity, alert recipients
 */
class EmailService
{
    /** Bytes kept of a subject in a log line. */
    private const LOGGED_FIELD_LIMIT = 512;

    private ?Mailer $dbMailer = null;
    private bool $dbMailerResolved = false;

    public function __construct(
        private MailerInterface $mailer,
        private Environment $twig,
        private TranslatorInterface $translator,
        private SettingsService $settingsService,
        #[Target('mail')]
        private LoggerInterface $mailLogger,
        private string $appMailFrom,
        private string $appUrl,
        // When false, the admin-configured SMTP transport (settings mailer.*)
        // is ignored and all mail goes through the framework mailer. Disabled
        // in dev (see when@dev in services.yaml) so that local/simulation runs
        // never deliver mail through a real SMTP relay and the dev mailbox
        // subscriber can capture every message.
        private bool $useDbMailerConfig = true,
    ) {
    }

    /**
     * Get base URL from settings, falling back to APP_URL env var.
     */
    private function getBaseUrl(): string
    {
        return rtrim($this->settingsService->get('site.website_url', '') ?: $this->appUrl, '/');
    }

    /** Welcome the new account holder right after registration, linking to their dashboard. */
    public function sendWelcomeEmail(string $toEmail, string $name, string $locale = 'en'): void
    {
        $dashboardUrl = $this->getBaseUrl() . '/';

        $subject = $this->translator->trans('email.welcome.subject', [], 'emails', $locale);

        $html = $this->twig->render('emails/welcome.html.twig', array_merge(
            $this->getCommonVariables($locale, $toEmail),
            [
                'name' => $name,
                'dashboard_url' => $dashboardUrl,
            ],
        ));

        $this->send($toEmail, $subject, $html);
    }

    /** Send the email-address confirmation link carrying the verification token. */
    public function sendVerificationEmail(string $toEmail, string $name, string $token, string $locale = 'en'): void
    {
        $verifyUrl = $this->getBaseUrl() . '/verify-email/' . $token;

        $subject = $this->translator->trans('email.verification.subject', [], 'emails', $locale);

        $html = $this->twig->render('emails/verification.html.twig', array_merge(
            $this->getCommonVariables($locale, $toEmail),
            [
                'name' => $name,
                'verify_url' => $verifyUrl,
            ],
        ));

        $this->send($toEmail, $subject, $html);
    }

    /** Send the password-reset link carrying the reset token, in response to a forgot-password request. */
    public function sendPasswordResetEmail(string $toEmail, string $name, string $token, string $locale = 'en'): void
    {
        $resetUrl = $this->getBaseUrl() . '/password/reset/' . $token;

        $subject = $this->translator->trans('email.password_reset.subject', [], 'emails', $locale);

        $html = $this->twig->render('emails/password_reset.html.twig', array_merge(
            $this->getCommonVariables($locale, $toEmail),
            [
                'name' => $name,
                'reset_url' => $resetUrl,
            ],
        ));

        $this->send($toEmail, $subject, $html);
    }

    /** Inform the customer that their account has been suspended, pointing them to support. */
    public function sendAccountSuspended(string $toEmail, string $name, string $locale = 'en'): void
    {
        $subject = $this->translator->trans('email.account_suspended.subject', [], 'emails', $locale);

        $html = $this->twig->render('emails/account_suspended.html.twig', array_merge(
            $this->getCommonVariables($locale, $toEmail),
            [
                'name' => $name,
                'support_url' => $this->getBaseUrl(),
            ],
        ));

        $this->send($toEmail, $subject, $html);
    }

    /**
     * Zone lifecycle: DNS zones removed from the name servers (pending data deletion).
     *
     * @param list<string> $domains
     */
    public function sendZonesRemovedNotice(
        string $toEmail,
        string $name,
        array $domains,
        string $locale = 'en',
    ): void {
        $subject = $this->translator->trans('email.zones_removed.subject', [], 'emails', $locale);

        $html = $this->twig->render('emails/zones_removed.html.twig', array_merge(
            $this->getCommonVariables($locale, $toEmail),
            [
                'name' => $name,
                'zone_count' => count($domains),
            ],
        ));

        $this->send($toEmail, $subject, $html);
    }

    /** Confirm to the customer that their suspended account has been reactivated, linking to login. */
    public function sendAccountReactivated(string $toEmail, string $name, string $locale = 'en'): void
    {
        $subject = $this->translator->trans('email.account_reactivated.subject', [], 'emails', $locale);

        $html = $this->twig->render('emails/account_reactivated.html.twig', array_merge(
            $this->getCommonVariables($locale, $toEmail),
            [
                'name' => $name,
                'login_url' => $this->getBaseUrl() . '/login',
            ],
        ));

        $this->send($toEmail, $subject, $html);
    }

    /**
     * Alert the admin address that one or more NS servers' PowerDNS API became
     * unreachable. Recipient: see resolveAlertEmail(). Admin-facing – sent in the instance primary language (`system.primary_language`, default English) via alertLocale().
     *
     * @param list<array{server: array<string, mixed>, error: ?string, consecutive_failures: int}> $downServers
     * @throws \RuntimeException when servers are down but no alert recipient is configured
     */
    public function sendNsServerHealthAlert(array $downServers): void
    {
        if ($downServers === []) {
            return;
        }

        $toEmail = $this->resolveAlertEmail();

        if ($toEmail === '') {
            throw new \RuntimeException('No alerts email configured (alerts.email / site.support_email).');
        }

        $locale = $this->alertLocale();
        $subject = $this->translator->trans(
            'email.ns_server_health.subject',
            ['%count%' => count($downServers)],
            'emails',
            $locale,
        );

        $html = $this->twig->render('emails/ns_server_health_alert.html.twig', array_merge(
            $this->getCommonVariables($locale, $toEmail),
            [
                'down_servers' => $downServers,
                'checked_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s') . ' UTC',
            ],
        ));

        $this->send($toEmail, $subject, $html);
    }

    /**
     * Resolve the address that receives operational alerts (health checks
     * and failed background jobs). Single source of truth: the admin
     * `alerts.email` setting, falling back to the support email.
     */
    public function resolveAlertEmail(): string
    {
        return $this->settingsService->get('alerts.email', '')
            ?: $this->settingsService->get('site.support_email', '');
    }

    /**
     * Locale for operational alert emails. They go to a configured address with
     * no associated user, so there's no per-recipient locale: use the instance
     * primary language (`system.primary_language`), falling back to English.
     */
    public function alertLocale(): string
    {
        return $this->settingsService->get('system.primary_language', '') ?: 'en';
    }

    /**
     * Send a generic operational alert to the configured alerts address.
     * Admin-facing – sent in the instance primary language (`system.primary_language`,
     * default English) via alertLocale(). Callers pass already-translated strings;
     * each item renders as a red card with a label and monospace detail lines.
     *
     * @param list<array{label: string, lines: list<string>}> $items
     * @throws \RuntimeException when no alert recipient is configured
     */
    public function sendSystemAlert(string $subject, string $heading, string $intro, array $items): void
    {
        $toEmail = $this->resolveAlertEmail();

        if ($toEmail === '') {
            throw new \RuntimeException('No alerts email configured (alerts.email / site.support_email).');
        }

        $locale = $this->alertLocale();

        $html = $this->twig->render('emails/system_alert.html.twig', array_merge(
            $this->getCommonVariables($locale, $toEmail),
            [
                'heading' => $heading,
                'intro' => $intro,
                'items' => $items,
                'checked_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s') . ' UTC',
            ],
        ));

        $this->send($toEmail, $subject, $html);
    }

    /**
     * Get common variables for all email templates.
     *
     * @return array<string, string>
     */
    private function getCommonVariables(string $locale, string $recipientEmail): array
    {
        return [
            'locale' => $locale,
            'app_url' => $this->getBaseUrl(),
            'recipient_email' => $recipientEmail,
            'site_name' => $this->settingsService->get('site.name', 'Nimisto'),
            'support_email' => $this->settingsService->get('site.support_email', ''),
            'website_url' => $this->getBaseUrl(),
            'company_name' => $this->settingsService->get('site.company_name', ''),
            'company_address' => $this->settingsService->get('site.company_address', ''),
            'current_year' => date('Y'),
        ];
    }

    /**
     * The one path every message leaves by. Stamps its own Message-ID and writes
     * one line per attempt to the `mail` log channel (`var/log/mail.log`), so a
     * "the email never came" question is answered by recipient, subject and the
     * Message-ID the relay and the recipient's headers carry.
     *
     * @throws \Throwable whatever the mailer throws, after logging it
     */
    private function send(string $to, string $subject, string $html): void
    {
        $context = ['to' => $to, 'subject' => mb_strcut($subject, 0, self::LOGGED_FIELD_LIMIT)];

        // Building the message is inside the try too: a malformed address
        // setting fails in ->to() and still leaves a log line.
        try {
            $email = (new Email())
                ->from($this->resolveFromAddress())
                ->to($to)
                ->subject($subject)
                ->html($html);

            $messageId = $email->generateMessageId();
            $email->getHeaders()->addIdHeader('Message-ID', $messageId);
            $context['message_id'] = $messageId;

            $this->resolveMailer()->send($email);
        } catch (\Throwable $e) {
            $this->logMail('error', 'Email not sent', $context + ['error' => $e->getMessage()]);

            throw $e;
        }

        $this->logMail('info', 'Email sent', $context);
    }

    /**
     * Write to the `mail` channel without letting a logging failure escape: by
     * the time the success line is written the message is already out, and an
     * unwritable log file must not turn that into an exception for the caller
     * (a password reset answering 500 for an email that was delivered).
     *
     * @param 'info'|'error'       $level
     * @param array<string, mixed> $context
     */
    private function logMail(string $level, string $message, array $context): void
    {
        try {
            $this->mailLogger->log($level, $message, $context);
        } catch (\Throwable) {
            // Nothing to fall back to: the log is the thing that failed.
        }
    }

    private function resolveFromAddress(): Address|string
    {
        $fromAddress = $this->settingsService->get('mailer.from_address', '');

        if ($fromAddress !== '') {
            $fromName = $this->settingsService->get('mailer.from_name', '');

            return $fromName !== '' ? new Address($fromAddress, $fromName) : $fromAddress;
        }

        return $this->appMailFrom;
    }

    /**
     * Whether outgoing mail is delivered through the admin-configured SMTP relay
     * (settings `mailer.*`) rather than the framework transport. True only when the
     * DB relay is enabled for this environment (`$useDbMailerConfig` – on in prod
     * and dev, off in test) and a `mailer.host` is set. Lets callers that guard
     * against real delivery detect the DB relay,
     * which the framework `MAILER_DSN` does not describe.
     */
    public function usesDbSmtp(): bool
    {
        return $this->useDbMailerConfig && $this->settingsService->get('mailer.host', '') !== '';
    }

    private function resolveMailer(): MailerInterface
    {
        if (!$this->useDbMailerConfig) {
            return $this->mailer;
        }

        if ($this->dbMailerResolved) {
            return $this->dbMailer ?? $this->mailer;
        }

        $this->dbMailerResolved = true;

        $host = $this->settingsService->get('mailer.host', '');

        if ($host === '') {
            return $this->mailer;
        }

        $port = $this->settingsService->get('mailer.port', '587');
        $encryption = $this->settingsService->get('mailer.encryption', 'tls');
        $verifyPeer = $this->settingsService->get('mailer.verify_peer', '1');
        $username = $this->settingsService->get('mailer.username', '');
        $password = $this->settingsService->get('mailer.password', '');

        $transport = Transport::fromDsn(self::smtpDsn($host, $port, $encryption, $username, $password, $verifyPeer !== '0'));
        $this->dbMailer = new Mailer($transport);

        return $this->dbMailer;
    }

    /**
     * The transport DSN for the SMTP settings of the panel. With `tls` the server must
     * offer STARTTLS: without the demand, whoever strips the offer reads the password.
     *
     * @param string $encryption `ssl` (TLS from the start), `tls` (STARTTLS) or `none`
     */
    public static function smtpDsn(string $host, string $port, string $encryption, string $username, string $password, bool $verifyPeer): string
    {
        $login = $username === '' ? '' : rawurlencode($username) . ($password === '' ? '' : ':' . rawurlencode($password)) . '@';
        $query = http_build_query(array_filter([
            'require_tls' => $encryption === 'tls' ? 'true' : null,
            'verify_peer' => $verifyPeer ? null : '0',
        ], static fn (?string $v): bool => $v !== null));

        return ($encryption === 'ssl' ? 'smtps' : 'smtp') . '://' . $login . $host . ':' . $port . ($query === '' ? '' : '?' . $query);
    }
}
