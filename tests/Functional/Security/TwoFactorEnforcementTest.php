<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Entity\User;
use App\Service\TwoFactorService;
use App\Tests\Functional\FunctionalTestCase;
use OTPHP\TOTP;

/**
 * The second factor against the real kernel. The listener once ran before the
 * firewall, saw nobody logged in and let every page through after the password;
 * a unit test with a mocked token cannot notice that.
 */
final class TwoFactorEnforcementTest extends FunctionalTestCase
{
    private const PASSWORD = 'FuncTestPass123!';

    protected function tearDown(): void
    {
        $this->cleanupTestUsers();
        parent::tearDown();
    }

    public function testThePasswordAloneOpensNoPage(): void
    {
        $this->logInWithPassword($this->userWithSecondFactor(role: 'admin')[0]);
        self::assertResponseRedirects('/2fa/verify');

        foreach (['/zones', '/dashboard', '/settings/api-keys', '/admin/users'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/2fa/verify', null, $path);
        }
    }

    public function testTheCodeOpensThePanel(): void
    {
        [$user, $secret] = $this->userWithSecondFactor();
        $this->logInWithPassword($user);

        $this->submitCode($secret);
        self::assertResponseRedirects();

        $this->client->request('GET', '/zones');
        self::assertResponseIsSuccessful();
    }

    public function testAnotherLoginInTheSameSessionNeedsItsOwnCode(): void
    {
        [$first, $secret] = $this->userWithSecondFactor('2fa-first@test.local');
        $this->logInWithPassword($first);
        $this->submitCode($secret);

        // A second account takes over the session without a logout.
        $this->client->loginUser($this->reload($this->userWithSecondFactor('2fa-second@test.local')[0]));
        $this->client->request('GET', '/zones');
        self::assertResponseRedirects('/2fa/verify');
    }

    public function testAnAdministratorActingAsAUserIsNotAskedForTheUsersCode(): void
    {
        [$user] = $this->userWithSecondFactor();
        $this->client->loginUser($this->createTestUser('2fa-admin@test.local', 'admin'));

        $this->actAs($user->getEmail());
        $this->client->request('GET', '/zones');
        self::assertResponseIsSuccessful();
    }

    public function testAnAdministratorNeedsTheirOwnCodeBeforeActingAsAUser(): void
    {
        [$admin, $secret] = $this->userWithSecondFactor('2fa-boss@test.local', 'admin');
        $user = $this->createTestUser('2fa-plain@test.local');
        $this->client->loginUser($this->reload($admin));
        // Without the code the form is out of reach, and so is the switch.
        $this->client->request('POST', '/admin/users/impersonate', ['_switch_user' => $user->getEmail()]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/users');
        self::assertResponseRedirects('/2fa/verify');

        $this->submitCode($secret);
        $this->actAs($user->getEmail());
        $this->client->request('GET', '/zones');
        self::assertResponseIsSuccessful();
    }

    public function testSwitchingItOnForAUserKeepsTheAdministratorsProof(): void
    {
        [$admin, $adminSecret] = $this->userWithSecondFactor('2fa-boss@test.local', 'admin');
        $user = $this->createTestUser('2fa-plain@test.local');
        $this->client->loginUser($this->reload($admin));
        $this->submitCode($adminSecret);
        $this->actAs($user->getEmail());

        $this->switchItOn();
        self::assertResponseRedirects('/settings/security');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testANewLoginNeedsANewCode(): void
    {
        [$user, $secret] = $this->userWithSecondFactor();
        $this->logInWithPassword($user);
        $this->submitCode($secret);
        // A changed password ends the login but not the session.
        $this->db->update('users', ['password' => 'x'], ['id' => $user->getId()]);
        $this->client->request('GET', '/zones');
        self::assertResponseRedirects();
        $this->db->update('users', ['password' => $user->getPassword()], ['id' => $user->getId()]);

        $this->logInWithPassword($user);
        $this->client->request('GET', '/zones');
        self::assertResponseRedirects('/2fa/verify');
    }

    public function testTheCodeCanBeEnteredDuringMaintenance(): void
    {
        $this->givenSetting('system.maintenance_mode', '1');
        $this->logInWithPassword($this->userWithSecondFactor(role: 'admin')[0]);

        $this->client->request('GET', '/2fa/verify');
        self::assertResponseIsSuccessful();
    }

    public function testMaintenanceLetsOnlyAdministratorsIn(): void
    {
        $this->givenSetting('system.maintenance_mode', '1');

        $this->loginAsAdmin();
        $this->client->request('GET', '/zones');
        self::assertResponseIsSuccessful();

        $user = $this->loginAsNewUser();
        $this->client->request('GET', '/zones');
        self::assertResponseStatusCodeSame(503);

        $this->loginAsAdmin('2fa-acting@test.local');
        $this->actAs($user->getEmail());
        $this->client->request('GET', '/zones');
        self::assertResponseIsSuccessful();
    }

    public function testSwitchingItOnShowsTheRecoveryCodes(): void
    {
        $user = $this->createTestUser('2fa-setup@test.local', password: self::PASSWORD);
        $this->logInWithPassword($user);
        $this->switchItOn();
        self::assertResponseRedirects('/settings/security');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testSwitchingItOffAndNewRecoveryCodesNeedThePassword(): void
    {
        [$user, $secret] = $this->userWithSecondFactor();
        $this->logInWithPassword($user);
        $this->submitCode($secret);

        // The dialogs carry the field the server asks for.
        $this->submitDialog('/settings/two-factor/regenerate', 'wrong');
        self::assertSame(0, $this->recoveryCodes($user));
        $this->submitDialog('/settings/two-factor/regenerate', self::PASSWORD);
        self::assertSame(8, $this->recoveryCodes($user));

        $this->submitDialog('/settings/two-factor/disable', 'wrong');
        self::assertTrue($this->reload($user)->isTwoFactorEnabled());
        $this->submitDialog('/settings/two-factor/disable', self::PASSWORD);
        self::assertFalse($this->reload($user)->isTwoFactorEnabled());
    }

    private function submitDialog(string $action, string $password): void
    {
        $crawler = $this->client->request('GET', '/settings/security');
        $form = $crawler->filter('form[action="' . $action . '"]');
        self::assertCount(1, $crawler->filter('input[name="current_password"][form="' . $form->attr('id') . '"]'));
        $this->client->request('POST', $action, [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'current_password' => $password,
        ]);
        self::assertResponseRedirects('/settings/security');
    }

    private function recoveryCodes(User $user): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM two_factor_recovery_codes WHERE user_id = ?', [$user->getId()]);
    }

    /** @return array{User, string} the user and the plain TOTP secret */
    private function userWithSecondFactor(string $email = '2fa-user@test.local', string $role = 'user'): array
    {
        $service = static::getContainer()->get(TwoFactorService::class);
        $secret = $service->generateSecret();
        $user = $this->createTestUser($email, $role, password: self::PASSWORD);
        $this->db->update('users', [
            'two_factor_enabled' => 1,
            // An unencrypted value is still accepted, see TwoFactorService::decryptSecret().
            'two_factor_secret' => static::getContainer()->get(\App\Service\CredentialEncryptionService::class)->encrypt(['secret' => $secret]),
        ], ['id' => $user->getId()]);

        return [$user, $secret];
    }

    private function reload(User $user): User
    {
        return User::fromArray($this->db->fetchAssociative('SELECT * FROM users WHERE id = ?', [$user->getId()]) ?: []);
    }

    private function submitCode(string $secret): void
    {
        $crawler = $this->client->request('GET', '/2fa/verify');
        $this->client->request('POST', '/2fa/verify', [
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
            'code' => TOTP::createFromSecret($secret)->now(),
        ]);
    }

    private function switchItOn(): void
    {
        $crawler = $this->client->request('GET', '/settings/security');
        $secret = $this->client->getRequest()->getSession()->get('two_factor_setup_secret');
        $this->client->request('POST', '/settings/two-factor/setup', [
            '_csrf_token' => $crawler->filter('form[action="/settings/two-factor/setup"] input[name="_csrf_token"]')->attr('value'),
            'code' => TOTP::createFromSecret($secret)->now(),
        ]);
    }

    private function logInWithPassword(User $user): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->request('POST', '/login', [
            '_email' => $user->getEmail(),
            '_password' => self::PASSWORD,
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
        ]);
    }
}
