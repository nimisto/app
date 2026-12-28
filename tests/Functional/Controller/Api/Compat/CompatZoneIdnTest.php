<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Api\Compat;

use App\Entity\User;
use App\Service\IntegrationService;
use App\Tests\Functional\FunctionalTestCase;

/**
 * The ISPmanager compat channel (/dnsmgr) must handle internationalized
 * (national) domain names: `domain.edit` with a Unicode name stores the zone as
 * ACE (punycode), and repeating the same `domain.edit` is idempotent - the zone
 * is found via findUserZoneByName()'s Unicode->ACE normalization, so ISPmanager
 * re-sending the Unicode name never creates a duplicate.
 */
class CompatZoneIdnTest extends FunctionalTestCase
{
    /**
     * Provision and enable the dedicated compat credential for a user (the
     * account password is never a valid compat login).
     *
     * @return array{0: string, 1: string} [login, secret] for authinfo=login:secret
     */
    private function compatCredential(User $user): array
    {
        /** @var IntegrationService $svc */
        $svc = static::getContainer()->get(IntegrationService::class);
        $secret = $svc->regenerateCompatSecret($user);
        $svc->updateCompatSettings($user, true, null);
        $login = (string) $this->db->fetchOne('SELECT compat_username FROM users WHERE id = ?', [$user->getId()]);

        return [$login, $secret];
    }

    /**
     * The compat surface is part of API access, so the account needs a group that
     * includes it before ISPmanager can drive anything.
     */
    private function giveApiAccess(User $user): void
    {
        $this->givenGroupLimits($user->getId(), ['api_access']);
    }

    public function testDomainEditWithUnicodeStoresAceAndIsIdempotent(): void
    {
        $user = $this->createTestUser('func-compat-idn@test.local');
        $this->giveApiAccess($user);
        [$login, $secret] = $this->compatCredential($user);
        $this->nsGroupId();

        // First domain.edit: create the zone from a Unicode name.
        $this->client->request('POST', '/dnsmgr?func=domain.edit&out=json', [
            'sok' => 'ok',
            'name' => 'педсайт.рф',
            'authinfo' => $login . ':' . $secret,
        ]);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        // Stored canonically as ACE (the raw UTF-8 name is what PowerDNS 422s).
        $rows = $this->db->fetchAllAssociative(
            'SELECT domain_name FROM user_domains WHERE user_id = ?',
            [$user->getId()],
        );
        $this->assertCount(1, $rows);
        $this->assertSame('xn--80ahcs0aoj.xn--p1ai', $rows[0]['domain_name']);

        // Repeat the identical domain.edit: idempotent. findUserZoneByName()
        // normalizes the incoming Unicode name to ACE, finds the existing zone,
        // and returns a benign <ok/> without creating a second row.
        $this->client->request('POST', '/dnsmgr?func=domain.edit&out=json', [
            'sok' => 'ok',
            'name' => 'педсайт.рф',
            'authinfo' => $login . ':' . $secret,
        ]);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        $count = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM user_domains WHERE user_id = ?',
            [$user->getId()],
        );
        $this->assertSame(1, $count, 'The repeated domain.edit must not create a duplicate zone.');
    }
}
