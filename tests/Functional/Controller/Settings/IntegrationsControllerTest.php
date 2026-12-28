<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Settings;

use App\Service\IntegrationService;
use App\Tests\Functional\FunctionalTestCase;

/**
 * Account -> Integrations: the page renders the ISPmanager compat controls, and
 * IntegrationService persists the access flag and optional IP pin, auto-generates
 * the integration login, and generates a one-time secret stored only as a hash
 * (plus a short display prefix).
 */
class IntegrationsControllerTest extends FunctionalTestCase
{
    public function testIntegrationsPageRequiresLogin(): void
    {
        $this->client->request('GET', '/settings/integrations');

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertStringContainsString('/login', $this->client->getRequest()->getUri());
    }

    public function testIntegrationsPageShowsCompatControls(): void
    {
        $this->loginAsNewUser('func-integrations-ui@test.local');

        $this->client->request('GET', '/settings/integrations');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('input[name="compat_access_enabled"]');
        $this->assertSelectorExists('input[name="compat_allowed_ip"]');
        // The login is generated, not entered by the user.
        $this->assertSelectorNotExists('input[name="compat_username"]');
    }

    public function testAxfrSourceIpComesFromTheGroupTheUsersZonesDefaultInto(): void
    {
        // The setup guidance tells the customer which IP to allow in their
        // primary's allow-transfer ACL. It must be the master of the first NS
        // group *available to this user* - the one ZoneService puts their new
        // zones in - not the globally first active group. Here a restricted group
        // sorts ahead of the default one, so the two answers differ: naming the
        // wrong IP is exactly the silent no-transfer failure to avoid.
        $user = $this->loginAsNewUser('func-integrations-axfr@test.local');
        // The group this user's zones default into, with its master server.
        $this->nsGroupId();
        $defaultIp = self::TEST_NS_MASTER_IP;

        $foreignIp = '203.0.113.77';
        $this->db->executeStatement(
            'INSERT INTO ns_servers (name, hostname, ip_address, api_url, api_key, is_active, is_master, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, 1, NOW(), NOW())',
            [
                'nstest-' . self::testToken(),
                'nstest-' . self::testToken() . '.example',
                $foreignIp,
                'http://127.0.0.1:8081',
                'unused-in-this-test',
            ]
        );
        $serverId = (int) $this->db->lastInsertId();
        // sort_order = -1 is load-bearing, not decoration. findActive() orders by
        // sort_order ASC, name ASC, so the old (wrong) answer and the new (correct)
        // one differ only when the restricted group sorts *ahead* of the default
        // one; at sort_order 0 or higher both would resolve to the default group and
        // the test would pass against the bug. Disturbance to be aware of: while
        // this row exists it is the globally first active group, so a concurrently
        // running test that assumes "findActive()[0] is the default group" without
        // filtering by user group can see it. That is why the slug carries the
        // process token and the row is deleted in tearDown.
        $this->db->executeStatement(
            'INSERT INTO ns_groups (slug, name, is_active, sort_order, created_at, updated_at) VALUES (?, ?, 1, -1, NOW(), NOW())',
            ['nstest-' . self::testToken() . '-first', 'Test NS group first']
        );
        $nsGroupId = (int) $this->db->lastInsertId();
        $this->db->executeStatement(
            'INSERT INTO ns_group_servers (ns_group_id, ns_server_id) VALUES (?, ?)',
            [$nsGroupId, $serverId]
        );
        $this->db->executeStatement(
            'INSERT INTO ns_group_user_groups (ns_group_id, user_group_id) VALUES (?, ?)',
            [$nsGroupId, $this->foreignUserGroupId($user->getUserGroupId())]
        );

        $this->client->request('GET', '/settings/integrations');

        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString($defaultIp, $body);
        $this->assertStringNotContainsString($foreignIp, $body);
    }

    public function testUpdateCompatSettingsPersistsAndValidates(): void
    {
        $user = $this->createTestUser('func-integrations-svc@test.local');

        /** @var IntegrationService $svc */
        $svc = static::getContainer()->get(IntegrationService::class);

        // Valid: enable + IP pin.
        $this->assertSame([], $svc->updateCompatSettings($user, true, '203.0.113.5'));
        $row = $this->db->fetchAssociative(
            'SELECT compat_access_enabled, compat_allowed_ip FROM users WHERE id = ?',
            [$user->getId()]
        );
        $this->assertSame(1, (int) $row['compat_access_enabled']);
        $this->assertSame('203.0.113.5', $row['compat_allowed_ip']);

        // Invalid IP is rejected.
        $this->assertArrayHasKey('compat_allowed_ip', $svc->updateCompatSettings($user, true, 'nope'));

        // Disabling with an empty IP clears the pin.
        $this->assertSame([], $svc->updateCompatSettings($user, false, ''));
        $row = $this->db->fetchAssociative(
            'SELECT compat_access_enabled, compat_allowed_ip FROM users WHERE id = ?',
            [$user->getId()]
        );
        $this->assertSame(0, (int) $row['compat_access_enabled']);
        $this->assertNull($row['compat_allowed_ip']);
    }

    public function testRegenerateSecretGeneratesLoginAndStoresHashOnly(): void
    {
        $user = $this->createTestUser('func-integrations-secret@test.local');

        /** @var IntegrationService $svc */
        $svc = static::getContainer()->get(IntegrationService::class);

        $secret = $svc->regenerateCompatSecret($user);
        $this->assertNotEmpty($secret);

        $row = $this->db->fetchAssociative(
            'SELECT compat_username, compat_secret_hash, compat_secret_prefix FROM users WHERE id = ?',
            [$user->getId()]
        );

        // A non-email login is generated automatically.
        $this->assertNotEmpty($row['compat_username']);
        $this->assertStringNotContainsString('@', (string) $row['compat_username']);

        // The secret is stored only as a hash, with a short display prefix.
        $this->assertSame($svc->hashSecret($secret), $row['compat_secret_hash']);
        $this->assertNotSame($secret, $row['compat_secret_hash'], 'the plaintext secret must never be stored');
        $this->assertStringStartsWith((string) $row['compat_secret_prefix'], $secret);
    }

    public function testRegenerateKeepsLoginStable(): void
    {
        $user = $this->createTestUser('func-integrations-stable@test.local');

        /** @var IntegrationService $svc */
        $svc = static::getContainer()->get(IntegrationService::class);

        $svc->regenerateCompatSecret($user);
        $first = $this->db->fetchOne('SELECT compat_username FROM users WHERE id = ?', [$user->getId()]);

        // Reload the user so getCompatUsername() reflects the generated login.
        $reloaded = \App\Entity\User::fromArray(
            $this->db->fetchAssociative('SELECT * FROM users WHERE id = ?', [$user->getId()])
        );
        $svc->regenerateCompatSecret($reloaded);
        $second = $this->db->fetchOne('SELECT compat_username FROM users WHERE id = ?', [$user->getId()]);

        $this->assertSame($first, $second, 'the login must stay stable across secret rotations');
    }

    protected function tearDown(): void
    {
        // The extra master; its group membership cascades, and parent::tearDown()
        // removes the groups themselves.
        $this->db->executeStatement(
            'DELETE FROM ns_servers WHERE name = ?',
            ['nstest-' . self::testToken()]
        );

        parent::tearDown();
    }
}
