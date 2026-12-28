<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Dns;

use App\Tests\Functional\FunctionalTestCase;
use Symfony\Component\DomCrawler\Crawler;

class ZoneControllerTest extends FunctionalTestCase
{
    public function testZoneListRequiresLogin(): void
    {
        $this->client->request('GET', '/zones');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testZoneListReturns200ForAuthUser(): void
    {
        $this->loginAsNewUser('func-zonelist@test.local');

        $this->client->request('GET', '/zones');

        $this->assertResponseIsSuccessful();
    }

    /**
     * The /zones filter bar keeps what it does not change: every sort link keeps
     * the status, type and search; the search form carries status, type and sort
     * as hidden fields and its × drops only the search; "Clear all" drops the
     * filters and keeps the search.
     */
    public function testZoneListFilterBarKeepsTheOtherParameters(): void
    {
        $this->loginAsNewUser('func-zonelist-bar@test.local');
        $query = static function (?string $href): array {
            parse_str((string) parse_url((string) $href, PHP_URL_QUERY), $params);

            return $params;
        };

        $crawler = $this->client->request('GET', '/zones?search=abc&status=active&type=master&sort=name_desc');
        $this->assertResponseIsSuccessful();

        $sort = $crawler->filter('main button:contains("Sort:")')->closest('div');
        self::assertNotNull($sort);
        $sorts = $sort->filter('a[role="menuitem"]')->each(static fn (Crawler $a): ?string => $a->attr('href'));
        self::assertCount(4, $sorts);
        foreach (['newest', 'oldest', 'name_asc', 'name_desc'] as $i => $key) {
            self::assertStringStartsWith('/zones?', (string) $sorts[$i]);
            self::assertEquals(['search' => 'abc', 'status' => 'active', 'type' => 'master', 'sort' => $key], $query($sorts[$i]), $key);
        }

        $form = $crawler->filter('main form[method="get"]');
        self::assertCount(1, $form);
        self::assertSame('abc', $form->filter('input[name="search"]')->attr('value'));
        $hidden = [];
        foreach ($form->filter('input[type="hidden"]') as $input) {
            $hidden[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertSame(['status' => 'active', 'type' => 'master', 'sort' => 'name_desc'], $hidden);
        self::assertSame('/zones?status=active&type=master&sort=name_desc', $form->filter('a')->attr('href'), 'the × clears the search only');

        $clearAll = $crawler->filter('main a')->reduce(static fn (Crawler $a): bool => trim($a->text()) === 'Clear all');
        self::assertCount(1, $clearAll);
        self::assertSame('/zones?search=abc', $clearAll->attr('href'));
    }

    public function testZoneCreateFormReturns200(): void
    {
        // A plain user needs nothing but an NS group to create zones.
        $this->loginAsNewUser('func-zonecreate@test.local');
        $this->nsGroupId();

        $this->client->request('GET', '/zones/create');

        $this->assertResponseIsSuccessful();
    }

    public function testWebCreateIdnZoneStoresAce(): void
    {
        $user = $this->loginAsAdmin('func-zone-idn@test.local');
        $nsGroupId = $this->nsGroupId();

        $crawler = $this->client->request('GET', '/zones/create');
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/zones', [
            'domain_name' => 'педсайт.рф',
            'zone_type' => 'master',
            'ns_group_id' => (string) $nsGroupId,
            '_csrf_token' => $token,
        ]);

        // A successful create redirects to the zone list.
        $this->assertResponseRedirects('/zones');

        // The row is stored canonically as ACE (punycode), not the raw UTF-8.
        $stored = $this->db->fetchOne(
            'SELECT domain_name FROM user_domains WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$user->getId()],
        );
        $this->assertSame('xn--80ahcs0aoj.xn--p1ai', $stored);
    }

    public function testWebCreateSlaveZoneHonoursSubmittedNsGroup(): void
    {
        // Admin user: exempt from the slave_zones feature check.
        $user = $this->loginAsAdmin('func-zone-slave-nsgroup@test.local');
        $nsGroupId = $this->createTestNsGroup('picked');

        $crawler = $this->client->request('GET', '/zones/create');
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        // The regression guard. The field itself was always in the *markup*, but
        // inside `<template x-if="zoneType === 'master'">`, so Alpine removed it
        // from the live DOM for a slave zone and the browser posted nothing.
        // DomCrawler descends into <template>, so counting the input alone passes
        // against the broken markup too: what has to be asserted is that the
        // input is *not* inside a template.
        $this->assertGreaterThan(0, $crawler->filter('input[name="ns_group_id"]')->count());
        $this->assertSame(0, $crawler->filter('template input[name="ns_group_id"]')->count());

        $this->client->request('POST', '/zones', [
            'domain_name' => 'slave-nsgroup-' . self::testToken() . '.test',
            'zone_type' => 'slave',
            'master_ip' => '198.51.100.9',
            'ns_group_id' => (string) $nsGroupId,
            '_csrf_token' => $token,
        ]);

        $this->assertResponseRedirects('/zones');

        $stored = $this->db->fetchAssociative(
            'SELECT ns_group_id, type FROM user_domains WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$user->getId()],
        );
        $this->assertSame($nsGroupId, (int) $stored['ns_group_id']);
        $this->assertSame('slave', $stored['type']);
    }

    public function testWebCreateRejectsNsGroupNotAvailableToUser(): void
    {
        // A regular user: admins deliberately keep access to every active group.
        $user = $this->loginAsNewUser('func-zone-nsgroup-denied@test.local');
        // One group this user may use, so the form is offered at all.
        $this->nsGroupId();

        $foreignUserGroupId = $this->foreignUserGroupId($user->getUserGroupId());
        $nsGroupId = $this->createTestNsGroup('denied');
        $this->db->executeStatement(
            'INSERT INTO ns_group_user_groups (ns_group_id, user_group_id) VALUES (?, ?)',
            [$nsGroupId, $foreignUserGroupId],
        );

        $crawler = $this->client->request('GET', '/zones/create');
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $rendered = $this->client->request('POST', '/zones', [
            'domain_name' => 'nsgroup-denied-' . self::testToken() . '.test',
            'zone_type' => 'master',
            'ns_group_id' => (string) $nsGroupId,
            '_csrf_token' => $token,
        ]);

        // Form re-rendered with a field error, no redirect, and nothing created.
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'This NS group is not available for your account.',
            (string) $this->client->getResponse()->getContent(),
        );
        $this->assertNsGroupSelectorFallsBackToFirstOption($rendered);
        $this->assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$user->getId()]),
        );
    }

    public function testChangeNsGroupMovesTheZone(): void
    {
        // Admin: every active group is available to them.
        $user = $this->loginAsAdmin('func-zone-nsgroup-move@test.local');
        $targetGroupId = $this->createTestNsGroup('move-target', true);
        $zoneId = $this->createTestZone($user->getId(), 'nsgroup-move');
        $publicId = $this->publicZoneId($zoneId);

        $this->client->request('POST', '/zones/' . $publicId . '/ns-group', [
            'ns_group_id' => (string) $targetGroupId,
            '_token' => $this->nsGroupFormToken($publicId),
        ]);

        $this->assertResponseRedirects('/zones/' . $publicId);
        $this->assertSame(
            $targetGroupId,
            (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]),
        );
    }

    public function testChangeNsGroupRejectsAGroupTheOwnerMayNotUse(): void
    {
        // A regular user: admins deliberately keep access to every active group.
        $user = $this->loginAsNewUser('func-zone-nsgroup-move-denied@test.local');

        $foreignUserGroupId = $this->foreignUserGroupId($user->getUserGroupId());
        // One group this user may use, so the action (and its CSRF token) is
        // offered at all, and one restricted to a user group they are not in.
        $this->createTestNsGroup('move-allowed', true);
        $targetGroupId = $this->createTestNsGroup('move-denied', true);
        $this->db->executeStatement(
            'INSERT INTO ns_group_user_groups (ns_group_id, user_group_id) VALUES (?, ?)',
            [$targetGroupId, $foreignUserGroupId],
        );

        $zoneId = $this->createTestZone($user->getId(), 'nsgroup-move-denied');
        $originalGroupId = (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]);
        $publicId = $this->publicZoneId($zoneId);
        $token = $this->nsGroupFormToken($publicId);

        $this->client->request('POST', '/zones/' . $publicId . '/ns-group', [
            'ns_group_id' => (string) $targetGroupId,
            '_token' => $token,
        ]);

        // Without the explicit NsGroupUnavailableException catch this is a 500,
        // because ExceptionSubscriber maps /api paths only. The flash is read
        // from the session rather than the rendered page: the toast escapes it
        // for JS, so the prose is not in the markup verbatim.
        $this->assertResponseRedirects('/zones/' . $publicId);
        $flashes = $this->client->getRequest()->getSession()->getFlashBag()->peekAll();
        $this->assertSame(['zone.error.ns_group_unavailable'], $flashes['error'] ?? []);
        $this->assertSame(
            $originalGroupId,
            (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]),
        );
    }

    public function testChangeNsGroupRequiresCsrf(): void
    {
        $user = $this->loginAsAdmin('func-zone-nsgroup-csrf@test.local');
        $targetGroupId = $this->createTestNsGroup('move-csrf', true);
        $zoneId = $this->createTestZone($user->getId(), 'nsgroup-csrf');
        $originalGroupId = (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]);

        $this->client->request('POST', '/zones/' . $this->publicZoneId($zoneId) . '/ns-group', [
            'ns_group_id' => (string) $targetGroupId,
        ]);

        $this->assertSame(
            $originalGroupId,
            (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]),
            'the zone must not move without a valid CSRF token',
        );
    }

    public function testChangeNsGroupDeniedForAnotherUsersZone(): void
    {
        $owner = $this->createTestUser('func-zone-nsgroup-owner@test.local');
        $zoneId = $this->createTestZone($owner->getId(), 'nsgroup-foreign');
        $originalGroupId = (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]);
        $targetGroupId = $this->createTestNsGroup('move-foreign', true);

        $this->loginAsNewUser('func-zone-nsgroup-intruder@test.local');
        $publicId = $this->publicZoneId($zoneId);

        // No token: the voter runs before the CSRF check, so a foreign zone is
        // refused before the token is ever looked at.
        $this->client->request('POST', '/zones/' . $publicId . '/ns-group', [
            'ns_group_id' => (string) $targetGroupId,
        ]);

        $this->assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
        $this->assertSame(
            $originalGroupId,
            (int) $this->db->fetchOne('SELECT ns_group_id FROM user_domains WHERE id = ?', [$zoneId]),
        );
    }

    public function testZoneDeleteRequiresCsrf(): void
    {
        $user = $this->loginAsNewUser('func-zonedelete@test.local');

        // Create a zone for this user
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$user->getId(), 'func-zonedelete.test', $this->nsGroupId(), 'active']
        );
        $zoneId = $this->db->lastInsertId();

        // Get the public_id (or use numeric ID)
        // Try to delete without CSRF
        $this->client->request('POST', '/zones/' . $zoneId . '/delete');

        // Should fail – either CSRF error or redirect
        $statusCode = $this->client->getResponse()->getStatusCode();
        // Zone should still exist
        $exists = $this->db->fetchOne('SELECT id FROM user_domains WHERE id = ?', [$zoneId]);
        $this->assertNotFalse($exists, 'Zone should not be deleted without CSRF token');
    }

    /**
     * An active master zone in this process's default NS group, owned by $userId.
     *
     * @return int the new `user_domains` id
     */
    private function createTestZone(int $userId, string $suffix): int
    {
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, type, status, sync_status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$userId, $suffix . '-' . self::testToken() . '.test', $this->nsGroupId(), 'master', 'active', 'synced']
        );

        return (int) $this->db->lastInsertId();
    }

    /** The opaque public id the zone routes take, for a zone created directly in SQL. */
    private function publicZoneId(int $zoneId): string
    {
        return static::getContainer()->get(\App\Service\PublicIdService::class)->encode('zone', $zoneId);
    }

    /**
     * Render the zone page and take the change-NS-group form's CSRF token from
     * it, the way every other mutation test in this suite gets one – and the way
     * a browser does. The form is only in the markup when the owner has two or
     * more groups to choose from, which is exactly the precondition the action
     * is offered under.
     */
    private function nsGroupFormToken(string $publicId): string
    {
        $crawler = $this->client->request('GET', '/zones/' . $publicId);
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[action$="/ns-group"]');
        $this->assertGreaterThan(0, $form->count(), 'the change-NS-group modal must render when two groups are available');

        // The fourth caller of the shared selector, held to the same invariants
        // as the three creation forms.
        $this->assertNsGroupSelectorFallsBackToFirstOption($crawler);

        return (string) $form->filter('input[name="_token"]')->attr('value');
    }

    protected function tearDown(): void
    {
        // A move re-provisions the zone, so it really exists on the dev PowerDNS
        // afterwards - the suite runs against the development stack (backlog
        // A2), and a leaked zone there outlives the database row.
        $this->deleteTestZonesFromPowerDns();

        // Then parent::tearDown() removes the zone rows, the NS groups and the users.
        parent::tearDown();
    }

    /**
     * Best-effort removal of this process's zones from the dev PowerDNS, so a
     * test that provisioned one does not leave it answering after its database
     * row is gone.
     */
    private function deleteTestZonesFromPowerDns(): void
    {
        $names = $this->db->fetchFirstColumn(
            'SELECT domain_name FROM user_domains WHERE user_id IN (SELECT id FROM users WHERE email LIKE ?)',
            [$this->testEmailPattern()]
        );

        if ($names === []) {
            return;
        }

        $client = static::getContainer()->get(\App\Service\PowerDnsClient::class);

        foreach ($names as $name) {
            try {
                $client->deleteZone($name . '.');
            } catch (\Throwable) {
                // Never provisioned, or the backend is unreachable: not this
                // test's problem, and nothing to clean up either way.
            }
        }
    }
}
