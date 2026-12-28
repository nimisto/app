<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\HtmlErrorSubscriber;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

class HtmlErrorSubscriberTest extends TestCase
{
    private Environment&MockObject $twig;

    protected function setUp(): void
    {
        $this->twig = $this->createMock(Environment::class);
    }

    public function testSubscribedEvents(): void
    {
        $events = HtmlErrorSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::EXCEPTION, $events);
    }

    public function testDoesNothingInDebugMode(): void
    {
        $subscriber = new HtmlErrorSubscriber($this->twig, true);

        $event = $this->createExceptionEvent('/dashboard', new NotFoundHttpException());

        $this->twig->expects($this->never())->method('render');

        $subscriber->onKernelException($event);
    }

    public function testSkipsApiRequests(): void
    {
        $subscriber = new HtmlErrorSubscriber($this->twig, false);

        $event = $this->createExceptionEvent('/api/v1/zones', new NotFoundHttpException());

        $this->twig->expects($this->never())->method('render');

        $subscriber->onKernelException($event);
    }

    public function testRendersCustomErrorPageForPanelRoutes(): void
    {
        $subscriber = new HtmlErrorSubscriber($this->twig, false);

        $this->twig->expects($this->once())->method('render')
            ->with($this->stringContains('panel'), $this->anything())
            ->willReturn('<h1>Error</h1>');

        $event = $this->createExceptionEvent('/dashboard', new NotFoundHttpException());

        $subscriber->onKernelException($event);

        $this->assertTrue($event->hasResponse());
        $this->assertSame(404, $event->getResponse()->getStatusCode());
    }

    private function createExceptionEvent(string $path, \Throwable $exception): ExceptionEvent
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create($path);

        return new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
