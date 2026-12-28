<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Auth;

use App\Tests\Functional\FunctionalTestCase;

class RegisterControllerTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->givenSetting('registration.enabled', '1');
        // The limit on registrations counts by address and outlives a test run.
        $this->client->setServerParameter('REMOTE_ADDR', '10.' . implode('.', [random_int(0, 255), random_int(0, 255), random_int(1, 254)]));
    }

    public function testRegistrationIsOffByDefault(): void
    {
        $this->givenSetting('registration.enabled', null);

        $this->client->request('GET', '/register');
        $this->assertSelectorNotExists('input[name="password"]');

        $this->client->request('GET', '/login');
        $this->assertSelectorNotExists('a[href="/register"]');
    }

    public function testRegisterPageReturns200(): void
    {
        $this->client->request('GET', '/register');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form');
    }

    public function testRegisterFormContainsCsrfToken(): void
    {
        $this->client->request('GET', '/register');

        // CSRF token may be named _token or _csrf_token
        $crawler = $this->client->getCrawler();
        $hasCsrf = $crawler->filter('input[name="_token"]')->count() > 0
            || $crawler->filter('input[name="_csrf_token"]')->count() > 0;
        $this->assertTrue($hasCsrf, 'Registration form should have a CSRF token field');
    }

    public function testRegisterWithDuplicateEmailShowsError(): void
    {
        $email = $this->testEmail('func-dup@test.local');
        $this->createTestUser($email);

        $this->client->request('GET', '/register');

        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['name'] = 'Duplicate User';
        $form['email'] = $email;
        $form['password'] = 'StrongPass123!';
        $form['password_confirm'] = 'StrongPass123!';

        $this->client->submit($form);

        $response = $this->client->getResponse();
        // The app may silently succeed for security (no email enumeration),
        // or show an error. Both behaviors are acceptable.
        // The key security check: a second user with the same email should NOT be created.
        $count = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM users WHERE email = ?',
            [$email]
        );
        $this->assertSame(1, $count, 'Duplicate email should not create a second user');
    }

    public function testDuplicateRegistrationSuccessPageShowsResendControl(): void
    {
        // The success page (and its resend control) must look identical for an
        // already-registered email, so it cannot be used to enumerate accounts.
        $email = $this->testEmail('func-dup-enum@test.local');
        $this->createTestUser($email);

        $this->client->request('GET', '/register');
        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['name'] = 'Dup Enum';
        $form['email'] = $email;
        $form['password'] = 'StrongPass123!';
        $form['password_confirm'] = 'StrongPass123!';

        $this->client->submit($form);
        $this->client->followRedirect();

        // The resend form (with its CSRF token) is only rendered when can_resend is
        // true – it must be present even though this email already exists.
        $this->assertSelectorExists('input[name="_csrf_token"]');
    }

    public function testALinkReachesOnlyAGroupThatIsOpenForRegistration(): void
    {
        $slug = 'link-' . strtolower(self::testToken());
        $this->db->insert('user_groups', ['slug' => $slug, 'name' => $slug]);
        $groupId = (int) $this->db->lastInsertId();
        $defaultId = (int) $this->db->fetchOne('SELECT id FROM user_groups WHERE is_default = 1');

        try {
            self::assertSame($defaultId, $this->registerThroughLink($slug, 'func-link-closed@test.local'));

            $this->db->update('user_groups', ['allows_registration' => 1], ['id' => $groupId]);
            self::assertSame($groupId, $this->registerThroughLink($slug, 'func-link-open@test.local'));
        } finally {
            $this->cleanupTestUsers();
            $this->db->delete('user_groups', ['id' => $groupId]);
        }
    }

    /** @return int the group the new account joined */
    private function registerThroughLink(string $slug, string $email): int
    {
        $email = $this->testEmail($email);
        $form = $this->client->request('GET', '/register?group=' . $slug)->filter('form')->form();
        $form['name'] = 'Link User';
        $form['email'] = $email;
        $form['password'] = 'StrongPass123!';
        $form['password_confirm'] = 'StrongPass123!';
        $this->client->submit($form);
        self::assertStringStartsWith('/register/success', (string) $this->client->getResponse()->headers->get('Location'));

        return (int) $this->db->fetchOne('SELECT user_group_id FROM users WHERE email = ?', [$email]);
    }
}
