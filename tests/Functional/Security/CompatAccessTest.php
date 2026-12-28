<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Entity\User;
use App\Security\CompatAuthenticator;
use App\Service\IntegrationService;
use App\Service\ZoneService;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;

/**
 * The ISPmanager compat channel (/dnsmgr) bypasses 2FA, so it is opt-in
 * per account (off by default) and may be pinned to a single source IP. The only
 * accepted credential is the dedicated integration login + secret (Account ->
 * Integrations); the nimisto account email + password is never a valid compat login.
 */
class CompatAccessTest extends FunctionalTestCase
{
    private const PASSWORD = 'FuncTestPass123!';

    /**
     * The compat firewall throttles login attempts per client IP (5 per 15
     * minutes). With every test in this class connecting from 127.0.0.1 the
     * suite exhausts that budget and later tests fail on throttling instead of
     * on what they assert, so each test gets its own address.
     */
    private string $clientIp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientIp = '198.51.100.' . random_int(1, 254);
        $this->client->setServerParameter('REMOTE_ADDR', $this->clientIp);
    }

    /**
     * Put the user in a group granting $features. The compat surface is part
     * of API access, so every test that expects it to work needs `api_access`.
     *
     * @param list<string> $features
     */
    private function giveFeatures(User $user, array $features = ['api_access', 'slave_zones']): void
    {
        $this->givenGroupLimits($user->getId(), $features);
    }

    /**
     * Generate the dedicated integration credential for a user. With $enabled the
     * compat channel is turned on (optionally pinned to $allowedIp); otherwise the
     * credential exists but the channel stays off, to exercise the opt-in gate.
     *
     * @return array{0: string, 1: string} [login, secret] for authinfo=login:secret
     */
    private function compatCredential(User $user, bool $enabled = true, ?string $allowedIp = null): array
    {
        /** @var IntegrationService $svc */
        $svc = static::getContainer()->get(IntegrationService::class);
        $secret = $svc->regenerateCompatSecret($user);
        if ($enabled) {
            $svc->updateCompatSettings($user, true, $allowedIp);
        }
        $login = (string) $this->db->fetchOne('SELECT compat_username FROM users WHERE id = ?', [$user->getId()]);

        return [$login, $secret];
    }

    /** A test user in a group that grants API access. */
    private function createEntitledTestUser(string $email): User
    {
        $user = $this->createTestUser($email);
        $this->giveFeatures($user);

        return $user;
    }

    /** func=auth status code for a given integration login + secret. */
    private function authStatus(string $login, string $secret): int
    {
        $this->client->request('POST', '/dnsmgr?func=auth&out=json', [
            'username' => $login,
            'password' => $secret,
        ]);

        return $this->client->getResponse()->getStatusCode();
    }

    public function testCompatAuthDeniedWhenDisabled(): void
    {
        $user = $this->createEntitledTestUser('func-compat-off@test.local');
        // Credential exists but the channel is off (the default) → rejected.
        [$login, $secret] = $this->compatCredential($user, enabled: false);

        $this->assertSame(401, $this->authStatus($login, $secret));

        // The failed compat attempt must be recorded in the audit log.
        $logged = $this->db->fetchOne(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'compat.auth.failure' AND details LIKE ?",
            ['%' . $login . '%']
        );
        $this->assertGreaterThan(0, (int) $logged);
    }

    public function testASecondaryDomainOfAnotherAccountIsNotReportedAsCreated(): void
    {
        $owner = $this->createTestUser('func-compat-owner@test.local');
        $caller = $this->createEntitledTestUser('func-compat-caller@test.local');
        [$login, $secret] = $this->compatCredential($caller);
        $name = 'taken-' . self::testToken() . '.example';
        $this->db->insert('user_domains', [
            'user_id' => $owner->getId(),
            'domain_name' => $name,
            'ns_group_id' => $this->nsGroupId(),
            'status' => 'active',
        ]);

        $this->client->request('POST', '/dnsmgr?func=domain.edit&sok=ok&out=json', [
            'authinfo' => $login . ':' . $secret,
            'name' => $name,
            'dtype' => 'slave',
            'masterip' => '8.8.8.8',
        ]);

        $this->assertSame(409, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    public function testCompatAuthAllowedWhenEnabled(): void
    {
        $user = $this->createEntitledTestUser('func-compat-on@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->assertNotSame(401, $this->authStatus($login, $secret));
    }

    public function testAccountEmailPasswordIsRejected(): void
    {
        // The whole point of the dedicated credential: the nimisto account email +
        // password must NOT authenticate the compat channel, even with the channel
        // enabled. ISPmanager must use the integration login + secret instead.
        $user = $this->createEntitledTestUser('func-compat-acctpw@test.local');
        $this->compatCredential($user); // channel enabled, credential present

        $this->client->request('POST', '/dnsmgr?func=domain', [
            'authinfo' => $user->getEmail() . ':' . self::PASSWORD,
        ]);

        $this->assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testCompatAuthDeniedFromWrongIp(): void
    {
        $user = $this->createEntitledTestUser('func-compat-ip@test.local');
        [$login, $secret] = $this->compatCredential($user, true, '10.0.0.1');

        // This test connects from its own 198.51.100.x, so a 10.0.0.1 pin must reject.
        $this->assertSame(401, $this->authStatus($login, $secret));
    }

    public function testCompatAuthReturnsTokenThatAuthenticatesViaAuthParam(): void
    {
        // The DNSmanager protocol replays the func=auth key as the `auth` query
        // parameter on every later call (no session cookie), so the issued token
        // must authenticate subsequent requests.
        $this->client->disableReboot();

        $user = $this->createEntitledTestUser('func-compat-token@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=auth&out=json', [
            'username' => $login,
            'password' => $secret,
        ]);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        $token = $payload['doc']['auth']['$id'] ?? '';

        // Regression: func=auth previously returned an empty id (the session id was
        // not yet finalised at render time), leaving ISPmanager with no usable key.
        $this->assertNotEmpty($token);
        $this->assertSame(48, \strlen($token));

        // The token in the `auth` parameter must authenticate a later func.
        $this->client->request('GET', '/dnsmgr?func=domain&auth=' . $token);
        $response = $this->client->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('<doc', (string) $response->getContent());
    }

    public function testCompatTokenAuthenticatesViaCookie(): void
    {
        // Some ISPmanager builds keep a cookie jar instead of echoing the <auth id>
        // as the `auth` parameter, so the token must also authenticate via cookie.
        $this->client->disableReboot();

        $user = $this->createEntitledTestUser('func-compat-cookie@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=auth&out=json', [
            'username' => $login,
            'password' => $secret,
        ]);
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        $token = $payload['doc']['auth']['$id'] ?? '';
        $this->assertNotEmpty($token);

        $this->client->getCookieJar()->set(new BrowserKitCookie(CompatAuthenticator::COOKIE, $token));
        $this->client->request('GET', '/dnsmgr?func=domain');

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('<doc', (string) $this->client->getResponse()->getContent());
    }

    public function testCompatInlineCredentialsAuthenticateOperation(): void
    {
        // Some ISPmanager builds re-send the login + secret on every call rather than
        // keeping a session; such an operation request must authenticate too.
        $user = $this->createEntitledTestUser('func-compat-inline@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain', [
            'username' => $login,
            'password' => $secret,
        ]);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('<doc', (string) $this->client->getResponse()->getContent());
    }

    public function testCompatAuthinfoParameterAuthenticatesOperation(): void
    {
        // ISPmanager's DNSmanager sync authenticates every request with
        // authinfo=login:secret (no separate func=auth, token, or cookie).
        $user = $this->createEntitledTestUser('func-compat-authinfo@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain', [
            'authinfo' => $login . ':' . $secret,
        ]);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('<doc', (string) $this->client->getResponse()->getContent());
    }

    public function testCompatDomainRefreshIsWiredAndAsksForElid(): void
    {
        // domain.refresh must be a known function (ISPmanager calls it after editing
        // records on its master); without elid it returns a structured 'missed' error,
        // never the "Unknown function" string that broke the integration.
        $user = $this->createEntitledTestUser('func-compat-refresh@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain.refresh', [
            'authinfo' => $login . ':' . $secret,
        ]);

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('Unknown function', $content);
        $this->assertStringContainsString('missed', $content);
    }

    public function testCompatDomainRefreshUnknownDomainReturnsNotexist(): void
    {
        $user = $this->createEntitledTestUser('func-compat-refresh-nx@test.local');
        [$login, $secret] = $this->compatCredential($user);

        // From a loopback client IP there is no usable master to AXFR from (and no
        // masterip parameter), so the missing domain cannot be self-created.
        $this->client->request('POST', '/dnsmgr?func=domain.refresh', [
            'authinfo' => $login . ':' . $secret,
            'elid' => 'no-such-zone.example.com',
        ], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('notexist', (string) $this->client->getResponse()->getContent());
    }

    public function testCompatDomainRefreshSelfHealsUsingPublicClientIpAsMaster(): void
    {
        // The real ISPmanager scenario: "Send to DNSmanager" / slaveserver.fix issues
        // domain.refresh for a pre-existing domain it never pushed, with no masterip.
        // Since the request comes from the ISPmanager server, its public client IP is
        // taken as the master, so we proceed to create the slave zone instead of
        // returning "Domain not found". Here the feature gate (no slave_zones feature)
        // turns that into an 'access' error - which proves the master was resolved.
        $user = $this->createTestUser('func-compat-refresh-heal@test.local');
        // API access, but no slave_zones: reaching the slave-zone gate is the proof.
        $this->giveFeatures($user, ['api_access']);
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain.refresh', [
            'authinfo' => $login . ':' . $secret,
            'elid' => 'pre-existing.example.com',
        ], [], ['REMOTE_ADDR' => '203.0.113.10']);

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('notexist', $content);
        $this->assertStringContainsString('access', $content);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testCompatDomainEditEmptyNameIsBenignNoop(): void
    {
        // ISPmanager's ispdns_slave ends a full secondary sync with a trailing
        // domain.edit that carries an empty name (a terminator in its per-domain
        // loop). It must be answered with <ok/>, never a "Domain name is required"
        // error, or ISPmanager registers a spurious problem after every sync.
        $user = $this->createEntitledTestUser('func-compat-emptyname@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain.edit', [
            'authinfo' => $login . ':' . $secret,
            'sok' => 'ok',
            'name' => '',
            'dtype' => 'slave',
            'masterip' => '203.0.113.10',
        ]);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('<ok/>', $content);
        $this->assertStringNotContainsString('Domain name is required', $content);
    }

    public function testZoneQuotaIsRefusedAsACompatDocument(): void
    {
        $user = $this->createTestUser('func-compat-quota@test.local');
        $this->givenGroupLimits($user->getId(), maxDomains: 1);
        $this->db->insert('user_domains', [
            'user_id' => $user->getId(),
            'domain_name' => 'compat-quota-' . self::testToken() . '.test',
            'ns_group_id' => $this->nsGroupId(),
        ]);
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain.edit', [
            'authinfo' => $login . ':' . $secret,
            'sok' => 'ok',
            'name' => 'compat-quota-over-' . self::testToken() . '.test',
            'dtype' => 'master',
        ]);

        $this->assertSame(409, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('Domain quota exceeded', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('<error', (string) $this->client->getResponse()->getContent());
    }

    // --- masterip: private values fall through to the public client IP ---

    public function testAPrivateMasteripNeverMakesAMasterZone(): void
    {
        $user = $this->createEntitledTestUser('func-compat-masterip-nodtype@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain.edit', [
            'authinfo' => $login . ':' . $secret,
            'sok' => 'ok',
            'name' => 'compatnodtype-' . self::testToken() . '.test',
            'masterip' => '127.0.0.1',
        ], [], ['REMOTE_ADDR' => '10.1.2.3']);

        $this->assertStringContainsString('masterip', (string) $this->client->getResponse()->getContent());
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$user->getId()]));
    }

    #[Group('powerdns')]
    public function testPrivateMasteripFallsBackToThePublicClientIp(): void
    {
        // ISPmanager probes the channel with masterip=127.0.0.1 and reports its own
        // LAN address on some installations. Neither is an address our nameservers
        // may AXFR from, but the request itself comes from the ISPmanager
        // server, so its public source IP is the master and the zone is still
        // created. Refusing here would break a real, working integration.
        $user = $this->createEntitledTestUser('func-compat-masterip-private@test.local');
        [$login, $secret] = $this->compatCredential($user);
        $zoneName = 'compatmasterip-' . self::testToken() . '.test';
        $this->nsGroupId();

        $this->client->request('POST', '/dnsmgr?func=domain.edit', [
            'authinfo' => $login . ':' . $secret,
            'sok' => 'ok',
            'name' => $zoneName,
            'dtype' => 'slave',
            'masterip' => '127.0.0.1,10.0.0.5',
        ], [], ['REMOTE_ADDR' => '203.0.113.44']);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('<ok/>', (string) $this->client->getResponse()->getContent());

        $zone = $this->db->fetchAssociative(
            'SELECT id, type, master_ip FROM user_domains WHERE user_id = ? AND domain_name = ?',
            [$user->getId(), $zoneName],
        );

        $this->assertIsArray($zone, 'The zone must be created, not refused.');
        $this->assertSame('slave', $zone['type']);
        $this->assertSame('203.0.113.44', $zone['master_ip'], 'The private list must fall through to the client IP.');

        static::getContainer()->get(ZoneService::class)->delete((int) $zone['id']);
    }

    public function testPrivateMasteripFromAPrivateClientIsRefused(): void
    {
        // Nothing usable is left: the listed masters are private and so is the
        // request's own source address, so there is no address the zone could ever
        // transfer from. That must be a value error on masterip, not a zone
        // pointed at an internal host.
        $user = $this->createEntitledTestUser('func-compat-masterip-noclient@test.local');
        [$login, $secret] = $this->compatCredential($user);
        $zoneName = 'compatmasteripbad-' . self::testToken() . '.test';

        $this->client->request('POST', '/dnsmgr?func=domain.edit', [
            'authinfo' => $login . ':' . $secret,
            'sok' => 'ok',
            'name' => $zoneName,
            'dtype' => 'slave',
            'masterip' => '127.0.0.1',
        ], [], ['REMOTE_ADDR' => '10.1.2.3']);

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('<ok/>', $content);
        $this->assertStringContainsString('masterip', $content);
        $this->assertSame(
            0,
            (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM user_domains WHERE user_id = ? AND domain_name = ?',
                [$user->getId(), $zoneName],
            ),
            'No zone may be created without a usable master.',
        );
    }

    public function testDedicatedCompatCredentialAuthenticates(): void
    {
        // The integration credential: an auto-generated non-email compat login + a
        // secret, carried as authinfo=login:secret, authenticates the channel.
        $user = $this->createEntitledTestUser('func-compat-cred@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain', [
            'authinfo' => $login . ':' . $secret,
        ]);

        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('<doc', (string) $this->client->getResponse()->getContent());
    }

    public function testWrongCompatSecretIsRejected(): void
    {
        $user = $this->createEntitledTestUser('func-compat-cred-bad@test.local');
        [$login] = $this->compatCredential($user);

        $this->client->request('POST', '/dnsmgr?func=domain', [
            'authinfo' => $login . ':not-the-secret',
        ]);

        $this->assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testCompatInvalidTokenIsRejected(): void
    {
        $this->client->request('GET', '/dnsmgr?func=domain&auth=' . str_repeat('a', 48));
        $this->assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testCompatMissingTokenIsRejected(): void
    {
        $this->client->request('GET', '/dnsmgr?func=domain');
        $this->assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    // --- The compat surface is part of API access ---

    public function testCompatAuthRefusedWithoutApiAccessInTheGroup(): void
    {
        $user = $this->createTestUser('func-compat-noplan@test.local');
        $this->giveFeatures($user, ['slave_zones']);
        [$login, $secret] = $this->compatCredential($user);

        $this->assertSame(403, $this->authStatus($login, $secret), 'ISPmanager must be refused at connect time');
    }

    public function testCompatAuthAllowedWithApiAccessInTheGroup(): void
    {
        $user = $this->createEntitledTestUser('func-compat-withplan@test.local');
        [$login, $secret] = $this->compatCredential($user);

        $this->assertSame(200, $this->authStatus($login, $secret));
    }
}
