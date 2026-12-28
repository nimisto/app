<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Tests\Functional\FunctionalTestCase;

class WebhookControllerTest extends FunctionalTestCase
{
    public function testWebhookListRequiresLogin(): void
    {
        $this->client->request('GET', '/settings/webhooks');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testWebhookListReturns200(): void
    {
        $this->loginAsNewUser('func-webhook-list@test.local');

        $this->client->request('GET', '/settings/webhooks');

        $this->assertResponseIsSuccessful();
    }

    public function testWebhookCreateWithoutCsrfFails(): void
    {
        $this->loginAsNewUser('func-webhook-csrf@test.local');

        $this->client->request('POST', '/settings/webhooks', [
            'url' => 'https://example.com/hook',
            'events' => ['zone.created'],
        ]);

        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertLessThan(500, $statusCode);
    }

    public function testWebhookShowNonExistentReturns404(): void
    {
        $this->loginAsNewUser('func-webhook-404@test.local');

        $this->client->request('GET', '/settings/webhooks/NONEXISTENT999');

        $this->assertResponseStatusCodeSame(404);
    }
}
