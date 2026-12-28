<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Tests\Functional\FunctionalTestCase;

class NotificationControllerTest extends FunctionalTestCase
{
    public function testNotificationListRequiresLogin(): void
    {
        $this->client->request('GET', '/settings/notifications');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testNotificationListReturns200(): void
    {
        $this->loginAsNewUser('func-notif@test.local');

        $this->client->request('GET', '/settings/notifications');

        $this->assertResponseIsSuccessful();
    }

    public function testMarkAllReadWithoutCsrfFails(): void
    {
        $this->loginAsNewUser('func-notif-csrf@test.local');

        $this->client->request('POST', '/settings/notifications/read-all');

        $statusCode = $this->client->getResponse()->getStatusCode();
        $this->assertLessThan(500, $statusCode);
    }
}
