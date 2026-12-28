<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Tests\Functional\FunctionalTestCase;

/**
 * Verifies API response contracts: structure, headers, CORS.
 */
class ApiContractTest extends FunctionalTestCase
{
    private string $apiKey;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->createTestUser('api-contract@test.local');
        $this->apiKey = $this->createApiKey($user->getId(), [
            'zones.read', 'zones.write', 'records.read', 'records.write', 'webhooks.read', 'webhooks.write',
        ]);
    }

    // --- List endpoint structure ---

    public function testZoneListResponseStructure(): void
    {
        $this->apiRequest('GET', '/api/v1/zones', $this->apiKey);

        $this->assertResponseIsSuccessful();
        $json = $this->getJsonResponse();

        $this->assertSame('success', $json['status']);
        $this->assertIsArray($json['data']);
        $this->assertArrayHasKey('meta', $json);
        $this->assertArrayHasKey('page', $json['meta']);
        $this->assertArrayHasKey('per_page', $json['meta']);
        $this->assertArrayHasKey('total', $json['meta']);
        $this->assertArrayHasKey('last_page', $json['meta']);
    }

    public function testWebhookListResponseStructure(): void
    {
        $this->apiRequest('GET', '/api/v1/webhooks', $this->apiKey);

        $this->assertResponseIsSuccessful();
        $json = $this->getJsonResponse();

        $this->assertSame('success', $json['status']);
        $this->assertIsArray($json['data']);
    }

    // --- Error response structure ---

    public function testNotFoundErrorStructure(): void
    {
        $this->apiRequest('GET', '/api/v1/zones/NONEXISTENT999', $this->apiKey);

        $json = $this->getJsonResponse();

        $this->assertSame('error', $json['status']);
        $this->assertArrayHasKey('error', $json);
        $this->assertArrayHasKey('code', $json['error']);
        $this->assertArrayHasKey('message', $json['error']);
    }

    public function testValidationErrorStructure(): void
    {
        $this->apiRequest('POST', '/api/v1/zones', $this->apiKey, []);

        $json = $this->getJsonResponse();

        $this->assertSame('error', $json['status']);
        $this->assertArrayHasKey('code', $json['error']);
    }

    // --- Rate limit headers ---

    public function testRateLimitHeadersPresent(): void
    {
        $userId = (int) $this->db->fetchOne('SELECT user_id FROM api_keys WHERE key_hash = ?', [$this->hashApiKey($this->apiKey)]);
        $this->givenGroupLimits($userId, apiRateLimit: 100);
        $this->apiRequest('GET', '/api/v1/zones', $this->apiKey);

        $headers = $this->client->getResponse()->headers;

        $this->assertNotNull($headers->get('X-RateLimit-Limit'), 'Missing X-RateLimit-Limit header');
        $this->assertNotNull($headers->get('X-RateLimit-Remaining'), 'Missing X-RateLimit-Remaining header');
    }

    // --- CORS ---

    public function testCorsHeadersForAllowedOrigin(): void
    {
        $this->client->request(
            'GET',
            '/api/v1/zones',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $this->apiKey,
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'https://nimisto.local',
            ],
        );

        $this->assertSame(
            'https://nimisto.local',
            $this->client->getResponse()->headers->get('Access-Control-Allow-Origin')
        );
    }

    public function testCorsPreflightReturns204(): void
    {
        $this->client->request(
            'OPTIONS',
            '/api/v1/zones',
            [],
            [],
            [
                'HTTP_ORIGIN' => 'https://nimisto.local',
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            ],
        );

        $this->assertSame(204, $this->client->getResponse()->getStatusCode());
        $this->assertNotNull($this->client->getResponse()->headers->get('Access-Control-Allow-Methods'));
    }

    public function testCorsHeadersAbsentForDisallowedOrigin(): void
    {
        $this->client->request(
            'GET',
            '/api/v1/zones',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $this->apiKey,
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'https://evil.com',
            ],
        );

        $this->assertNull($this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
    }

    // --- Auth contract ---

    public function testApiReturns401WithoutAuth(): void
    {
        $this->client->request('GET', '/api/v1/zones', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(401);
        $json = $this->getJsonResponse();

        $this->assertSame('error', $json['status']);
        $this->assertSame('unauthorized', $json['error']['code']);
    }

    // --- Compat API ---

    public function testCompatApiReturnsXmlByDefault(): void
    {
        $this->client->request('GET', '/dnsmgr');

        $response = $this->client->getResponse();
        $contentType = $response->headers->get('Content-Type', '');

        // Should return XML (either as 401 auth error or 200)
        $this->assertStringContainsString('xml', $contentType);
    }
}
