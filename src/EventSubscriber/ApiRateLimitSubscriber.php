<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\CompatAuthenticator;
use App\Security\CompatErrorResponse;
use App\Service\ApiRateLimitResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Rate-limits the machine surfaces – `/api/**` and the DNSmanager-compat
 * `/dnsmgr` – keyed by the account behind the request: the Bearer key's owner on
 * the REST API, the account that would authenticate on `/dnsmgr`, the client IP
 * when neither resolves. One account therefore has one budget however many keys it
 * holds and whichever surface it drives. The size of that budget comes from the
 * account's user group ({@see ApiRateLimitResolver}); a group without a limit is
 * not metered and gets no `X-RateLimit-*` headers.
 *
 * Listens on kernel.request (priority 10) to consume a token and short-circuit
 * with a 429 + `Retry-After` when exhausted, and on kernel.response (priority
 * -10) to stamp `X-RateLimit-*` headers on accepted responses. The 429 is shaped
 * for the surface it answers: the v1 error envelope, or the compat `doc/error`
 * document ISPmanager can parse.
 *
 * @see ApiRateLimitResolver token → account → per-group budget
 */
class ApiRateLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ApiRateLimitResolver $rateLimitResolver,
        private CompatAuthenticator $compatAuthenticator,
        private StorageInterface $limiterStorage,
        private int $defaultLimit,
    ) {
    }

    /**
     * Both machine surfaces are limited: the v1 REST API and the legacy
     * DNSmanager-compat endpoint ISPmanager drives. `/dnsmgr` is a full CRUD
     * surface, so leaving it unmetered meant one integration could spend the
     * platform's DNS capacity unchecked.
     */
    private function isRateLimitedPath(string $path): bool
    {
        return str_starts_with($path, '/api/') || str_starts_with($path, '/dnsmgr');
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 10],
            KernelEvents::RESPONSE => ['onKernelResponse', -10],
        ];
    }

    /**
     * Checks the budget, then takes a token from it: an exhausted budget
     * short-circuits with a 429 carrying the seconds until the window comes
     * free, and an accepted request stashes its limit for the response handler.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!$this->isRateLimitedPath($request->getPathInfo())) {
            return;
        }

        [$key, $perMinute] = $this->resolveBudget($request);

        if ($perMinute === null) {
            return;
        }

        $limiter = $this->limiterFor($perMinute)->create($key);

        $limit = $limiter->consume(1);

        $request->attributes->set('_rate_limit', $limit);

        if (!$limit->isAccepted()) {
            $retryAfter = $this->secondsUntil($limit->getRetryAfter());

            // The wait belongs in Retry-After, not in the sentence: clients that
            // retry read the header and add the delay to whatever the server
            // said, so carrying it in both produces "... retry in 47 seconds.
            // Try again in 47s." The message names the condition, once.
            $response = $this->tooManyRequests($request, 'Too many requests.');

            $response->headers->set('X-RateLimit-Limit', (string) $limit->getLimit());
            $response->headers->set('X-RateLimit-Remaining', '0');
            $response->headers->set('X-RateLimit-Reset', (string) (time() + $retryAfter));
            $response->headers->set('Retry-After', (string) $retryAfter);

            $event->setResponse($response);
        }
    }

    /**
     * Whole seconds from now until $moment, floored at one.
     *
     * A window that has all but elapsed rounds to zero, and `Retry-After: 0`
     * invites the immediate retry the header exists to prevent.
     */
    private function secondsUntil(\DateTimeInterface $moment): int
    {
        return max(1, $moment->getTimestamp() - time());
    }

    /**
     * Stamps `X-RateLimit-*` headers on an accepted response from the limit
     * stashed by the request handler; no-op when none was recorded.
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!$this->isRateLimitedPath($request->getPathInfo())) {
            return;
        }

        $limit = $request->attributes->get('_rate_limit');

        if ($limit === null) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->set('X-RateLimit-Limit', (string) $limit->getLimit());
        $response->headers->set('X-RateLimit-Remaining', (string) $limit->getRemainingTokens());
        $response->headers->set('X-RateLimit-Reset', (string) $limit->getRetryAfter()->getTimestamp());
    }

    /**
     * A 429 in the shape the calling surface understands: the v1 error envelope,
     * or the compat `doc/error` document (XML unless the request asked for JSON),
     * so ISPmanager reports the throttling instead of a parse failure.
     */
    private function tooManyRequests(Request $request, string $message): Response
    {
        if (!str_starts_with($request->getPathInfo(), '/dnsmgr')) {
            return new JsonResponse([
                'status' => 'error',
                'error' => [
                    'code' => 'rate_limit_exceeded',
                    'message' => $message,
                ],
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        return CompatErrorResponse::create(2, 'rate_limit', 'request', $message, CompatErrorResponse::format($request), Response::HTTP_TOO_MANY_REQUESTS);
    }

    /**
     * The limiter bucket and its size for a request: the owning account and its
     * group budget when the request presents a live credential of the surface it
     * calls, the client IP and the installation default otherwise. Both surfaces
     * share the account's bucket, so using both does not double the budget.
     *
     * A `/dnsmgr` login is always metered by IP. It is decided on the submitted
     * username and secret, so a token sent along with it must not lend the
     * attempts the budget of an unlimited account.
     *
     * @return array{0: string, 1: int|null} bucket key and requests per minute (null = unlimited)
     */
    private function resolveBudget(Request $request): array
    {
        $userId = null;

        if (str_starts_with($request->getPathInfo(), '/dnsmgr')) {
            if (!$this->compatAuthenticator->isLogin($request)) {
                $userId = $this->compatAuthenticator->accountId($request);
            }
        } elseif (str_starts_with($authHeader = $request->headers->get('Authorization', ''), 'Bearer ')) {
            $userId = $this->rateLimitResolver->resolveUserId(substr($authHeader, 7));
        }

        if ($userId !== null) {
            return ['api_user_' . $userId, $this->rateLimitResolver->limitForUser($userId)];
        }

        return ['api_ip_' . ($request->getClientIp() ?? '0.0.0.0'), $this->defaultLimit];
    }

    /**
     * A fixed-window limiter of the given size. Built per request because the
     * size is per account; the storage is shared, and the limiter id includes the
     * size so two accounts with different limits never share a window.
     *
     * Fixed rather than sliding, because the budget is advertised to clients and
     * a sliding window has no one honest number to advertise. Its own hits do not
     * age out before the window rolls, while the previous window's contribution
     * decays continuously, so the wait until a token frees is a minute in one
     * state and a second in another - measured against production, the same
     * limiter reported 58 seconds when the truth was 59, and 30 when the truth
     * was 1. A fixed window resets at a boundary, so "wait this long" is exactly
     * right in every state, which is what a published client needs from
     * `Retry-After`.
     *
     * The cost is the familiar one: a client may spend its whole budget at the
     * end of one window and again at the start of the next, so a burst of twice
     * the limit can cross a boundary. That is a fair-use budget behaving
     * generously for one second, not a hole in abuse protection.
     */
    private function limiterFor(int $perMinute): RateLimiterFactory
    {
        return new RateLimiterFactory([
            'id' => 'api_' . $perMinute,
            'policy' => 'fixed_window',
            'limit' => $perMinute,
            'interval' => '1 minute',
        ], $this->limiterStorage);
    }
}
