<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\WebhookDeliveryRepository;
use App\Repository\WebhookRepository;
use App\Service\CredentialEncryptionService;
use App\Service\NotificationService;
use App\Service\WebhookDeliveryService;
use App\Tests\Unit\Support\FakeDnsResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class WebhookDeliveryServiceTest extends TestCase
{
    private WebhookDeliveryRepository&MockObject $deliveryRepo;
    private WebhookRepository&MockObject $webhookRepo;
    private CredentialEncryptionService&MockObject $encryptionService;
    private NotificationService&MockObject $notificationService;
    private HttpClientInterface&MockObject $httpClient;
    private FakeDnsResolver $dnsResolver;
    private WebhookDeliveryService $service;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->deliveryRepo = $this->createMock(WebhookDeliveryRepository::class);
        $this->webhookRepo = $this->createMock(WebhookRepository::class);
        $this->encryptionService = $this->createMock(CredentialEncryptionService::class);
        $this->notificationService = $this->createMock(NotificationService::class);
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->dnsResolver = new FakeDnsResolver();
        $this->clock = new MockClock();
        // The SSRF guard resolves the destination host; without a stub the fake
        // reports "did not resolve" and the guard fails closed.
        $this->dnsResolver->stubHost('example.com', '93.184.216.34');

        $this->service = new WebhookDeliveryService(
            $this->deliveryRepo,
            $this->webhookRepo,
            $this->encryptionService,
            $this->notificationService,
            $this->httpClient,
            new NullLogger(),
            $this->dnsResolver,
            $this->clock,
        );
    }

    public function testGenerateSignature(): void
    {
        $payload = '{"type":"test"}';
        $secret = 'whk_test_secret';

        $signature = $this->service->generateSignature($payload, $secret, 1767225600);

        $this->assertSame(hash_hmac('sha256', '1767225600.' . $payload, $secret), $signature);
        $this->assertSame(64, strlen($signature)); // SHA-256 hex = 64 chars
    }

    public function testProcessEmptyQueue(): void
    {
        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([]);

        $stats = $this->service->processDeliveryQueue();

        $this->assertSame(0, $stats['processed']);
        $this->assertSame(0, $stats['delivered']);
        $this->assertSame(0, $stats['failed']);
        $this->assertSame(0, $stats['cancelled']);
    }

    public function testProcessCancelsDeactivatedWebhook(): void
    {
        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([
            [
                'id' => 1, 'webhook_id' => 10, 'event_type' => 'test',
                'payload' => '{}', 'attempts' => 0, 'max_attempts' => 6,
                'url' => 'https://example.com', 'secret_encrypted' => 'enc',
                'is_active' => false, 'user_id' => 1,
            ],
        ]);

        $this->deliveryRepo->expects($this->once())
            ->method('update')
            ->with(1, $this->callback(fn (array $data) => $data['status'] === 'cancelled'));

        $stats = $this->service->processDeliveryQueue();

        $this->assertSame(1, $stats['cancelled']);
    }

    public function testProcessDeliversSuccessfully(): void
    {
        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([
            [
                'id' => 1, 'webhook_id' => 10, 'event_type' => 'zone.created',
                'payload' => '{"type":"zone.created"}', 'attempts' => 0, 'max_attempts' => 6,
                'url' => 'https://example.com/webhook', 'secret_encrypted' => 'enc',
                'is_active' => true, 'user_id' => 1,
            ],
        ]);

        $this->encryptionService->method('decrypt')->willReturn(['secret' => 'whk_test']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->willReturn('OK');
        $this->httpClient->method('request')->willReturn($response);

        $updates = [];
        $this->deliveryRepo->method('update')->willReturnCallback(function (int $id, array $data) use (&$updates): void {
            $updates[] = $data;
        });

        $this->webhookRepo->expects($this->once())->method('resetFailureCount')->with(10);

        $stats = $this->service->processDeliveryQueue();

        $this->assertSame(1, $stats['delivered']);
        $this->assertSame(1, $updates[0]['attempts'], 'the attempt is counted before the request');
        $this->assertArrayNotHasKey('status', $updates[0]);
        $this->assertSame('delivered', $updates[1]['status']);
    }

    public function testASlowEndpointEndsTheTurnOfItsAccountOnly(): void
    {
        $row = [
            'webhook_id' => 10, 'event_type' => 'test', 'payload' => '{}', 'attempts' => 0, 'max_attempts' => 6,
            'url' => 'https://example.com/webhook', 'secret_encrypted' => 'enc', 'is_active' => true,
        ];
        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([
            ['id' => 1, 'user_id' => 1] + $row, ['id' => 2, 'user_id' => 1] + $row, ['id' => 3, 'user_id' => 2] + $row,
        ]);
        $this->encryptionService->method('decrypt')->willReturn(['secret' => 'whk_test']);
        $touched = [];
        $this->deliveryRepo->method('update')->willReturnCallback(function (int $id) use (&$touched): void {
            $touched[$id] = true;
        });
        $service = new WebhookDeliveryService(
            $this->deliveryRepo,
            $this->webhookRepo,
            $this->encryptionService,
            $this->notificationService,
            new MockHttpClient(function (): MockResponse {
                $this->clock->sleep(10);

                return new MockResponse('');
            }),
            new NullLogger(),
            $this->dnsResolver,
            $this->clock,
        );

        $this->assertSame(2, $service->processDeliveryQueue()['processed']);
        $this->assertSame([1, 3], array_keys($touched));
    }

    public function testOnlyTheStartOfALongAnswerIsRead(): void
    {
        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([
            [
                'id' => 1, 'webhook_id' => 10, 'event_type' => 'test',
                'payload' => '{}', 'attempts' => 0, 'max_attempts' => 6,
                'url' => 'https://example.com/webhook', 'secret_encrypted' => 'enc',
                'is_active' => true, 'user_id' => 1,
            ],
        ]);
        $this->encryptionService->method('decrypt')->willReturn(['secret' => 'whk_test']);
        $response = new MockResponse(array_fill(0, 1000, str_repeat('a', 512)));
        $updates = [];
        $this->deliveryRepo->method('update')->willReturnCallback(function (int $id, array $data) use (&$updates): void {
            $updates[] = $data;
        });

        $service = new WebhookDeliveryService(
            $this->deliveryRepo,
            $this->webhookRepo,
            $this->encryptionService,
            $this->notificationService,
            new MockHttpClient($response),
            new NullLogger(),
            $this->dnsResolver,
            $this->clock,
        );

        $this->assertSame(1, $service->processDeliveryQueue()['delivered']);
        $this->assertSame(str_repeat('a', 1024), $updates[1]['last_response_body']);
    }

    /**
     * The delivery-time half of the rebinding guard: a URL that passed
     * validation months ago is re-resolved before the socket, and an answer
     * inside a private range stops the delivery outright – no retry, because a
     * retry would just repeat the SSRF attempt.
     */
    public function testDeliveryIsBlockedWhenTheHostNowResolvesIntoAPrivateRange(): void
    {
        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([
            [
                'id' => 1, 'webhook_id' => 10, 'event_type' => 'zone.created',
                'payload' => '{}', 'attempts' => 0, 'max_attempts' => 6,
                'url' => 'https://hooks.partner.net/webhook', 'secret_encrypted' => 'enc',
                'is_active' => true, 'user_id' => 1,
            ],
        ]);
        $this->encryptionService->method('decrypt')->willReturn(['secret' => 'whk_test']);
        $this->dnsResolver->stubHost('hooks.partner.net', '169.254.169.254');

        $this->httpClient->expects($this->never())->method('request');
        $this->deliveryRepo->expects($this->once())
            ->method('update')
            ->with(1, $this->callback(fn (array $data) => $data['status'] === 'failed'
                && $data['last_error'] === 'Destination resolved to a private IP address'
                && $data['next_attempt_at'] === null));

        $stats = $this->service->processDeliveryQueue();

        $this->assertSame(1, $stats['failed']);
    }

    public function testDeliveryIsBlockedWhenTheHostStopsResolving(): void
    {
        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([
            [
                'id' => 1, 'webhook_id' => 10, 'event_type' => 'zone.created',
                'payload' => '{}', 'attempts' => 0, 'max_attempts' => 6,
                'url' => 'https://gone.partner.net/webhook', 'secret_encrypted' => 'enc',
                'is_active' => true, 'user_id' => 1,
            ],
        ]);
        $this->encryptionService->method('decrypt')->willReturn(['secret' => 'whk_test']);

        // Unstubbed: the resolver returns the host unchanged and the guard fails
        // closed rather than posting to whatever the name might mean now.
        $this->httpClient->expects($this->never())->method('request');

        $this->assertSame(1, $this->service->processDeliveryQueue()['failed']);
    }

    public function testProcessSchedulesRetryOnFailure(): void
    {
        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([
            [
                'id' => 1, 'webhook_id' => 10, 'event_type' => 'test',
                'payload' => '{}', 'attempts' => 0, 'max_attempts' => 6,
                'url' => 'https://example.com/webhook', 'secret_encrypted' => 'enc',
                'is_active' => true, 'user_id' => 1,
            ],
        ]);

        $this->encryptionService->method('decrypt')->willReturn(['secret' => 'whk_test']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(500);
        $response->method('getContent')->willReturn('Internal Server Error');
        $this->httpClient->method('request')->willReturn($response);

        $last = [];
        $this->deliveryRepo->method('update')->willReturnCallback(function (int $id, array $data) use (&$last): void {
            $last = $data;
        });

        $stats = $this->service->processDeliveryQueue();

        $this->assertSame(1, $stats['failed']);
        $this->assertSame(1, $last['attempts']);
        $this->assertNotNull($last['next_attempt_at']);
        $this->assertStringContainsString('HTTP 500', $last['last_error']);
    }

    public function testHttpRequestIncludesSignatureHeaders(): void
    {
        $payload = '{"type":"test"}';

        $this->deliveryRepo->method('findPendingDeliveries')->willReturn([
            [
                'id' => 1, 'webhook_id' => 10, 'event_type' => 'test',
                'payload' => $payload, 'attempts' => 0, 'max_attempts' => 6,
                'url' => 'https://example.com/webhook', 'secret_encrypted' => 'enc',
                'is_active' => true, 'user_id' => 1,
            ],
        ]);

        $this->encryptionService->method('decrypt')->willReturn(['secret' => 'test_secret']);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getContent')->willReturn('');

        $this->httpClient->expects($this->once())
            ->method('request')
            ->with('POST', 'https://example.com/webhook', $this->callback(function (array $options) use ($payload): bool {
                $headers = $options['headers'] ?? [];
                $signed = $headers['X-Nimisto-Timestamp'] . '.' . $payload;
                return $headers['Content-Type'] === 'application/json'
                    && $headers['X-Nimisto-Signature'] === 'sha256=' . hash_hmac('sha256', $signed, 'test_secret')
                    && $options['resolve'] === ['example.com' => '93.184.216.34']
                    && $options['max_duration'] > 0
                    && $headers['X-Nimisto-Event'] === 'test'
                    && $headers['X-Nimisto-Delivery'] === '1'
                    && $headers['User-Agent'] === 'Nimisto-Webhook/1.0';
            }))
            ->willReturn($response);

        $this->service->processDeliveryQueue();
    }
}
