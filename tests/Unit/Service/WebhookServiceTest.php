<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\WebhookDeliveryRepository;
use App\Repository\WebhookRepository;
use App\Service\AuditLogService;
use App\Service\CredentialEncryptionService;
use App\Service\PublicIdService;
use App\Service\WebhookService;
use App\Tests\Unit\Support\FakeDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WebhookServiceTest extends TestCase
{
    private WebhookRepository&MockObject $webhookRepo;
    private WebhookDeliveryRepository&MockObject $deliveryRepo;
    private CredentialEncryptionService&MockObject $encryptionService;
    private AuditLogService&MockObject $auditLogService;
    private PublicIdService&MockObject $publicIdService;
    private FakeDnsResolver $dnsResolver;
    private WebhookService $service;

    protected function setUp(): void
    {
        $this->webhookRepo = $this->createMock(WebhookRepository::class);
        $this->deliveryRepo = $this->createMock(WebhookDeliveryRepository::class);
        $this->encryptionService = $this->createMock(CredentialEncryptionService::class);
        $this->auditLogService = $this->createMock(AuditLogService::class);
        $this->publicIdService = $this->createMock(PublicIdService::class);
        $this->dnsResolver = new FakeDnsResolver();
        // The SSRF guard resolves the destination host; without a stub the fake
        // reports "did not resolve" and the guard fails closed.
        $this->dnsResolver->stubHost('example.com', '93.184.216.34');

        $this->service = new WebhookService(
            $this->webhookRepo,
            $this->deliveryRepo,
            $this->encryptionService,
            $this->auditLogService,
            $this->publicIdService,
            $this->dnsResolver,
        );
    }

    public function testGetAvailableEvents(): void
    {
        $events = WebhookService::getAvailableEvents();

        $this->assertContains('zone.created', $events);
        $this->assertContains('zone.updated', $events);
        $this->assertContains('zone.deleted', $events);
        $this->assertContains('record.created', $events);
        $this->assertContains('record.updated', $events);
        $this->assertContains('record.deleted', $events);
        $this->assertContains('dnssec.enabled', $events);
        $this->assertContains('dnssec.disabled', $events);
        $this->assertContains('zone.health.problem', $events);
        $this->assertContains('zone.health.resolved', $events);
    }

    public function testValidateCreateRequiresUrl(): void
    {
        $errors = $this->service->validateCreate('', ['zone.created'], 1);
        $this->assertArrayHasKey('url', $errors);
    }

    public function testValidateCreateRequiresHttps(): void
    {
        $errors = $this->service->validateCreate('ftp://example.com', ['zone.created'], 1);
        $this->assertArrayHasKey('url', $errors);
    }

    public function testValidateCreateRejectsPrivateUrl(): void
    {
        $errors = $this->service->validateCreate('https://127.0.0.1/webhook', ['zone.created'], 1);
        $this->assertArrayHasKey('url', $errors);

        $errors = $this->service->validateCreate('https://localhost/webhook', ['zone.created'], 1);
        $this->assertArrayHasKey('url', $errors);
    }

    public function testValidateCreateRequiresEvents(): void
    {
        $errors = $this->service->validateCreate('https://example.com/webhook', [], 1);
        $this->assertArrayHasKey('events', $errors);
    }

    public function testValidateCreateRejectsInvalidEvents(): void
    {
        $errors = $this->service->validateCreate('https://example.com/webhook', ['fake.event'], 1);
        $this->assertArrayHasKey('events', $errors);
    }

    public function testValidateCreateChecksQuota(): void
    {
        $this->webhookRepo->method('countByUserId')->willReturn(10);

        $errors = $this->service->validateCreate('https://example.com/webhook', ['zone.created'], 1);
        $this->assertArrayHasKey('_global', $errors);
    }

    public function testValidateCreatePassesForValidInput(): void
    {
        $this->webhookRepo->method('countByUserId')->willReturn(0);

        $errors = $this->service->validateCreate('https://example.com/webhook', ['zone.created', 'record.created'], 1);
        $this->assertSame([], $errors);
    }

    /**
     * The DNS-rebinding branch, which is the only reason the guard resolves at
     * all: a hostname that looks public but answers with an address inside our
     * network. The literal-IP and internal-TLD branches never reach the
     * resolver, so this is the one the seam actually protects.
     *
     * @param string $ip the address the destination hostname resolves to
     */
    #[DataProvider('privateAddresses')]
    public function testCreateIsRefusedWhenTheHostResolvesIntoAPrivateRange(string $ip): void
    {
        $this->webhookRepo->method('countByUserId')->willReturn(0);
        $this->dnsResolver->stubHost('hooks.partner.net', $ip);

        $errors = $this->service->validateCreate('https://hooks.partner.net/hook', ['zone.created'], 1);

        $this->assertSame('settings.webhooks.url_private', $errors['url']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function privateAddresses(): array
    {
        return [
            'loopback' => ['127.0.0.1'],
            'RFC1918 /8' => ['10.0.0.5'],
            'RFC1918 /12' => ['172.16.4.4'],
            'RFC1918 /16' => ['192.168.1.1'],
            'link-local metadata endpoint' => ['169.254.169.254'],
        ];
    }

    public function testCreateIsRefusedWhenTheHostDoesNotResolveAtAll(): void
    {
        $this->webhookRepo->method('countByUserId')->willReturn(0);

        // Nothing stubbed: the resolver hands the host back unchanged, and the
        // guard fails closed rather than letting an unknown destination through.
        $errors = $this->service->validateCreate('https://hooks.partner.net/hook', ['zone.created'], 1);

        $this->assertSame('settings.webhooks.url_private', $errors['url']);
    }

    public function testCreateWebhookGeneratesSecret(): void
    {
        $this->encryptionService->method('encrypt')->willReturn('encrypted_data');
        $this->webhookRepo->method('create')->willReturn(42);

        $result = $this->service->createWebhook(1, 'https://example.com/webhook', ['zone.created'], 'Test');

        $this->assertSame(42, $result['id']);
        $this->assertStringStartsWith('whk_', $result['secret']);
        $this->assertSame(44, strlen($result['secret'])); // whk_ (4) + 40 random chars
    }

    public function testCreateWebhookLogsAudit(): void
    {
        $this->encryptionService->method('encrypt')->willReturn('encrypted_data');
        $this->webhookRepo->method('create')->willReturn(1);

        $this->auditLogService->expects($this->once())
            ->method('logAction')
            ->with('webhook.create', 'webhook', '1', $this->anything());

        $this->service->createWebhook(1, 'https://example.com', ['zone.created'], null);
    }

    public function testDeleteWebhookReturnsFalseIfNotFound(): void
    {
        $this->webhookRepo->method('findByIdAndUserId')->willReturn(null);

        $this->assertFalse($this->service->deleteWebhook(999, 1));
    }

    public function testDeleteWebhookReturnsTrueOnSuccess(): void
    {
        $this->webhookRepo->method('findByIdAndUserId')->willReturn([
            'id' => 1, 'url' => 'https://example.com', 'user_id' => 1,
        ]);

        $this->webhookRepo->expects($this->once())->method('delete')->with(1);

        $this->assertTrue($this->service->deleteWebhook(1, 1));
    }

    public function testToggleWebhookFlipsState(): void
    {
        $this->webhookRepo->method('findByIdAndUserId')->willReturn([
            'id' => 1, 'is_active' => true, 'failure_count' => 0,
        ]);

        $this->webhookRepo->expects($this->once())
            ->method('update')
            ->with(1, $this->callback(function (array $data): bool {
                // Toggling an active webhook off: is_active flips to 0,
                // failure_count is preserved (reset to 0 only when re-enabling).
                return $data['is_active'] === 0 && $data['failure_count'] === 0;
            }));

        $result = $this->service->toggleWebhook(1, 1);
        $this->assertFalse($result);
    }

    public function testDispatchIgnoresUnknownEventType(): void
    {
        $this->webhookRepo->expects($this->never())->method('findActiveByUserIdAndEventType');

        $this->service->dispatch('unknown.event', [], 1);
    }

    public function testDispatchSkipsWhenNoWebhooksSubscribed(): void
    {
        $this->webhookRepo->method('findActiveByUserIdAndEventType')->willReturn([]);
        $this->deliveryRepo->expects($this->never())->method('create');

        $this->service->dispatch('zone.created', ['zone' => ['name' => 'example.com']], 1);
    }

    public function testDispatchCreatesDeliveryForEachWebhook(): void
    {
        $this->webhookRepo->method('findActiveByUserIdAndEventType')->willReturn([
            ['id' => 1],
            ['id' => 2],
        ]);

        $this->deliveryRepo->expects($this->exactly(2))->method('create');
        $this->webhookRepo->expects($this->exactly(2))->method('updateLastTriggered');

        $this->service->dispatch('zone.created', ['zone' => ['name' => 'example.com']], 1);
    }

    public function testTheZoneLeavesWithItsPublicId(): void
    {
        $this->webhookRepo->method('findActiveByUserIdAndEventType')->willReturn([['id' => 1]]);
        $this->publicIdService->method('encode')->willReturnCallback(static fn (string $type, int $id): string => $type . '-' . $id);
        $this->deliveryRepo->expects($this->once())->method('create')
            ->with($this->callback(static fn (array $d): bool => json_decode($d['payload'], true)['data']['zone']['id'] === 'zone-42'));

        $this->service->dispatch('zone.created', ['zone' => ['id' => '42', 'name' => 'example.com']], 1);
    }

    public function testSendTestEventCreatesDelivery(): void
    {
        $this->webhookRepo->method('findByIdAndUserId')->willReturn([
            'id' => 1, 'user_id' => 1,
        ]);

        $this->deliveryRepo->expects($this->once())
            ->method('create')
            ->with($this->callback(function (array $data): bool {
                return $data['event_type'] === 'test' && $data['status'] === 'pending';
            }));

        $this->assertTrue($this->service->sendTestEvent(1, 1));
    }
}
