<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\User;
use App\EventSubscriber\MaintenanceSubscriber;
use App\Service\SettingsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Environment;

class MaintenanceSubscriberTest extends TestCase
{
    private SettingsService&MockObject $settingsService;
    private TokenStorageInterface&MockObject $tokenStorage;
    private Environment&MockObject $twig;
    private MaintenanceSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->settingsService = $this->createMock(SettingsService::class);
        $this->tokenStorage = $this->createMock(TokenStorageInterface::class);
        $this->twig = $this->createMock(Environment::class);

        $this->subscriber = new MaintenanceSubscriber(
            $this->settingsService,
            $this->tokenStorage,
            $this->twig,
        );
    }

    private function createRequestEvent(string $path): RequestEvent
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create($path);

        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    public function testSubscribedEvents(): void
    {
        $events = MaintenanceSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::REQUEST, $events);
    }

    public function testDoesNothingWhenMaintenanceDisabled(): void
    {
        $this->settingsService->method('getBool')->willReturn(false);

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testReturns503WhenMaintenanceEnabled(): void
    {
        $this->settingsService->method('getBool')->willReturn(true);
        $this->tokenStorage->method('getToken')->willReturn(null);
        $this->twig->method('render')->willReturn('<h1>Maintenance</h1>');

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertTrue($event->hasResponse());
        $this->assertSame(503, $event->getResponse()->getStatusCode());
    }

    public function testAllowsAdminDuringMaintenance(): void
    {
        $this->settingsService->method('getBool')->willReturn(true);

        $admin = User::fromArray([
            'id' => 1, 'uuid' => 'uuid', 'email' => 'admin@test.com',
            'password' => 'hash', 'name' => 'Admin', 'role' => 'admin', 'status' => 'active',
        ]);

        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($admin);
        $this->tokenStorage->method('getToken')->willReturn($token);

        $event = $this->createRequestEvent('/dashboard');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testAllowsLoginPageDuringMaintenance(): void
    {
        $this->settingsService->method('getBool')->willReturn(true);
        $this->tokenStorage->method('getToken')->willReturn(null);

        $event = $this->createRequestEvent('/login');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testAllowsAdminPageDuringMaintenance(): void
    {
        $this->settingsService->method('getBool')->willReturn(true);
        $this->tokenStorage->method('getToken')->willReturn(null);

        $event = $this->createRequestEvent('/admin/settings');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testAllowsApiDuringMaintenance(): void
    {
        $this->settingsService->method('getBool')->willReturn(true);
        $this->tokenStorage->method('getToken')->willReturn(null);

        $event = $this->createRequestEvent('/api/v1/zones');

        $this->subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }
}
