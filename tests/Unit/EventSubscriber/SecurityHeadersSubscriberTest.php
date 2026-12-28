<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\SecurityHeadersSubscriber;
use App\Service\CspNonceService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

class SecurityHeadersSubscriberTest extends TestCase
{
    private CspNonceService&MockObject $cspNonceService;
    private SecurityHeadersSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->cspNonceService = $this->createMock(CspNonceService::class);
        $this->cspNonceService->method('getNonce')->willReturn('test-nonce-123');

        $this->subscriber = new SecurityHeadersSubscriber(
            $this->cspNonceService,
        );
    }

    private function createResponseEvent(): ResponseEvent
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/dashboard');
        $response = new Response('OK');

        return new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
    }

    public function testSubscribedEvents(): void
    {
        $events = SecurityHeadersSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::RESPONSE, $events);
    }

    public function testAddsXFrameOptions(): void
    {
        $event = $this->createResponseEvent();

        $this->subscriber->onKernelResponse($event);

        $this->assertSame('DENY', $event->getResponse()->headers->get('X-Frame-Options'));
    }

    public function testAddsXContentTypeOptions(): void
    {
        $event = $this->createResponseEvent();

        $this->subscriber->onKernelResponse($event);

        $this->assertSame('nosniff', $event->getResponse()->headers->get('X-Content-Type-Options'));
    }

    public function testAddsReferrerPolicy(): void
    {
        $event = $this->createResponseEvent();

        $this->subscriber->onKernelResponse($event);

        $this->assertNotNull($event->getResponse()->headers->get('Referrer-Policy'));
    }

    /**
     * Production nginx used to add this one at server level, where it also
     * duplicated the headers the subscriber already sets. Now that nginx only
     * covers its own responses, the header has to originate here or it is lost.
     */
    public function testAddsPermittedCrossDomainPolicies(): void
    {
        $event = $this->createResponseEvent();

        $this->subscriber->onKernelResponse($event);

        $this->assertSame('none', $event->getResponse()->headers->get('X-Permitted-Cross-Domain-Policies'));
    }

    public function testAddsContentSecurityPolicy(): void
    {
        $event = $this->createResponseEvent();

        $this->subscriber->onKernelResponse($event);

        $csp = $event->getResponse()->headers->get('Content-Security-Policy');

        $this->assertNotNull($csp);
        $this->assertStringContainsString('nonce-test-nonce-123', $csp);
        // Nothing outside the installation may be loaded or contacted.
        $this->assertStringNotContainsString('https:', $csp);
    }

    public function testAddsHstsHeader(): void
    {
        $event = $this->createResponseEvent();

        $this->subscriber->onKernelResponse($event);

        $this->assertNotNull($event->getResponse()->headers->get('Strict-Transport-Security'));
    }
}
