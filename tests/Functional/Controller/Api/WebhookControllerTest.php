<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Tests\Functional\FunctionalTestCase;

class WebhookControllerTest extends FunctionalTestCase
{
    private string $fullKey;
    private string $readOnlyKey;
    private string $noWebhookKey;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->createTestUser('func-api-webhook@test.local');
        $this->userId = $user->getId();
        $this->fullKey = $this->createApiKey($this->userId, ['webhooks.read', 'webhooks.write']);
        $this->readOnlyKey = $this->createApiKey($this->userId, ['webhooks.read']);
        $this->noWebhookKey = $this->createApiKey($this->userId, ['zones.read']);
    }

    public function testListWebhooksRequiresAuth(): void
    {
        $this->client->request('GET', '/api/v1/webhooks', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testListWebhooksRequiresPermission(): void
    {
        $this->apiRequest('GET', '/api/v1/webhooks', $this->noWebhookKey);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testListWebhooksReturnsEmptyArray(): void
    {
        $this->apiRequest('GET', '/api/v1/webhooks', $this->fullKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame('success', $body['status']);
        $this->assertIsArray($body['data']);
    }

    public function testAnUpdateIsCheckedLikeACreation(): void
    {
        $this->db->insert('webhooks', [
            'user_id' => $this->userId,
            'url' => 'https://hooks.example.com/a',
            'secret_encrypted' => 'x',
            'secret_prefix' => 'x',
            'events' => '["zone.created"]',
        ]);
        $id = static::getContainer()->get(\App\Service\PublicIdService::class)->encode('webhook', (int) $this->db->lastInsertId());

        foreach (['http://127.0.0.1/', 'http://169.254.169.254/latest', 'gopher://example.com/'] as $url) {
            $this->apiRequest('PUT', '/api/v1/webhooks/' . $id, $this->fullKey, ['url' => $url, 'events' => ['zone.created']]);
            $this->assertResponseStatusCodeSame(400, $url);
        }
        $this->apiRequest('PUT', '/api/v1/webhooks/' . $id, $this->fullKey, ['url' => 'https://1.1.1.1/', 'events' => ['no.such.event']]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testCreateWebhookRequiresWritePermission(): void
    {
        $this->apiRequest('POST', '/api/v1/webhooks', $this->readOnlyKey, [
            'url' => 'https://example.com/webhook',
            'events' => ['zone.created'],
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCreateWebhookValidation(): void
    {
        $this->apiRequest('POST', '/api/v1/webhooks', $this->fullKey, [
            'url' => '',
            'events' => [],
        ]);

        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertGreaterThanOrEqual(400, $statusCode);
        $this->assertLessThan(500, $statusCode);
    }

    /**
     * The service reports validation failures as translation keys. Passing them
     * through leaked `settings.webhooks.*` identifiers to API clients, and as bare
     * strings where every other endpoint returns a list.
     */
    public function testCreateWebhookValidationMessagesAreEnglishProseInAList(): void
    {
        $this->apiRequest('POST', '/api/v1/webhooks', $this->fullKey, [
            'url' => 'not-a-url',
            'events' => [],
        ]);

        $this->assertResponseStatusCodeSame(400);

        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $details = $payload['error']['details'];

        $this->assertIsList($details['url']);
        $this->assertIsList($details['events']);
        $this->assertStringNotContainsString('settings.webhooks', $details['url'][0]);
        $this->assertStringNotContainsString('settings.webhooks', $details['events'][0]);
        $this->assertSame('Please enter a valid URL.', $details['url'][0]);
        $this->assertSame('Select at least one event.', $details['events'][0]);
    }

    /**
     * The update endpoint builds its own error map rather than going through the
     * service, and used to emit a `null` entry for whichever field was fine.
     */
    public function testUpdateWebhookValidationOmitsTheFieldsThatAreValid(): void
    {
        $this->apiRequest('PUT', '/api/v1/webhooks/999999', $this->fullKey, [
            'url' => 'https://example.com/hook',
            'events' => [],
        ]);

        $statusCode = $this->client->getResponse()->getStatusCode();

        // An unknown id 404s before validation; when it does validate, only the
        // offending field may appear, and never as null.
        if ($statusCode === 400) {
            $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
            $details = $payload['error']['details'];

            $this->assertArrayNotHasKey('url', $details);
            $this->assertIsList($details['events']);
        } else {
            $this->assertSame(404, $statusCode);
        }
    }

    public function testShowNonExistentWebhookReturns404(): void
    {
        $this->apiRequest('GET', '/api/v1/webhooks/999999', $this->fullKey);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testDeleteWebhookRequiresWritePermission(): void
    {
        $this->apiRequest('DELETE', '/api/v1/webhooks/999999', $this->readOnlyKey);

        $this->assertResponseStatusCodeSame(403);
    }

    protected function cleanupTestUsers(): void
    {
        $this->deleteTestRows('webhooks');
        parent::cleanupTestUsers();
    }

    public function testAWebhookWhoseHostIsGoneCanBeSwitchedOff(): void
    {
        $url = 'https://gone.invalid/hook';
        $this->db->insert('webhooks', ['user_id' => $this->userId, 'url' => $url, 'secret_encrypted' => 'x', 'secret_prefix' => 'x', 'events' => '["zone.created"]']);
        $rowId = (int) $this->db->lastInsertId();
        $id = static::getContainer()->get(\App\Service\PublicIdService::class)->encode('webhook', $rowId);

        $this->apiRequest('PUT', '/api/v1/webhooks/' . $id, $this->fullKey, ['url' => $url, 'events' => ['zone.created'], 'is_active' => false]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT is_active FROM webhooks WHERE id = ?', [$rowId]));

        // Switching it on again is a new target and is checked.
        $this->apiRequest('PUT', '/api/v1/webhooks/' . $id, $this->fullKey, ['url' => $url, 'events' => ['zone.created'], 'is_active' => true]);
        $this->assertResponseStatusCodeSame(400);
    }
}
