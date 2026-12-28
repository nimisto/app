<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\ExceptionSubscriber;
use App\Exception\DomainBlacklistedException;
use App\Exception\PowerDnsException;
use App\Exception\QuotaExceededException;
use App\Exception\RecordValidationException;
use App\Exception\ZoneAlreadyExistsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class ExceptionSubscriberTest extends TestCase
{
    private ExceptionSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->subscriber = new ExceptionSubscriber('prod');
    }

    public function testSubscribedEvents(): void
    {
        $events = ExceptionSubscriber::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::EXCEPTION, $events);
    }

    public function testIgnoresNonApiRequests(): void
    {
        $event = $this->createEvent('/zones', new \RuntimeException('test'));

        $this->subscriber->onKernelException($event);

        $this->assertNull($event->getResponse());
    }

    public function testHandlesApiRequests(): void
    {
        $event = $this->createEvent('/api/v1/zones', new \RuntimeException('test'));

        $this->subscriber->onKernelException($event);

        $this->assertInstanceOf(JsonResponse::class, $event->getResponse());
    }

    public function testDnsmgrGetsItsOwnErrorFormat(): void
    {
        $event = $this->createEvent('/dnsmgr', new \RuntimeException('test'));
        $this->subscriber->onKernelException($event);

        $this->assertSame(500, $event->getResponse()->getStatusCode());
        $this->assertStringContainsString('<doc><error code="5" type="internal"', (string) $event->getResponse()->getContent());

        $event = $this->createEvent('/dnsmgr?out[]=x', new NotFoundHttpException());
        $this->subscriber->onKernelException($event);

        $this->assertSame(404, $event->getResponse()->getStatusCode());
        $this->assertStringContainsString('<error code="2" type="notfound"', (string) $event->getResponse()->getContent());

        $event = $this->createEvent('/dnsmgr?out=json', new \RuntimeException('test'));
        $this->subscriber->onKernelException($event);

        $this->assertSame(5, json_decode((string) $event->getResponse()->getContent(), true)['doc']['error']['code']);
    }

    #[DataProvider('exceptionMappingProvider')]
    public function testExceptionMapping(\Throwable $exception, int $expectedStatus, string $expectedCode): void
    {
        $event = $this->createEvent('/api/v1/zones', $exception);

        $this->subscriber->onKernelException($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame($expectedStatus, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertSame($expectedCode, $data['error']['code']);
    }

    public function testDevEnvIncludesDebugInfo(): void
    {
        $devSubscriber = new ExceptionSubscriber('dev');
        $event = $this->createEvent('/api/v1/zones', new \RuntimeException('test'));

        $devSubscriber->onKernelException($event);

        $data = json_decode($event->getResponse()->getContent(), true);
        $this->assertArrayHasKey('debug', $data['error']);
        $this->assertSame(\RuntimeException::class, $data['error']['debug']['class']);
    }

    public function testProdEnvExcludesDebugInfo(): void
    {
        $event = $this->createEvent('/api/v1/zones', new \RuntimeException('test'));

        $this->subscriber->onKernelException($event);

        $data = json_decode($event->getResponse()->getContent(), true);
        $this->assertArrayNotHasKey('debug', $data['error']);
    }

    public static function exceptionMappingProvider(): array
    {
        return [
            [new ZoneAlreadyExistsException('test.com'), 409, 'zone_exists'],
            [new QuotaExceededException('domains', 10), 422, 'quota_exceeded'],
            [new DomainBlacklistedException('test.com'), 422, 'domain_blacklisted'],
            [new RecordValidationException(['name' => 'error']), 422, 'validation_error'],
            [new PowerDnsException('error'), 502, 'dns_server_error'],
            [new AccessDeniedException(), 403, 'access_denied'],
            [new NotFoundHttpException(), 404, 'not_found'],
            [new \RuntimeException('unknown'), 500, 'internal_error'],
        ];
    }

    private function createEvent(string $path, \Throwable $exception): ExceptionEvent
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create($path);

        return new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
