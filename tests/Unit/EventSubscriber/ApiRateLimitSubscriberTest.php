<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\ApiRateLimitSubscriber;
use App\Repository\UserRepository;
use App\Security\CompatAuthenticator;
use App\Security\CompatSessionStore;
use App\Service\ApiRateLimitResolver;
use App\Service\AuditLogService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

class ApiRateLimitSubscriberTest extends TestCase
{
    private const DEFAULT_LIMIT = 60;
    private const APP_SECRET = 'app-secret';

    private ApiRateLimitResolver&MockObject $resolver;
    // Final, and cheap to run for real: an in-memory cache gives genuine tokens.
    private CompatSessionStore $compatSessions;
    private UserRepository&MockObject $users;
    /** @var array<string, mixed> the columns that decide whether an account may use the compat channel */
    private array $access = ['status' => 'active', 'compat_access_enabled' => 1, 'compat_allowed_ip' => null];
    private ApiRateLimitSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->resolver = $this->createMock(ApiRateLimitResolver::class);
        $this->compatSessions = new CompatSessionStore(new ArrayAdapter());
        $this->users = $this->createMock(UserRepository::class);
        $this->users->method('findById')->willReturnCallback(fn (int $id): array => ['id' => $id, 'compat_secret_hash' => hash_hmac('sha256', 'right', self::APP_SECRET)] + $this->access);
        $this->subscriber = new ApiRateLimitSubscriber(
            $this->resolver,
            new CompatAuthenticator($this->users, $this->createMock(AuditLogService::class), $this->compatSessions, self::APP_SECRET),
            new InMemoryStorage(),
            self::DEFAULT_LIMIT,
        );
    }

    public function testSubscribedEvents(): void
    {
        $events = ApiRateLimitSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::REQUEST, $events);
        $this->assertArrayHasKey(KernelEvents::RESPONSE, $events);
    }

    public function testNonApiRequestIsNotLimited(): void
    {
        $this->resolver->expects($this->never())->method('resolveUserId');

        $event = $this->requestEvent(Request::create('/zones'));
        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testUsesTheGroupBudgetForAnAuthenticatedKey(): void
    {
        $this->resolver->method('resolveUserId')->willReturn(42);
        $this->resolver->expects($this->once())->method('limitForUser')->with(42)->willReturn(180);

        $request = $this->apiRequest('nim_token');
        $this->subscriber->onKernelRequest($this->requestEvent($request));

        $limit = $request->attributes->get('_rate_limit');
        $this->assertNotNull($limit);
        $this->assertSame(180, $limit->getLimit(), 'the budget must come from the user group');
    }

    public function testAnUnlimitedAccountIsNotMetered(): void
    {
        $this->resolver->method('resolveUserId')->willReturn(42);
        $this->resolver->method('limitForUser')->willReturn(null);

        $request = $this->apiRequest('nim_token');
        $event = $this->requestEvent($request);
        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
        $this->assertNull($request->attributes->get('_rate_limit'));
    }

    public function testFallsBackToTheDefaultForAnUnknownKey(): void
    {
        $this->resolver->method('resolveUserId')->willReturn(null);
        $this->resolver->expects($this->never())->method('limitForUser');

        $request = $this->apiRequest('nim_unknown');
        $this->subscriber->onKernelRequest($this->requestEvent($request));

        $this->assertSame(self::DEFAULT_LIMIT, $request->attributes->get('_rate_limit')->getLimit());
    }

    public function testUnknownKeysShareTheBudgetOfTheirAddress(): void
    {
        $this->resolver->method('resolveUserId')->willReturn(null);

        for ($i = 0; $i < self::DEFAULT_LIMIT; $i++) {
            $this->subscriber->onKernelRequest($this->requestEvent($this->apiRequest('nim_guess_' . $i)));
        }
        $event = $this->requestEvent($this->apiRequest('nim_guess_last'));
        $this->subscriber->onKernelRequest($event);

        $this->assertTrue($event->hasResponse(), 'a scan with fresh tokens must run out of budget');
    }

    public function testACompatLoginIsMeteredByAddressWhateverElseItCarries(): void
    {
        $this->resolver->expects($this->never())->method('resolveUserId');
        $this->resolver->expects($this->never())->method('limitForUser');

        $request = Request::create('/dnsmgr', 'POST', [
            'func' => 'auth',
            'auth' => $this->compatSessions->create(42, hash_hmac('sha256', 'right', self::APP_SECRET)),
            'username' => 'someone-else',
            'password' => 'guess',
        ]);
        $request->headers->set('Authorization', 'Bearer nim_own_key');
        $this->subscriber->onKernelRequest($this->requestEvent($request));

        $this->assertSame(self::DEFAULT_LIMIT, $request->attributes->get('_rate_limit')->getLimit());
    }

    public function testFallsBackToTheDefaultWithoutABearerToken(): void
    {
        $request = Request::create('/api/v1/zones');
        $this->subscriber->onKernelRequest($this->requestEvent($request));

        $this->assertSame(self::DEFAULT_LIMIT, $request->attributes->get('_rate_limit')->getLimit());
    }

    public function testExhaustedBudgetShortCircuitsWith429AndRetryAfter(): void
    {
        $this->resolver->method('resolveUserId')->willReturn(7);
        $this->resolver->method('limitForUser')->willReturn(2);

        $accepted = 0;
        for ($i = 0; $i < 3; $i++) {
            $event = $this->requestEvent($this->apiRequest('nim_token'));
            $this->subscriber->onKernelRequest($event);

            if (!$event->hasResponse()) {
                $accepted++;
                continue;
            }

            $response = $event->getResponse();
            $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
            $this->assertSame('2', $response->headers->get('X-RateLimit-Limit'));
            $this->assertNotNull($response->headers->get('Retry-After'), 'clients wait for this header');
        }

        $this->assertSame(2, $accepted, 'exactly the group budget should be accepted');
    }

    /**
     * Retry-After has to name a wait that works, because every published client
     * takes it at its word. Under a sliding window it could not: hits placed in
     * the current window do not age out before it rolls, so the limiter's
     * estimate of "when one token frees" was a second when the answer was most
     * of a minute. A window that resets as a whole has one answer, and this is
     * it - the time to the boundary.
     */
    public function testRetryAfterNamesTheTimeToTheWindowBoundary(): void
    {
        $this->resolver->method('resolveUserId')->willReturn(11);
        $this->resolver->method('limitForUser')->willReturn(2);

        for ($i = 0; $i < 2; $i++) {
            $this->subscriber->onKernelRequest($this->requestEvent($this->apiRequest('nim_token')));
        }

        $event = $this->requestEvent($this->apiRequest('nim_token'));
        $this->subscriber->onKernelRequest($event);

        $headers = $event->getResponse()->headers;
        $retryAfter = (int) $headers->get('Retry-After');

        $this->assertGreaterThan(
            30,
            $retryAfter,
            'a just-exhausted one-minute window has most of a minute left to run'
        );
        // The window ends at a fractional instant and the header counts whole seconds
        // from time(), so the honest wait is rounded up: 61 when the window opened
        // late in a second. Rounding down (symfony/rate-limiter before 8.1) named a
        // moment up to a second early, and a client taking it at its word got a
        // second 429.
        $this->assertLessThanOrEqual(61, $retryAfter, 'and never more than the window plus the rounding');

        // The two headers describe one moment; a client may read either.
        $this->assertEqualsWithDelta(
            time() + $retryAfter,
            (int) $headers->get('X-RateLimit-Reset'),
            1,
            'Retry-After and X-RateLimit-Reset must point at the same instant'
        );
    }

    public function testAccountsWithDifferentBudgetsDoNotShareAWindow(): void
    {
        $this->resolver->method('resolveUserId')->willReturnOnConsecutiveCalls(1, 2);
        $this->resolver->method('limitForUser')->willReturnMap([[1, 1], [2, 5]]);

        $first = $this->apiRequest('nim_a');
        $this->subscriber->onKernelRequest($this->requestEvent($first));

        $second = $this->apiRequest('nim_b');
        $event = $this->requestEvent($second);
        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse(), 'the second account has its own budget');
        $this->assertSame(5, $second->attributes->get('_rate_limit')->getLimit());
    }

    public function testResponseCarriesRateLimitHeaders(): void
    {
        $this->resolver->method('resolveUserId')->willReturn(42);
        $this->resolver->method('limitForUser')->willReturn(180);

        $request = $this->apiRequest('nim_token');
        $this->subscriber->onKernelRequest($this->requestEvent($request));

        $response = new Response();
        $this->subscriber->onKernelResponse(new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response
        ));

        $this->assertSame('180', $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('179', $response->headers->get('X-RateLimit-Remaining'));
        $this->assertNotNull($response->headers->get('X-RateLimit-Reset'));
    }

    private function apiRequest(string $token): Request
    {
        $request = Request::create('/api/v1/zones');
        $request->headers->set('Authorization', 'Bearer ' . $token);

        return $request;
    }

    private function requestEvent(Request $request): RequestEvent
    {
        return new RequestEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );
    }

    // --- The compat surface shares the account's budget ---

    public function testCompatRequestUsesTheAccountBudget(): void
    {
        $token = $this->compatSessions->create(9, hash_hmac('sha256', 'right', self::APP_SECRET));
        $this->resolver->expects($this->once())->method('limitForUser')->with(9)->willReturn(600);

        $request = Request::create('/dnsmgr?func=domain&auth=' . $token);
        $this->subscriber->onKernelRequest($this->requestEvent($request));

        $this->assertSame(600, $request->attributes->get('_rate_limit')->getLimit());
    }

    public function testCompatAndRestShareOneBucketPerAccount(): void
    {
        // Two surfaces, one account: the second call must see the budget the first
        // one already spent, otherwise a customer doubles it by using both.
        $token = $this->compatSessions->create(9, hash_hmac('sha256', 'right', self::APP_SECRET));
        $this->resolver->method('resolveUserId')->willReturn(9);
        $this->resolver->method('limitForUser')->willReturn(2);

        $rest = $this->apiRequest('nim_token');
        $this->subscriber->onKernelRequest($this->requestEvent($rest));

        $compat = Request::create('/dnsmgr?func=domain&auth=' . $token);
        $this->subscriber->onKernelRequest($this->requestEvent($compat));

        $this->assertSame(0, $compat->attributes->get('_rate_limit')->getRemainingTokens());
    }

    public function testExhaustedCompatBudgetAnswersInTheCompatFormat(): void
    {
        $token = $this->compatSessions->create(9, hash_hmac('sha256', 'right', self::APP_SECRET));
        $this->resolver->method('limitForUser')->willReturn(1);

        $accepted = Request::create('/dnsmgr?func=domain&out=json&auth=' . $token);
        $this->subscriber->onKernelRequest($this->requestEvent($accepted));

        $rejected = Request::create('/dnsmgr?func=domain&out=json&auth=' . $token);
        $event = $this->requestEvent($rejected);
        $this->subscriber->onKernelRequest($event);

        $this->assertTrue($event->hasResponse());
        $this->assertSame(429, $event->getResponse()->getStatusCode());
        $body = json_decode((string) $event->getResponse()->getContent(), true);
        $this->assertArrayHasKey('doc', $body, 'ISPmanager parses the doc/error document, not the v1 envelope');
        $this->assertSame('rate_limit', $body['doc']['error']['type']);
    }

    public function testCompatCookieIsAcceptedAsIdentity(): void
    {
        $token = $this->compatSessions->create(4, hash_hmac('sha256', 'right', self::APP_SECRET));
        $this->resolver->method('limitForUser')->willReturn(180);

        $request = Request::create('/dnsmgr?func=domain');
        $request->cookies->set(CompatAuthenticator::COOKIE, $token);
        $this->subscriber->onKernelRequest($this->requestEvent($request));

        $this->assertSame(180, $request->attributes->get('_rate_limit')->getLimit());
    }

    public function testACompatRequestWithItsOwnLoginAndSecretUsesTheAccountBudget(): void
    {
        $this->givenCompatCredential(7, 'isp-login', 'right');
        $this->resolver->method('limitForUser')->willReturnMap([[7, 200]]);

        $event = $this->requestEvent(Request::create('/dnsmgr?func=domain&authinfo=isp-login:right'));
        $this->subscriber->onKernelRequest($event);

        $this->assertSame(200, $event->getRequest()->attributes->get('_rate_limit')->getLimit());
    }

    public function testAWrongCompatSecretIsMeteredByAddressEvenNextToALiveToken(): void
    {
        $this->givenCompatCredential(7, 'isp-login', 'right');
        $this->resolver->expects($this->never())->method('limitForUser');
        $token = $this->compatSessions->create(7, hash_hmac('sha256', 'right', self::APP_SECRET));

        $event = $this->requestEvent(Request::create('/dnsmgr?func=domain&authinfo=isp-login:wrong&auth=' . $token));
        $this->subscriber->onKernelRequest($event);

        $this->assertSame(self::DEFAULT_LIMIT, $event->getRequest()->attributes->get('_rate_limit')->getLimit());
    }

    public function testAnAccountThatRefusesTheAddressIsNotCharged(): void
    {
        $this->access['compat_allowed_ip'] = '192.0.2.10';
        $this->givenCompatCredential(7, 'isp-login', 'right');
        $this->resolver->expects($this->never())->method('limitForUser');

        foreach (['authinfo=isp-login:right', 'auth=' . $this->compatSessions->create(7, hash_hmac('sha256', 'right', self::APP_SECRET))] as $credential) {
            $event = $this->requestEvent(Request::create('/dnsmgr?func=domain&' . $credential));
            $this->subscriber->onKernelRequest($event);

            $this->assertSame(self::DEFAULT_LIMIT, $event->getRequest()->attributes->get('_rate_limit')->getLimit());
        }
    }

    public function testALoginInTheBodyIsMeteredByAddressWhateverTheQuerySays(): void
    {
        $this->givenCompatCredential(7, 'isp-login', 'right');
        $this->resolver->expects($this->never())->method('limitForUser');

        $request = Request::create('/dnsmgr?func=domain', 'POST', ['func' => 'auth', 'username' => 'isp-login', 'password' => 'right']);
        $this->subscriber->onKernelRequest($this->requestEvent($request));

        $this->assertSame(self::DEFAULT_LIMIT, $request->attributes->get('_rate_limit')->getLimit());
    }

    private function givenCompatCredential(int $userId, string $login, string $secret): void
    {
        $this->users->method('findByCompatUsername')->willReturnMap([[
            $login,
            ['id' => $userId, 'compat_secret_hash' => hash_hmac('sha256', $secret, self::APP_SECRET)] + $this->access,
        ]]);
    }
}
