<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\AccountStatusSubscriber;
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

class AccountStatusSubscriberTest extends TestCase
{
    private TokenStorageInterface&MockObject $tokenStorage;
    private UrlGeneratorInterface&MockObject $urlGenerator;
    private AccountStatusSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->tokenStorage = $this->createMock(TokenStorageInterface::class);
        $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator->method('generate')->willReturn('/login');

        $this->subscriber = new AccountStatusSubscriber($this->tokenStorage, $this->urlGenerator);
    }

    public function testSubscribedEvents(): void
    {
        $events = AccountStatusSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::REQUEST, $events);
    }

    public function testDoesNothingForUnauthenticatedRequest(): void
    {
        $this->tokenStorage->method('getToken')->willReturn(null);

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testDoesNothingForActiveUser(): void
    {
        $this->mockUser('active');

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testRedirectsSuspendedUser(): void
    {
        $this->mockUser('suspended');

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertTrue($event->hasResponse());
        $this->assertSame(302, $event->getResponse()->getStatusCode());
    }

    public function testRedirectsDeletedUser(): void
    {
        $this->mockUser('deleted');

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertTrue($event->hasResponse());
    }

    public function testClearsTokenOnRedirect(): void
    {
        $this->mockUser('suspended');

        $this->tokenStorage->expects($this->once())->method('setToken')->with(null);

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);
    }

    private function mockUser(string $status): void
    {
        $user = User::fromArray([
            'id' => 1, 'uuid' => 'uuid', 'email' => 'test@test.com',
            'password' => 'hash', 'name' => 'Test', 'role' => 'user', 'status' => $status,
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
