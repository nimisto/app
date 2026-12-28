<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\TwoFactorSubscriber;
use App\Service\TwoFactorService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class TwoFactorSubscriberTest extends TestCase
{
    private TokenStorageInterface&MockObject $tokenStorage;
    private UrlGeneratorInterface&MockObject $urlGenerator;
    private TwoFactorSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->tokenStorage = $this->createMock(TokenStorageInterface::class);
        $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator->method('generate')->willReturn('/two-factor/verify');

        $this->subscriber = new TwoFactorSubscriber($this->tokenStorage, $this->urlGenerator);
    }

    public function testSubscribedEvents(): void
    {
        $events = TwoFactorSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::REQUEST, $events);
    }

    public function testDoesNothingForUnauthenticatedRequest(): void
    {
        $this->tokenStorage->method('getToken')->willReturn(null);

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testDoesNothingWhen2FADisabled(): void
    {
        $this->mockUser(twoFactorEnabled: false);

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testDoesNothingWhen2FAVerified(): void
    {
        $this->mockUser(twoFactorEnabled: true);

        $event = $this->createRequestEvent('/dashboard');
        TwoFactorService::markVerified($event->getRequest()->getSession(), 1);

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testRedirectsWhen2FANotVerified(): void
    {
        $this->mockUser(twoFactorEnabled: true);

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertTrue($event->hasResponse());
        $this->assertSame(302, $event->getResponse()->getStatusCode());
    }

    public function testAllowsApiRequestsWithout2FA(): void
    {
        $this->mockUser(twoFactorEnabled: true);

        $event = $this->createRequestEvent('/api/v1/zones');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    private function mockUser(bool $twoFactorEnabled): void
    {
        $user = User::fromArray([
            'id' => 1, 'uuid' => 'uuid', 'email' => 'test@test.com',
            'password' => 'hash', 'name' => 'Test', 'role' => 'user', 'status' => 'active',
            'two_factor_enabled' => $twoFactorEnabled,
        ]);

        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $this->tokenStorage->method('getToken')->willReturn($token);
    }

    private function createRequestEvent(string $path): RequestEvent
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create($path);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
