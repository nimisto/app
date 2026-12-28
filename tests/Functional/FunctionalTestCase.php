<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

abstract class FunctionalTestCase extends WebTestCase
{
    /** IPv4 of the master server nsGroupId() creates: TEST-NET-1 (RFC 5737), never a real host. */
    protected const TEST_NS_MASTER_IP = '192.0.2.53';

    protected KernelBrowser $client;
    protected Connection $db;

    /**
     * Values givenSetting() replaced, as they were before the test (false: the
     * key did not exist); tearDown() puts them back.
     *
     * @var array<string, string|false>
     */
    private array $settingsBefore = [];

    /**
     * Per-process token that isolates this test process's fixture data, so
     * concurrent test runs – multiple `phpunit` invocations or paratest
     * workers sharing one database – never read or delete each other's rows.
     * Honours paratest's TEST_TOKEN when present, otherwise derives a stable
     * value from the process id.
     */
    private static ?string $testToken = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->db = static::getContainer()->get(Connection::class);

        // Fail before any fixture is written if the kernel is not on a test database:
        // functional tests create and delete users, audit rows and statistics, and a
        // misconfigured environment once pointed them at the dev database for months.
        $database = (string) $this->db->getDatabase();
        if (!str_ends_with($database, '_test')) {
            self::fail(sprintf('Functional tests must run on a *_test database, not "%s" – check doctrine.yaml when@test (dbname_suffix) and APP_ENV=test.', $database));
        }
    }

    protected static function testToken(): string
    {
        if (self::$testToken === null) {
            $raw = getenv('TEST_TOKEN') ?: (string) getmypid();
            // Keep it short and safe for an email local part / LIKE pattern.
            self::$testToken = 't' . preg_replace('/[^a-z0-9]/i', '', $raw);
        }

        return self::$testToken;
    }

    /**
     * Namespace a @test.local fixture email with this process's token so it
     * cannot collide with (email is UNIQUE) or be cleaned up by another
     * concurrent process. Idempotent and a no-op for non @test.local emails.
     * Use the returned value anywhere the email must match the created user
     * (login forms, _switch_user, assertions).
     */
    protected function testEmail(string $email): string
    {
        $suffix = '@test.local';
        if (!str_ends_with($email, $suffix)) {
            return $email;
        }

        $local = substr($email, 0, -\strlen($suffix));
        $token = '+' . self::testToken();

        if (str_ends_with($local, $token)) {
            return $email;
        }

        return $local . $token . $suffix;
    }

    /**
     * LIKE pattern matching only this process's namespaced fixture emails.
     */
    protected function testEmailPattern(): string
    {
        return '%+' . self::testToken() . '@test.local';
    }

    /**
     * Delete rows owned by this process's test users from a child table.
     * Table/column are fixed internal identifiers, never user input.
     */
    protected function deleteTestRows(string $table, string $column = 'user_id'): void
    {
        $this->db->executeStatement(
            "DELETE FROM {$table} WHERE {$column} IN (SELECT id FROM users WHERE email LIKE ?)",
            [$this->testEmailPattern()]
        );
    }

    /**
     * Create a test user in the database and return the User entity.
     */
    protected function createTestUser(
        string $email = 'func-test@test.local',
        string $role = 'user',
        string $status = 'active',
        string $password = 'FuncTestPass123!',
    ): User {
        $email = $this->testEmail($email);
        $hasher = static::getContainer()->get('security.user_password_hasher');
        // A real RFC 4122 uuid, like every production path that creates a user
        // (UserManagementService, AuthService::generateUuid()). A bare
        // bin2hex(random_bytes(16)) is 32 hex characters with no dashes, which fails
        // the `[a-f0-9-]{36}` requirement of every uuid route – so any test that
        // routed to such a user had to rewrite the column first, and two of them
        // carried their own private helper to do it.
        $uuid = Uuid::v4()->toRfc4122();

        // Get default user_group_id
        $userGroupId = (int) ($this->db->fetchOne('SELECT id FROM user_groups WHERE is_default = 1'));

        // Hash password using a temporary User object
        $tempUser = User::fromArray([
            'id' => 0,
            'uuid' => $uuid,
            'email' => $email,
            'password' => '',
            'name' => 'Functional Test User',
            'role' => $role,
            'status' => $status,
        ]);
        $passwordHash = $hasher->hashPassword($tempUser, $password);

        $this->db->executeStatement(
            'INSERT INTO users (uuid, email, name, password, status, role, language, timezone, country, user_group_id, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())',
            [$uuid, $email, 'Functional Test User', $passwordHash, $status, $role, 'en', 'UTC', 'US', $userGroupId]
        );

        $id = (int) $this->db->lastInsertId();

        return User::fromArray([
            'id' => $id,
            'uuid' => $uuid,
            'email' => $email,
            'password' => $passwordHash,
            'name' => 'Functional Test User',
            'role' => $role,
            'status' => $status,
            'language' => 'en',
            'timezone' => 'UTC',
            'country' => 'US',
            'user_group_id' => $userGroupId,
            'email_verified_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * The id of a user group that is **not** the given one, for tests that need
     * to restrict a resource away from the acting user. Uses an existing group
     * when the database has a second one, otherwise creates a token-suffixed one
     * (cleaned up by cleanupTestUsers) – without this a single-group database
     * would yield id 0 and any pivot insert would die on a foreign key.
     */
    protected function foreignUserGroupId(?int $ownUserGroupId): int
    {
        $existing = $this->db->fetchOne(
            'SELECT id FROM user_groups WHERE id <> ? ORDER BY id LIMIT 1',
            [$ownUserGroupId ?? 0]
        );

        if ($existing !== false && (int) $existing > 0) {
            return (int) $existing;
        }

        $slug = 'ugtest-' . self::testToken();
        $this->db->executeStatement(
            'INSERT INTO user_groups (slug, name, is_default, is_active, sort_order, created_at, updated_at)
             VALUES (?, ?, 0, 1, 100, NOW(), NOW())',
            [$slug, 'Test user group']
        );

        return (int) $this->db->lastInsertId();
    }

    /**
     * The id of this process's default NS group, created on first use: active,
     * open to every user group (no `ns_group_user_groups` row), sort_order 0, with
     * one active master server whose API fields carry the panel's PDNS_API_URL /
     * PDNS_API_KEY, as NsServerService stores a master left blank. That is the
     * operator configuration a zone needs to be stored, created or moved, in the
     * shape `app:dev:seed-ns` gives the dev stack.
     *
     * Migrations seed no NS group – an operator configures them – so a test that
     * stores or creates a zone calls this first instead of reading "the first
     * group" of whatever the database holds. First in sort order, it is also the
     * group ZoneService picks when none is requested, unless a concurrent
     * process's default group ties with it; a test that asserts the group passes
     * it explicitly. Slug and hostname carry the process token, and
     * cleanupTestUsers() removes both after the zones that reference them.
     */
    protected function nsGroupId(): int
    {
        $slug = self::testNsGroupSlugPrefix() . 'default';
        $existing = $this->db->fetchOne('SELECT id FROM ns_groups WHERE slug = ?', [$slug]);
        if ($existing !== false) {
            return (int) $existing;
        }

        $this->db->executeStatement(
            'INSERT INTO ns_servers (name, hostname, ip_address, api_url, api_key, is_active, is_master, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, 1, NOW(), NOW())',
            [
                'Test NS master ' . self::testToken(),
                self::testNsServerHostname(),
                self::TEST_NS_MASTER_IP,
                (string) ($_ENV['PDNS_API_URL'] ?? $_SERVER['PDNS_API_URL'] ?? ''),
                (string) ($_ENV['PDNS_API_KEY'] ?? $_SERVER['PDNS_API_KEY'] ?? ''),
            ]
        );
        $serverId = (int) $this->db->lastInsertId();

        $this->db->executeStatement(
            'INSERT INTO ns_groups (slug, name, admin_email, master_server_ip, is_active, sort_order, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, 0, NOW(), NOW())',
            [$slug, 'Test NS group ' . self::testToken(), 'hostmaster@example.test', self::TEST_NS_MASTER_IP]
        );
        $groupId = (int) $this->db->lastInsertId();

        $this->db->executeStatement(
            'INSERT INTO ns_group_servers (ns_group_id, ns_server_id) VALUES (?, ?)',
            [$groupId, $serverId]
        );

        return $groupId;
    }

    /** The id of the master server of nsGroupId(), created with it on first use. */
    protected function nsServerId(): int
    {
        $this->nsGroupId();

        return (int) $this->db->fetchOne('SELECT id FROM ns_servers WHERE hostname = ?', [self::testNsServerHostname()]);
    }

    /**
     * An extra active NS group of this process (slug `nstest-<token>-<suffix>`),
     * sort_order 100 so nsGroupId() stays the default choice. With $withServers
     * it shares the default group's master: a zone can only be moved into a group
     * that has member servers. Removed by cleanupTestUsers().
     *
     * @return int the new `ns_groups` id
     */
    protected function createTestNsGroup(string $suffix, bool $withServers = false): int
    {
        $serverId = $withServers ? $this->nsServerId() : null;

        $this->db->executeStatement(
            'INSERT INTO ns_groups (slug, name, is_active, sort_order, created_at, updated_at) VALUES (?, ?, 1, 100, NOW(), NOW())',
            [self::testNsGroupSlugPrefix() . $suffix, 'Test NS group ' . $suffix]
        );
        $groupId = (int) $this->db->lastInsertId();

        if ($serverId !== null) {
            $this->db->executeStatement(
                'INSERT INTO ns_group_servers (ns_group_id, ns_server_id) VALUES (?, ?)',
                [$groupId, $serverId]
            );
        }

        return $groupId;
    }

    /** Slug prefix of this process's NS groups, so cleanup cannot touch another process's rows. */
    protected static function testNsGroupSlugPrefix(): string
    {
        return 'nstest-' . self::testToken() . '-';
    }

    private static function testNsServerHostname(): string
    {
        return 'ns1.nstest-' . self::testToken() . '.test';
    }

    /**
     * Set a `settings` row for this test only – null removes the key – and put
     * back in tearDown() what was there before, or nothing. Settings are
     * instance-wide singletons that migrations mostly leave unset, so a test that
     * depends on one (the website URL, a feature switch) states it here rather
     * than relying on what an operator or an earlier run left in the database.
     * Another process running at the same time sees the value too.
     */
    protected function givenSetting(string $key, ?string $value): void
    {
        if (!\array_key_exists($key, $this->settingsBefore)) {
            $this->settingsBefore[$key] = $this->db->fetchOne('SELECT value FROM settings WHERE `key` = ?', [$key]);
        }

        $this->writeSetting($key, $value);
    }

    private function writeSetting(string $key, string|false|null $value): void
    {
        if ($value === null || $value === false) {
            $this->db->executeStatement('DELETE FROM settings WHERE `key` = ?', [$key]);

            return;
        }

        $this->db->executeStatement(
            'INSERT INTO settings (`key`, value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$key, $value]
        );
    }

    /**
     * Assert the shared NS-group selector (`components/ns_group_select.html.twig`)
     * is in the state every zone-creation form owes its user after a rejected
     * `ns_group_id`, whichever of the three forms rendered it.
     *
     * Two invariants, both of which have been broken in this codebase before:
     * the hidden input must not sit inside a `<template x-if>` (Alpine removes
     * such a node from the DOM and the field is then never submitted), and a
     * rejected id must not stick as the control's initial value (it is by
     * definition not among the options, so the control would show an empty label).
     * The fallback is the first offered option, which is the first group the user
     * is entitled to – the same one ZoneService falls back to server-side.
     *
     * DomCrawler descends into `<template>`, so counting the input alone is not
     * enough – the template-scoped count is what discriminates.
     *
     * The third invariant is about what the control *says*. The component takes
     * pre-translated strings and prints them verbatim, so a caller that passes
     * `errors.ns_group_id` without `|trans` shows the customer a raw dotted key –
     * a defect that was live on the reverse form. Checking it here rather than
     * per caller is what makes a new caller covered by rule instead of by
     * convention.
     */
    protected function assertNsGroupSelectorFallsBackToFirstOption(Crawler $crawler): void
    {
        $this->assertGreaterThan(0, $crawler->filter('input[name="ns_group_id"]')->count());
        $this->assertSame(0, $crawler->filter('template input[name="ns_group_id"]')->count());

        $wrapper = $crawler->filterXPath('//div[input[@name="ns_group_id"]]');
        $this->assertSame(1, $wrapper->count(), 'exactly one ns_group_id selector expected');

        $xData = (string) $wrapper->attr('x-data');
        $this->assertSame(1, preg_match("/^customSelect\\(\\{ value: '([^']*)', options: (.*) \\}\\)$/s", $xData, $m));

        /** @var list<array{value: int|string, label: string}> $options */
        $options = json_decode($m[2], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertNotSame([], $options, 'the selector must offer at least one option');
        $this->assertSame((string) $options[0]['value'], $m[1]);

        foreach ($options as $option) {
            $this->assertNotTranslationKey((string) $option['label'], 'an option label');
        }

        // The field-error paragraph the component renders directly after the
        // control, when the caller passed one.
        $error = $crawler->filterXPath('//div[input[@name="ns_group_id"]]/following-sibling::p[1][contains(@class, "text-red-600")]');

        if ($error->count() > 0) {
            $this->assertNotTranslationKey(trim($error->text()), 'the ns_group_id field error');
        }
    }

    /**
     * Fail when a string the user is shown is an untranslated dot-notation
     * translation key (`zone.error.ns_group_unavailable`) rather than prose.
     * Two or more dot-separated lowercase segments and no whitespace is what
     * every key in this catalogue looks like and no rendered label does.
     */
    protected function assertNotTranslationKey(string $value, string $what): void
    {
        $this->assertSame(
            0,
            preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+){1,}$/', $value),
            sprintf('%s renders the raw translation key "%s" – the caller is missing |trans', $what, $value),
        );
    }

    /**
     * Log in as a user via the Symfony test client.
     */
    protected function loginAs(User $user): void
    {
        $this->client->loginUser($user);
    }

    /**
     * Create a test user and log in.
     */
    /** The logged-in administrator starts acting as the user, through the form of the user list. */
    protected function actAs(string $email): void
    {
        $this->client->request('GET', '/admin/users');
        $token = $this->client->getCrawler()->filter('input[name="_token"]')->reduce(
            static fn ($node): bool => str_ends_with((string) $node->ancestors()->first()->attr('action'), '/impersonate')
        )->first()->attr('value');
        $this->client->request('POST', '/admin/users/impersonate', ['_switch_user' => $email, '_token' => $token]);
    }

    protected function loginAsNewUser(string $email = 'func-test@test.local', string $role = 'user'): User
    {
        $user = $this->createTestUser($email, $role);
        $this->loginAs($user);

        return $user;
    }

    /**
     * Create and authenticate an admin user.
     */
    protected function loginAsAdmin(string $email = 'func-admin@test.local'): User
    {
        return $this->loginAsNewUser($email, 'admin');
    }

    /**
     * Create an API key for a user and return the plaintext key.
     *
     * A test user's group restricts nothing, so the key can call the API. Pass
     * $withApiAccess = false to move the owner to a group without any feature.
     *
     * @param list<string> $permissions
     */
    protected function createApiKey(int $userId, array $permissions = ['zones.read', 'zones.write', 'records.read', 'records.write'], bool $withApiAccess = true): string
    {
        if (!$withApiAccess) {
            $this->givenGroupLimits($userId, features: []);
        }

        $plaintext = 'nim_functest_' . bin2hex(random_bytes(24));
        $hash = $this->hashApiKey($plaintext);

        $this->db->executeStatement(
            'INSERT INTO api_keys (user_id, name, key_hash, key_prefix, permissions, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
            [$userId, 'Functional Test Key', $hash, substr($plaintext, 0, 8), json_encode($permissions)]
        );

        return $plaintext;
    }

    /** The stored form of an API key, as the panel writes it. */
    protected function hashApiKey(string $plaintext): string
    {
        return hash_hmac('sha256', $plaintext, (string) $_SERVER['APP_SECRET']);
    }

    /**
     * Move a user into a user group of their own with the given limits and
     * features (null = unrestricted), removed by cleanupTestUsers().
     *
     * @param list<string>|null $features e.g. `['api_access', 'slave_zones']`
     *
     * @return int the new group id
     */
    protected function givenGroupLimits(int $userId, ?array $features = null, ?int $maxDomains = null, ?int $maxRecords = null, ?int $apiRateLimit = null): int
    {
        $this->db->insert('user_groups', [
            'slug' => self::testLimitGroupSlugPrefix() . bin2hex(random_bytes(4)),
            'name' => 'Functional Test Limits',
            'features' => $features === null ? null : json_encode($features, \JSON_THROW_ON_ERROR),
            'max_domains' => $maxDomains,
            'max_records' => $maxRecords,
            'api_rate_limit' => $apiRateLimit,
        ]);
        $groupId = (int) $this->db->lastInsertId();
        $this->db->update('users', ['user_group_id' => $groupId], ['id' => $userId]);

        return $groupId;
    }

    /** Slug prefix owned by this test process, so cleanup cannot touch another process's rows. */
    private static function testLimitGroupSlugPrefix(): string
    {
        return 'limittest-' . self::testToken() . '-';
    }

    /**
     * Make an authenticated API request.
     */
    protected function apiRequest(string $method, string $uri, string $apiKey, array $data = []): void
    {
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $apiKey,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
        ];

        $content = $data !== [] ? json_encode($data) : null;

        $this->client->request($method, $uri, [], [], $server, $content);
    }

    /**
     * Get JSON response body as array.
     */
    protected function getJsonResponse(): array
    {
        $content = $this->client->getResponse()->getContent();

        return json_decode($content ?: '{}', true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * Clean up test users from the database.
     */
    protected function cleanupTestUsers(): void
    {
        $this->deleteTestRows('api_keys');
        // PowerDNS first: a zone left there without a row can never be created again.
        $zones = $this->db->fetchFirstColumn('SELECT domain_name FROM user_domains WHERE user_id IN (SELECT id FROM users WHERE email LIKE ?)', [$this->testEmailPattern()]);
        foreach ($zones as $zone) {
            try {
                static::getContainer()->get(\App\Service\PowerDnsClient::class)->deleteZone($zone . '.');
            } catch (\Throwable) {
                // No PowerDNS in CI, or the zone never reached it.
            }
        }
        $this->deleteTestRows('user_domains');
        // After the zones that reference them; server and user-group pivots cascade.
        $this->db->executeStatement('DELETE FROM ns_groups WHERE slug LIKE ?', [self::testNsGroupSlugPrefix() . '%']);
        $this->db->executeStatement('DELETE FROM ns_servers WHERE hostname = ?', [self::testNsServerHostname()]);
        $this->db->executeStatement('DELETE FROM users WHERE email LIKE ?', [$this->testEmailPattern()]);
        // After the users, so nothing references it any more.
        $this->db->executeStatement('DELETE FROM user_groups WHERE slug = ?', ['ugtest-' . self::testToken()]);
        $this->db->executeStatement('DELETE FROM user_groups WHERE slug LIKE ?', [self::testLimitGroupSlugPrefix() . '%']);
    }

    protected function tearDown(): void
    {
        foreach ($this->settingsBefore as $key => $value) {
            $this->writeSetting($key, $value);
        }
        $this->settingsBefore = [];
        $this->cleanupTestUsers();
        parent::tearDown();
    }
}
