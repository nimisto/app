<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Tests\Functional\FunctionalTestCase;

class ActivityControllerTest extends FunctionalTestCase
{
    public function testActivityLogRequiresLogin(): void
    {
        $this->client->request('GET', '/settings/activity');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testActivityLogReturns200(): void
    {
        $this->loginAsNewUser('func-activity@test.local');

        $this->client->request('GET', '/settings/activity');

        $this->assertResponseIsSuccessful();
    }

    public function testActivityLogWithFilters(): void
    {
        $this->loginAsNewUser('func-activity-filter@test.local');

        $this->client->request('GET', '/settings/activity?action=login&sort=newest');

        $this->assertResponseIsSuccessful();
    }

    public function testActivityLogAdminCanFilterByUser(): void
    {
        $this->loginAsAdmin('func-activity-admin@test.local');

        $this->client->request('GET', '/settings/activity?user_filter=mine');

        $this->assertResponseIsSuccessful();
    }
}
