<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AuditLogService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authenticator for the `compat` firewall (`^/dnsmgr`), the ISPmanager
 * DNSmanager-compatible login channel. ISPmanager builds differ in how they carry
 * authentication, so this authenticator accepts every DNSmanager style, but in all
 * cases the only valid credential is the dedicated integration credential - never the
 * nimisto account email + password. The request may present:
 *
 * - **dedicated compat credential** – a non-email `compat_username` plus a secret,
 *   carried as `authinfo=username:secret` (or `username`/`password` / the `func=auth`
 *   login fields); the secret is verified against the stored HMAC-SHA256 hash. This is
 *   generated in Account -> Integrations, and its login has no `@` so ISPmanager can
 *   edit/delete the connection. A username that is not a known `compat_username` is
 *   rejected, so the account password is never an accepted compat login;
 * - **opaque token** issued on `func=auth` and replayed either as the `auth`
 *   parameter or as the `nimisto_compat` cookie – resolved via {@see CompatSessionStore}.
 *
 * On `func=auth` the {@see \App\Controller\Api\Compat\CompatController} additionally
 * issues that token (returned as the DNSmanager `<auth id>` and set as the cookie).
 * The opt-in (`compat_access_enabled`) and optional IP pin (`compat_allowed_ip`) are
 * re-checked on every request so revocation takes effect immediately; the channel
 * deliberately bypasses 2FA, so it is off by default. Successful and failed
 * `func=auth` logins are written to the audit log. This is the legacy-channel
 * counterpart to the API exemplar {@see ApiKeyAuthenticator}.
 *
 * @see CompatEntryPoint 401 response for unauthenticated compat requests
 * @see CompatSessionStore opaque token store backing the `auth` parameter / cookie
 * @see AuditLogService records compat auth success/failure
 * @see User::isCompatAccessEnabled() the per-account opt-in flag
 */
class CompatAuthenticator extends AbstractAuthenticator
{
    /** Cookie that carries the opaque token for ISPmanager builds that keep a cookie jar. */
    public const COOKIE = 'nimisto_compat';

    public function __construct(
        private UserRepository $userRepository,
        private AuditLogService $auditLogService,
        private CompatSessionStore $sessionStore,
        private string $appSecret,
    ) {
    }

    /**
     * Handle any `/dnsmgr` request that carries a credential of some kind: a
     * `func=auth` login, inline username + password, or a token (the `auth`
     * parameter or the `nimisto_compat` cookie). A bare request with none of these
     * is left unauthenticated so {@see CompatEntryPoint} returns the 401 envelope.
     */
    public function supports(Request $request): ?bool
    {
        if (!str_starts_with($request->getPathInfo(), '/dnsmgr')) {
            return false;
        }

        return $this->isLogin($request)
            || $this->hasCredentials($request)
            || $this->token($request) !== '';
    }

    /**
     * Build the self-validating passport of the account {@see account()} resolves.
     *
     * @throws CustomUserMessageAuthenticationException if credentials/token are missing
     *         or invalid, the login is not a known compat credential, the account is
     *         not authenticatable, compat access is disabled, or the source IP is not
     *         the pinned one
     */
    public function authenticate(Request $request): Passport
    {
        $data = $this->account($request);

        return new SelfValidatingPassport(
            new UserBadge((string) $data['id'], static fn (): User => User::fromArray($data))
        );
    }

    /**
     * The id of the account this request would authenticate as, or null when it
     * would be refused. For the rate limiter, which runs before the firewall: a
     * request that cannot authenticate must not spend an account's budget.
     */
    public function accountId(Request $request): ?int
    {
        try {
            return (int) $this->account($request)['id'];
        } catch (AuthenticationException) {
            return null;
        }
    }

    /**
     * Resolve the account from the integration login and secret when the request
     * carries them (a `func=auth` login, an inline re-auth, or `authinfo`),
     * otherwise from the opaque token. A wrong secret never falls back to the token.
     *
     * Only the dedicated integration credential (Account -> Integrations) is
     * accepted. The nimisto account email + password is deliberately NOT a valid
     * compat login, so the channel never exposes the account password nor
     * bypasses 2FA with it.
     *
     * @return array<string, mixed> a `users` row that passed {@see assertCompatAccess()}
     *
     * @throws CustomUserMessageAuthenticationException if no account may use the channel with this request
     */
    private function account(Request $request): array
    {
        if ($this->hasCredentials($request)) {
            [$username, $secret] = $this->credentials($request);
            $data = $this->userRepository->findByCompatUsername($username);

            if ($data === null || !$this->secretMatches($data, $secret)) {
                throw new CustomUserMessageAuthenticationException('Invalid credentials.');
            }
        } else {
            $session = $this->sessionStore->resolve($this->token($request));
            $data = $session === null ? null : $this->userRepository->findById($session['user_id']);

            if ($data === null || !hash_equals((string) ($data['compat_secret_hash'] ?? ''), $session['secret_hash'])) {
                throw new CustomUserMessageAuthenticationException('Not authenticated.');
            }
        }

        $this->assertCompatAccess($data, $request);

        return $data;
    }

    /**
     * Constant-time check of a presented secret against the stored hash.
     *
     * @param array<string, mixed> $data a `users` row
     */
    private function secretMatches(array $data, string $secret): bool
    {
        $hash = $data['compat_secret_hash'] ?? null;

        return is_string($hash) && $hash !== '' && hash_equals($hash, hash_hmac('sha256', $secret, $this->appSecret));
    }

    /**
     * Enforce the compat opt-in and optional IP pin on a loaded user row. Applied on
     * every request (password or token) so a disabled account or a changed IP pin
     * takes effect immediately.
     *
     * @param array<string, mixed> $data a `users` row
     *
     * @throws CustomUserMessageAuthenticationException if the account is inactive,
     *         compat access is off, or the source IP is not the pinned one
     */
    private function assertCompatAccess(array $data, Request $request): void
    {
        if (!User::isAuthenticatableStatus($data['status'])) {
            throw new CustomUserMessageAuthenticationException('Account is not active.');
        }

        // The ISPmanager compat channel authenticates with a dedicated
        // integration credential and bypasses 2FA, so it is opt-in per account
        // and off by default.
        if (empty($data['compat_access_enabled'])) {
            throw new CustomUserMessageAuthenticationException('Compatibility access is not enabled for this account.');
        }

        // Optional source-IP pin: when set, only that IP may use the channel.
        $allowedIp = $data['compat_allowed_ip'] ?? null;
        if ($allowedIp !== null && $allowedIp !== '' && $allowedIp !== $request->getClientIp()) {
            throw new CustomUserMessageAuthenticationException('Compatibility access is not allowed from this IP address.');
        }
    }

    /**
     * Audit-log a successful `func=auth` login; inline re-auth and token requests are
     * not logged per-call. Returns null so the {@see \App\Controller\Api\Compat\CompatController}
     * renders the ISPmanager response (and issues the token) itself.
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        if ($this->isLogin($request)) {
            // Record compat-channel logins so this auth surface is not a blind spot.
            $user = $token->getUser();
            if ($user instanceof User) {
                $this->auditLogService->logAction('compat.auth.success', 'user', (string) $user->getId(), null, $user->getId());
            }
        }

        return null;
    }

    /** Audit-log a failed `func=auth` login and return the 401 in the requested format (XML default, JSON on `out=json`). */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        if ($this->isLogin($request)) {
            // Record failed compat-channel auth attempts (previously invisible to the audit log).
            [$username] = $this->credentials($request);
            $this->auditLogService->logAction('compat.auth.failure', 'user', null, [
                'username' => $username !== '' ? $username : null,
            ]);
        }

        return CompatErrorResponse::create(1, 'auth', 'auth', 'Authentication failed.', CompatErrorResponse::format($request), Response::HTTP_UNAUTHORIZED);
    }

    /** True when a username and a password are present (explicit fields or `authinfo`). */
    private function hasCredentials(Request $request): bool
    {
        [$username, $password] = $this->credentials($request);

        return $username !== '' && $password !== '';
    }

    /**
     * Extract username + password from the request. Prefers explicit `username` /
     * `password` fields; falls back to ISPmanager's `authinfo=username:password`
     * parameter, which its DNSmanager sync sends on every request.
     *
     * @return array{0: string, 1: string} [username, password]; ['', ''] when absent
     */
    private function credentials(Request $request): array
    {
        $username = (string) $request->request->get('username', $request->query->get('username', ''));
        $password = (string) $request->request->get('password', $request->query->get('password', ''));

        if ($username !== '' && $password !== '') {
            return [$username, $password];
        }

        $authinfo = (string) $request->request->get('authinfo', $request->query->get('authinfo', ''));
        if (str_contains($authinfo, ':')) {
            /** @var array{0: string, 1: string} $parts */
            $parts = explode(':', $authinfo, 2);

            return $parts;
        }

        return ['', ''];
    }

    /**
     * True for a `func=auth` login. The body wins over the query, as in the
     * controller, so both agree on what a request with two `func` values is.
     */
    public function isLogin(Request $request): bool
    {
        return $request->request->get('func', $request->query->get('func', '')) === 'auth';
    }

    /** The opaque token from the `auth` parameter (query or body) or the cookie. */
    private function token(Request $request): string
    {
        $token = (string) $request->query->get('auth', $request->request->get('auth', ''));

        if ($token === '') {
            $token = (string) $request->cookies->get(self::COOKIE, '');
        }

        return $token;
    }
}
