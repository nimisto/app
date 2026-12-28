<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Admin;

use App\Service\PasswordPolicyService;
use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The accounts section of system settings: registration and the zone lifecycle.
 * tearDown() puts every stored value back to what it was before the test.
 */
class AccountsSettingsTest extends FunctionalTestCase
{
    private const KEYS = [
        'registration.enabled',
        'registration.email_verification',
        PasswordPolicyService::BREACH_CHECK_SETTING,
        'zone.delete_dns_after_days',
        'zone.delete_data_after_days',
    ];

    /** @var array<string, string|false> key => stored value, false when the key had no row */
    private array $stored = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $key) {
            $this->stored[$key] = $this->value($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->stored as $key => $value) {
            $this->db->delete('settings', ['`key`' => $key]);
            if ($value !== false) {
                $this->db->insert('settings', ['`key`' => $key, 'value' => $value]);
            }
        }
        parent::tearDown();
    }

    public function testRegistrationAndZoneLifecycleAreSaved(): void
    {
        $this->submit(['zone_delete_dns_after_days' => '12', 'zone_delete_data_after_days' => '34'], registration: false);

        $this->assertSame('0', $this->value('registration.enabled'));
        $this->assertSame('12', $this->value('zone.delete_dns_after_days'));
        $this->assertSame('34', $this->value('zone.delete_data_after_days'));
    }

    #[TestWith([false, '0'])]
    #[TestWith([true, '1'])]
    public function testTheBreachedPasswordCheckIsSaved(bool $on, string $stored): void
    {
        $this->submit([], registration: false, breachCheck: $on);

        $this->assertSame($stored, $this->value(PasswordPolicyService::BREACH_CHECK_SETTING));
    }

    #[DataProvider('invalidPeriodProvider')]
    public function testAnInvalidPeriodSavesNothing(string $field, string $value): void
    {
        $this->submit(['zone_delete_dns_after_days' => '12', 'zone_delete_data_after_days' => '34', $field => $value], registration: false);

        foreach (self::KEYS as $key) {
            $this->assertSame($this->stored[$key], $this->value($key), $key);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function invalidPeriodProvider(): array
    {
        return [
            'DNS removed on the next run' => ['zone_delete_dns_after_days', '0'],
            'empty DNS period' => ['zone_delete_dns_after_days', ''],
            'negative DNS period' => ['zone_delete_dns_after_days', '-1'],
            'DNS period over a year' => ['zone_delete_dns_after_days', '366'],
            'data period over a year' => ['zone_delete_data_after_days', '366'],
        ];
    }

    /** @param array<string, string> $fields */
    private function submit(array $fields, bool $registration, bool $breachCheck = true): void
    {
        $this->loginAsAdmin('func-accounts-settings@test.local');
        $crawler = $this->client->request('GET', '/admin/settings/accounts');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[action$="/admin/settings/accounts"]')->form($fields);
        $registration ? $form['registration_enabled']->tick() : $form['registration_enabled']->untick();
        $breachCheck ? $form['security_breached_password_check']->tick() : $form['security_breached_password_check']->untick();
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/settings/accounts');
    }

    private function value(string $key): string|false
    {
        return $this->db->fetchOne('SELECT value FROM settings WHERE `key` = ?', [$key]);
    }
}
