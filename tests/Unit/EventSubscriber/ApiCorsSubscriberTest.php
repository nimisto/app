<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\ApiCorsSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

class ApiCorsSubscriberTest extends TestCase
{
    public function testSubscribedEvents(): void
    {
        $events = ApiCorsSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::REQUEST, $events);
        $this->assertArrayHasKey(KernelEvents::RESPONSE, $events);
    }

    public function testHandlesOptionsPreflightForApiRoutes(): void
    {
        $subscriber = new ApiCorsSubscriber('https://dns.example.com/');

        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/api/v1/zones', 'OPTIONS');
        $request->headers->set('Origin', 'https://dns.example.com');

        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $subscriber->onKernelRequest($event);

        $this->assertTrue($event->hasResponse());
        $this->assertSame(204, $event->getResponse()->getStatusCode());
    }

    public function testIgnoresOptionsForNonApiRoutes(): void
    {
        $subscriber = new ApiCorsSubscriber('https://dns.example.com/');

        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/dashboard', 'OPTIONS');

        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $subscriber->onKernelRequest($event);

        $this->assertFalse($event->hasResponse());
    }

    public function testAddsCorsHeadersToApiResponse(): void
    {
        $subscriber = new ApiCorsSubscriber('https://dns.example.com/');

        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/api/v1/zones');
        $request->headers->set('Origin', 'https://dns.example.com');
        $response = new Response('OK');

        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $subscriber->onKernelResponse($event);

        $this->assertSame('https://dns.example.com', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testDoesNotAddCorsHeadersForNonApiResponse(): void
    {
        $subscriber = new ApiCorsSubscriber('https://dns.example.com/');

        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/dashboard');
        $request->headers->set('Origin', 'https://dns.example.com');
        $response = new Response('OK');

        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $subscriber->onKernelResponse($event);

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testRejectsAnyOtherOrigin(): void
    {
        $subscriber = new ApiCorsSubscriber('https://dns.example.com/');

        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/api/v1/zones');
        $request->headers->set('Origin', 'https://evil.com');
        $response = new Response('OK');

        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $subscriber->onKernelResponse($event);

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testTheOriginIncludesThePort(): void
    {
        $subscriber = new ApiCorsSubscriber('https://nimisto.local:8443');

        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/api/v1/zones');
        $request->headers->set('Origin', 'https://nimisto.local:8443');
        $response = new Response('OK');

        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $subscriber->onKernelResponse($event);

        $this->assertSame('https://nimisto.local:8443', $response->headers->get('Access-Control-Allow-Origin'));
    }
}
