<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api;

use App\Tests\Functional\FunctionalTestCase;

class NsGroupControllerTest extends FunctionalTestCase
{
    public function testNsGroupsListRequiresAuth(): void
    {
        $this->client->request('GET', '/api/v1/ns-groups', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(401);
    }

    public function testNsGroupsListReturnsData(): void
    {
        $user = $this->createTestUser('func-api-nsgroup@test.local');
        $apiKey = $this->createApiKey($user->getId());

        $this->apiRequest('GET', '/api/v1/ns-groups', $apiKey);

        $this->assertResponseIsSuccessful();
        $body = $this->getJsonResponse();
        $this->assertSame('success', $body['status']);
        $this->assertIsArray($body['data']);

        // Each NS group should have id, name, slug
        if (\count($body['data']) > 0) {
            $group = $body['data'][0];
            $this->assertArrayHasKey('id', $group);
            $this->assertArrayHasKey('name', $group);
        }
    }
}
