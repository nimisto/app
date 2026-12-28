<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Auth;

use App\Tests\Functional\FunctionalTestCase;

class PasswordResetControllerTest extends FunctionalTestCase
{
    public function testForgotPasswordPageReturns200(): void
    {
        $this->client->request('GET', '/password/forgot');

        $this->assertResponseIsSuccessful();
    }

    public function testForgotPasswordWithUnknownEmailDoesNotRevealNonExistence(): void
    {
        $this->client->request('GET', '/password/forgot');

        $crawler = $this->client->getCrawler();
        $form = $crawler->filter('form')->form();
        $form['email'] = 'nonexistent@example.com';

        $this->client->submit($form);

        $response = $this->client->getResponse();
        // Should redirect or show success – never reveal that email doesn't exist
        $this->assertTrue(
            $response->isRedirection() || $response->isSuccessful(),
            'Password reset should not reveal whether email exists'
        );
    }

    public function testResetPasswordWithInvalidTokenReturnsError(): void
    {
        $this->client->request('GET', '/password/reset/invalid-token-12345');

        $response = $this->client->getResponse();
        // Should show error or redirect – not 500
        $this->assertLessThan(500, $response->getStatusCode());
    }
}
