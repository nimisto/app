<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Tests\Functional\FunctionalTestCase;

/**
 * The dashboard "System & infrastructure" operator section: it renders for an
 * admin (with the moved network-binding card) and never for a non-admin, and the
 * general settings page no longer carries the network-binding block.
 */
class DashboardSystemSectionTest extends FunctionalTestCase
{
    public function testSystemSectionRendersForAdmin(): void
    {
        $this->loginAsAdmin('func-dash-system-admin@test.local');

        $crawler = $this->client->request('GET', '/dashboard');

        $this->assertResponseIsSuccessful();
        // Use decoded text: the "&" in the title is HTML-escaped in the source.
        $text = $crawler->filter('body')->text();
        $this->assertStringContainsString('System & infrastructure', $text);
        // The network-binding card moved here from settings/general.
        $this->assertStringContainsString('Network binding', $text);
    }

    public function testSystemSectionAbsentForNonAdmin(): void
    {
        $this->loginAsNewUser('func-dash-system-user@test.local');

        $this->client->request('GET', '/dashboard');

        // Non-admins are redirected away from the dashboard entirely.
        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringNotContainsString(
            'System & infrastructure',
            (string) $this->client->getResponse()->getContent()
        );
    }

    public function testGeneralSettingsNoLongerShowsNetworkBinding(): void
    {
        $this->loginAsAdmin('func-settings-no-network@test.local');

        $this->client->request('GET', '/admin/settings/general');

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString(
            'Network binding',
            (string) $this->client->getResponse()->getContent()
        );
    }
}
