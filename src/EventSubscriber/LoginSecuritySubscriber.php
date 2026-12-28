<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Repository\LoginAttemptRepository;
use App\Repository\UserRepository;
use App\Service\AuditLogService;
use App\Service\NotificationService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Per-account brute-force defence and login audit. On CheckPassportEvent
 * (priority 512) it rejects authentication for an email that has crossed the
 * recent-failure threshold regardless of source IP – the second, table-backed
 * (`login_attempts`) mechanism that closes the IP-rotation gap left by the
 * firewall's email+IP `login_throttling`. On login failure/success it records a
 * `login_attempts` row and an audit-log entry, and on crossing the threshold
 * also sends the owner a security notification. Identifier check is email-only,
 * so API-key auth (numeric id) is unaffected.
 *
 * @see \App\Repository\LoginAttemptRepository the attempt store and recent-failure count
 */
class LoginSecuritySubscriber implements EventSubscriberInterface
{
    private const LOCKOUT_THRESHOLD = 5;

    public function __construct(
        private LoginAttemptRepository $loginAttemptRepository,
        private UserRepository $userRepository,
        private AuditLogService $auditLogService,
        private NotificationService $notificationService,
        private TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckPassportEvent::class => ['onCheckPassport', 512],
            LoginFailureEvent::class => 'onLoginFailure',
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    /**
     * Real per-account lockout. Once an email crosses the failure threshold
     * within the recent window, reject further attempts regardless of source IP
     * (the firewall throttle is email + IP scoped, so IP rotation evades it).
     * Scoped to email identifiers so API-key auth (numeric id) is unaffected.
     *
     * @throws CustomUserMessageAuthenticationException when the email is locked out
     */
    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();

        if (!$passport->hasBadge(UserBadge::class)) {
            return;
        }

        $identifier = $passport->getBadge(UserBadge::class)->getUserIdentifier();

        if (!str_contains($identifier, '@')) {
            return;
        }

        if ($this->loginAttemptRepository->countRecentFailedByEmail($identifier) >= self::LOCKOUT_THRESHOLD) {
            // Translated here, not passed through as a key: the login template
            // renders an authentication error in the `security` domain, which
            // cannot resolve a `messages`-domain key, so a key would surface raw.
            throw new CustomUserMessageAuthenticationException(
                $this->translator->trans('common.rate_limit_exceeded')
            );
        }
    }

    /**
     * Records a failed `login_attempts` row and audit entry; on crossing the
     * lockout threshold also notifies the account owner and audits the lockout.
     */
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        // Trimmed like the authenticator does, or the lockout would count another string.
        $email = trim($request->getPayload()->getString('_email', ''));
        $ip = $request->getClientIp() ?? '0.0.0.0';
        $userAgent = $request->headers->get('User-Agent');

        if ($email === '') {
            return;
        }

        $this->loginAttemptRepository->create([
            'email' => $email,
            'ip_address' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 512) : null,
            'success' => 0,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);

        $user = $this->userRepository->findByEmail($email);
        $userId = $user !== null ? (int) $user['id'] : null;

        $this->auditLogService->log(
            $userId,
            'login_failed',
            'user',
            $userId !== null ? (string) $userId : null,
            ['email' => $email, 'ip' => $ip],
            $ip,
            $userAgent,
        );

        $failedCount = $this->loginAttemptRepository->countRecentFailedByEmail($email);

        if ($failedCount >= self::LOCKOUT_THRESHOLD && $userId !== null) {
            $locale = $user['language'] ?? 'en';
            $this->notificationService->notify(
                $userId,
                'security',
                $this->translator->trans('security.lockout.notification_title', [], 'messages', $locale),
                $this->translator->trans('security.lockout.notification_message', ['%ip%' => $ip], 'messages', $locale),
            );

            $this->auditLogService->log(
                $userId,
                'account_locked',
                'user',
                (string) $userId,
                ['email' => $email, 'ip' => $ip, 'failed_attempts' => $failedCount],
                $ip,
                $userAgent,
            );
        }
    }

    /**
     * Records a successful `login_attempts` row and a `login.success` audit
     * entry for the authenticated email.
     */
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        // Trimmed like the authenticator does, or the lockout would count another string.
        $email = trim($request->getPayload()->getString('_email', ''));
        $ip = $request->getClientIp() ?? '0.0.0.0';
        $userAgent = $request->headers->get('User-Agent');

        if ($email === '') {
            return;
        }

        $this->loginAttemptRepository->create([
            'email' => $email,
            'ip_address' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 512) : null,
            'success' => 1,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);

        $user = $this->userRepository->findByEmail($email);
        $userId = $user !== null ? (int) $user['id'] : null;

        $this->auditLogService->log(
            $userId,
            'login.success',
            'user',
            $userId !== null ? (string) $userId : null,
            ['email' => $email, 'ip' => $ip],
            $ip,
            $userAgent,
        );
    }
}
