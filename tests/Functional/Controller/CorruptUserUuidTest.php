<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Tests\Functional\FunctionalTestCase;

/**
 * Every page that links to a user must survive a `users.uuid` it cannot build that
 * link from.
 *
 * `admin_user_edit` constrains `{uuid}` and `path()` throws when the value fails
 * the constraint, which took the whole dashboard to a 500 over one malformed row.
 * Three test classes had quietly worked around it by rewriting the uuid column
 * before loading a page, so the fragility was known and never asserted. These
 * tests assert it instead: the row renders without a link and the page still
 * serves. The URL itself comes from one owner, `admin_user_url()`.
 *
 * @see \App\Twig\AppExtension::adminUserUrl() the owner, unit-tested separately
 */
class CorruptUserUuidTest extends FunctionalTestCase
{
    /** A uuid no route can accept: 32 hex characters, no dashes. */
    private function corruptUuidOf(int $userId): string
    {
        $uuid = bin2hex(random_bytes(16));
        $this->db->executeStatement('UPDATE users SET uuid = ? WHERE id = ?', [$uuid, $userId]);

        return $uuid;
    }

    public function testDashboardStillRendersWhenARecentSignupHasACorruptUuid(): void
    {
        $this->loginAsAdmin('func-dash-signups-admin@test.local');

        // Production never writes such a uuid, but a restored or hand-edited row can.
        $victim = $this->createTestUser('func-dash-signups-corrupt@test.local');
        $corruptUuid = $this->corruptUuidOf($victim->getId());

        $crawler = $this->client->request('GET', '/dashboard');

        $this->assertResponseIsSuccessful();

        $html = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString(
            $this->testEmail('func-dash-signups-corrupt@test.local'),
            $crawler->filter('body')->text(),
            'the corrupt row is still listed, just without a link',
        );
        $this->assertStringNotContainsString(
            '/admin/users/' . $corruptUuid . '/edit',
            $html,
            'no edit link is built for a uuid that cannot be routed',
        );
    }

    /**
     * The ordinary case: a well-formed uuid still gets its link, so the guard did
     * not simply drop the feature.
     */
    public function testARecentSignupWithAValidUuidKeepsItsEditLink(): void
    {
        $this->loginAsAdmin('func-dash-signups-ok-admin@test.local');
        $user = $this->createTestUser('func-dash-signups-ok@test.local');

        $this->client->request('GET', '/dashboard');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            '/admin/users/' . $user->getUuid() . '/edit',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    /**
     * The admin user list carries the same exposure twice (the name cell and the
     * row menu), and it is the page an operator would reach for to fix the row.
     */
    public function testAdminUserListStillRendersWhenARowHasACorruptUuid(): void
    {
        $this->loginAsAdmin('func-list-corrupt-admin@test.local');
        $victim = $this->createTestUser('func-list-corrupt@test.local');
        $corruptUuid = $this->corruptUuidOf($victim->getId());

        $crawler = $this->client->request('GET', '/admin/users?search=func-list-corrupt');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            $this->testEmail('func-list-corrupt@test.local'),
            $crawler->filter('body')->text(),
            'the corrupt row is still listed',
        );
        $this->assertStringNotContainsString(
            '/admin/users/' . $corruptUuid . '/edit',
            (string) $this->client->getResponse()->getContent(),
        );
    }
}
