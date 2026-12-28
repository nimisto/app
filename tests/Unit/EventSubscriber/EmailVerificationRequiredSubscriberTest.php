<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\EmailVerificationRequiredSubscriber;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class EmailVerificationRequiredSubscriberTest extends TestCase
{
    private TokenStorageInterface&MockObject $tokenStorage;
    private EmailVerificationRequiredSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->tokenStorage = $this->createMock(TokenStorageInterface::class);
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/email/verify-required');

        $this->subscriber = new EmailVerificationRequiredSubscriber($this->tokenStorage, $urlGenerator);
    }

    public function testSubscribedEvents(): void
    {
        $events = EmailVerificationRequiredSubscriber::getSubscribedEvents();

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

    public function testRedirectsPendingUser(): void
    {
        $this->mockUser('pending');

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertTrue($event->hasResponse());
        $this->assertSame(302, $event->getResponse()->getStatusCode());
    }

    public function testAllowsLoginRouteForPendingUser(): void
    {
        $this->mockUser('pending');

        $event = $this->createRequestEvent('/login');
        $event->getRequest()->attributes->set('_route', 'app_login');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testAllowsLogoutRouteForPendingUser(): void
    {
        $this->mockUser('pending');

        $event = $this->createRequestEvent('/logout');
        $event->getRequest()->attributes->set('_route', 'app_logout');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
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

        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
