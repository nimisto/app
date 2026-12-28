<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Service\AuthService;
use App\Service\IntegrationService;
use App\Service\UserManagementService;
use App\Tests\Functional\FunctionalTestCase;

/**
 * Ways to reach what belongs to another account or to one that was closed, each written
 * as the attack against the real kernel and database.
 */
final class AccountTakeoverTest extends FunctionalTestCase
{
    protected function tearDown(): void
    {
        $this->cleanupTestUsers();
        parent::tearDown();
    }

    public function testAnAddressWithAnAccentIsAnotherAddress(): void
    {
        $user = $this->createTestUser('func-victim@test.local');
        $lookalike = str_replace('victim', 'víctim', $user->getEmail());

        self::assertNull(static::getContainer()->get(AuthService::class)->createPasswordResetToken($lookalike));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM password_resets WHERE email = ?', [$lookalike]));
    }

    public function testTheResetTokenBelongsToTheStoredAddress(): void
    {
        $user = $this->createTestUser('func-reset@test.local');

        static::getContainer()->get(AuthService::class)->createPasswordResetToken(strtoupper($user->getEmail()));

        self::assertSame($user->getEmail(), $this->db->fetchOne('SELECT email FROM password_resets WHERE email = ?', [$user->getEmail()]));
        $this->db->delete('password_resets', ['email' => $user->getEmail()]);
    }

    public function testAnOldVerificationLinkDoesNotReviveAClosedAccount(): void
    {
        $auth = static::getContainer()->get(AuthService::class);
        $user = $this->createTestUser('func-revive@test.local');
        $this->db->update('users', ['status' => 'pending'], ['id' => $user->getId()]);
        $beforeSuspension = (string) $auth->createEmailVerificationToken($user->getEmail());

        self::assertTrue(static::getContainer()->get(UserManagementService::class)->suspendUser($user->getId(), 'test'));
        self::assertFalse($auth->verifyEmail($beforeSuspension));

        self::assertFalse($auth->verifyEmail((string) $auth->createEmailVerificationToken($user->getEmail())));
        self::assertSame('suspended', $this->db->fetchOne('SELECT status FROM users WHERE id = ?', [$user->getId()]));
    }

    public function testASpaceBeforeTheAddressDoesNotAvoidTheLockout(): void
    {
        $user = $this->createTestUser('func-lockout@test.local');

        $crawler = $this->client->request('GET', '/login');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/login', ['_email' => '  ' . $user->getEmail(), '_password' => 'wrong', '_csrf_token' => $token]);

        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND success = 0', [$user->getEmail()]));
        $this->db->delete('login_attempts', ['email' => $user->getEmail()]);
    }

    public function testIspmanagerCannotOpenAZoneThroughAnEscapedName(): void
    {
        [$user, $login, $secret] = $this->ispmanagerAccount();
        $this->giveFeatures($user, ['api_access', 'slave_zones']);

        $this->client->request('POST', '/dnsmgr?func=domain.refresh&out=json', [
            'authinfo' => $login . ':' . $secret,
            'elid' => 'v\\105ctim.com',
            'masterip' => '8.8.8.8',
        ]);

        self::assertStringContainsString('Domain name is not valid', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$user->getId()]));
    }

    public function testIspmanagerCannotChangeASuspendedZone(): void
    {
        [$user, $login, $secret] = $this->ispmanagerAccount();
        $name = 'suspended-' . self::testToken() . '.example';
        $this->db->insert('user_domains', [
            'user_id' => $user->getId(),
            'domain_name' => $name,
            'ns_group_id' => $this->nsGroupId(),
            'status' => 'suspended',
        ]);

        foreach (['domain.delete&elid=' . $name, 'domain.refresh&elid=' . $name, 'domain.record.delete&rkey=x&elid=' . $name] as $call) {
            $this->client->request('POST', '/dnsmgr?out=json&func=' . $call, ['authinfo' => $login . ':' . $secret]);
            self::assertStringContainsString('Domain is suspended', (string) $this->client->getResponse()->getContent(), $call);
        }
    }

    public function testANewIspmanagerSecretEndsTheOldSessions(): void
    {
        [$user, $login, $secret] = $this->ispmanagerAccount();
        $this->client->request('POST', '/dnsmgr?func=auth&out=json', ['username' => $login, 'password' => $secret]);
        $session = $this->getJsonResponse()['doc']['auth']['$id'];
        $this->client->getCookieJar()->clear();

        $status = function () use ($session): int {
            $this->client->request('GET', '/dnsmgr?func=domain&out=json&auth=' . $session);

            return $this->client->getResponse()->getStatusCode();
        };

        self::assertSame(200, $status());
        static::getContainer()->get(IntegrationService::class)->regenerateCompatSecret($user);
        self::assertSame(401, $status());
    }

    /** @return array{\App\Entity\User, string, string} account, integration login and secret */
    private function ispmanagerAccount(): array
    {
        $user = $this->createTestUser('func-isp@test.local');
        $this->giveFeatures($user, ['api_access']);
        $integrations = static::getContainer()->get(IntegrationService::class);
        $secret = $integrations->regenerateCompatSecret($user);
        $integrations->updateCompatSettings($user, true, null);

        return [$user, (string) $this->db->fetchOne('SELECT compat_username FROM users WHERE id = ?', [$user->getId()]), $secret];
    }

    /** @param list<string> $features */
    private function giveFeatures(\App\Entity\User $user, array $features): void
    {
        $this->givenGroupLimits($user->getId(), features: $features);
    }
}
