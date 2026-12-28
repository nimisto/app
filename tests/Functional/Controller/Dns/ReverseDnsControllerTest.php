<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Dns;

use App\Tests\Functional\FunctionalTestCase;

class ReverseDnsControllerTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The reverse-zone form is offered only while an NS group is available.
        $this->nsGroupId();
    }

    public function testZoneListLinksToReverseCreate(): void
    {
        // The orphan-page defect itself: the route existed and worked, but nothing
        // in the panel linked to it, so it was reachable only by typing the URL.
        $user = $this->loginAsNewUser('func-reverse-link@test.local');

        // The account needs at least one zone: zone_list overrides page_header and
        // renders nothing (page actions included) while the list is empty and
        // unfiltered, showing components/empty_state instead – which deliberately
        // carries a single action, "Add zone".
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, type, status, sync_status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$user->getId(), 'reverse-link-' . self::testToken() . '.test', $this->nsGroupId(), 'master', 'active', 'synced'],
        );

        $crawler = $this->client->request('GET', '/zones');

        $this->assertResponseIsSuccessful();
        $this->assertGreaterThan(0, $crawler->filter('a[href="/zones/reverse/create"]')->count());
        // And it sits between Import and Add, so the three read as a set.
        $actions = $crawler->filter('a[href="/zones/import"], a[href="/zones/reverse/create"], a[href="/zones/create"]')
            ->each(fn($node): string => (string) $node->attr('href'));
        $this->assertSame(['/zones/import', '/zones/reverse/create', '/zones/create'], $actions);
    }

    public function testEmptyZoneListStillOffersReverseCreate(): void
    {
        // The complement of the test above, and the state it documents as a gap:
        // zone_list suppresses the whole page-actions header while the list is
        // empty, so the "Reverse zone" button used to be absent exactly when the
        // account was new. The empty state now carries it as a secondary action.
        $this->loginAsNewUser('func-reverse-empty-list@test.local');

        $crawler = $this->client->request('GET', '/zones');

        $this->assertResponseIsSuccessful();
        // Really the empty state, not a list that happens to contain the link.
        $this->assertSame(0, $crawler->filter('table')->count());
        $this->assertGreaterThan(0, $crawler->filter('a[href="/zones/reverse/create"]')->count());
        // The primary action stays first and stays the forward zone: a first-time
        // user's first zone is a forward one, which is why the header is suppressed
        // in favour of a single strong call to action in the first place.
        $actions = $crawler->filter('a[href="/zones/create"], a[href="/zones/reverse/create"]')
            ->each(fn($node): string => (string) $node->attr('href'));
        $this->assertSame(['/zones/create', '/zones/reverse/create'], $actions);
    }

    public function testReverseCreateFormCarriesThePerFamilyPrefixMap(): void
    {
        // The zone-size filter is client-side, so what a functional test can prove
        // is that its inputs are on the page: the form's Alpine component, the
        // full option list, a family for every offered value, and the binding that
        // pushes the narrowed list into the size selector. Without any one of them
        // an IPv4 address still offers the nine IPv6-only sizes.
        $this->loginAsAdmin('func-reverse-prefix-map@test.local');

        $crawler = $this->client->request('GET', '/zones/reverse/create');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[action="/zones/reverse/create"]');
        $this->assertSame(1, $form->count());
        $xData = (string) $form->attr('x-data');
        $this->assertStringStartsWith('reverseZoneForm(', $xData);

        $this->assertSame(1, preg_match('/prefixFamilies: (\{.*\}) \}\)$/s', $xData, $m));
        /** @var array<string, string> $families */
        $families = json_decode($m[1], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('v4', $families['24'] ?? null);
        $this->assertSame('v6', $families['48'] ?? null);
        $this->assertCount(12, $families);

        $sizeSelect = $crawler->filterXPath('//div[input[@name="prefix_length"]]');
        $this->assertSame(1, $sizeSelect->count());
        $this->assertStringContainsString('options = prefixOptions', (string) $sizeSelect->attr('x-effect'));
    }

    public function testReverseCreateStoresSlash48ZoneForIpv6(): void
    {
        $user = $this->loginAsAdmin('func-reverse-ipv6@test.local');

        // Third hextet from the process token, so parallel runs do not fight over
        // the same globally unique zone name.
        $group = str_pad(substr(dechex(crc32(self::testToken())), 0, 4), 4, '0', \STR_PAD_LEFT);
        $ip = '2001:db8:' . $group . '::1';
        // /48 = the first 12 nibbles of the expanded address, reversed.
        $expected = implode('.', array_reverse(str_split('20010db8' . $group))) . '.ip6.arpa';

        $crawler = $this->client->request('GET', '/zones/reverse/create');
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/zones/reverse/create', [
            'ip_address' => $ip,
            'prefix_length' => '',
            'ns_group_id' => '',
            '_csrf_token' => $token,
        ]);

        $this->assertResponseRedirects();

        $stored = $this->db->fetchOne(
            'SELECT domain_name FROM user_domains WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$user->getId()],
        );
        // Against the old hardcoded prefix length of 24 this was 6 nibbles.
        $this->assertSame($expected, $stored);
    }

    public function testReverseCreateRejectsPrefixFromOtherFamily(): void
    {
        $user = $this->loginAsAdmin('func-reverse-prefix@test.local');

        $crawler = $this->client->request('GET', '/zones/reverse/create');
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/zones/reverse/create', [
            'ip_address' => '198.51.100.7',
            'prefix_length' => '48',
            'ns_group_id' => '',
            '_csrf_token' => $token,
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'This zone size cannot be used with the IP address you entered.',
            (string) $this->client->getResponse()->getContent(),
        );
        $this->assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$user->getId()]),
        );
    }

    public function testReverseCreateFlashesInsteadOf500WhenQuotaExceeded(): void
    {
        // Regression: store() had no catch for QuotaExceededException, so a user at
        // their zone limit got an HTTP 500 here while /zones/create showed a flash
        // (ExceptionSubscriber maps /api paths only).
        $user = $this->loginAsNewUser('func-reverse-quota@test.local');

        // The quota is tripped with a limit of 1 plus one zone the user already owns.
        $this->givenGroupLimits($user->getId(), maxDomains: 1);
        $this->db->executeStatement(
            'INSERT INTO user_domains (user_id, domain_name, ns_group_id, type, status, sync_status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$user->getId(), 'quota-filler-' . self::testToken() . '.test', $this->nsGroupId(), 'master', 'active', 'synced'],
        );

        $crawler = $this->client->request('GET', '/zones/reverse/create');
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/zones/reverse/create', [
            'ip_address' => '203.0.113.7',
            'prefix_length' => '',
            'ns_group_id' => '',
            '_csrf_token' => $token,
        ]);

        // A flash + redirect, never a 500, and no zone created.
        $this->assertResponseRedirects('/zones/reverse/create');
        $this->assertSame(
            1,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$user->getId()]),
        );

        // And specifically the quota flash, not the generic creation-failed one.
        // Asserting only "a redirect" would also be satisfied by the broader
        // catch (\RuntimeException) branch, so it would not prove this catch at all.
        // components/toast.html.twig renders the message inside an x-init attribute
        // through |e('js'), which turns every space into \x20 – undo that first.
        $this->client->followRedirect();
        $body = str_replace(['\\x20', '\\u0020'], ' ', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('You have reached the limit of 1 domains.', $body);
    }

    public function testReverseCreateRejectsNsGroupNotAvailableToUser(): void
    {
        // Regression: this action had no catch for NsGroupUnavailableException, so
        // an unentitled group id escaped it and rendered a 500 (ExceptionSubscriber
        // only maps /api paths). It must be a field error on the re-rendered form.
        $user = $this->loginAsNewUser('func-reverse-nsgroup@test.local');

        $foreignUserGroupId = $this->foreignUserGroupId($user->getUserGroupId());
        $nsGroupId = $this->createTestNsGroup('reverse');
        $this->db->executeStatement(
            'INSERT INTO ns_group_user_groups (ns_group_id, user_group_id) VALUES (?, ?)',
            [$nsGroupId, $foreignUserGroupId],
        );

        $crawler = $this->client->request('GET', '/zones/reverse/create');
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        // The restricted group must not even be offered.
        $this->assertStringNotContainsString(
            'nstest-' . self::testToken(),
            (string) $this->client->getResponse()->getContent(),
        );

        $rendered = $this->client->request('POST', '/zones/reverse/create', [
            'ip_address' => '198.51.100.7',
            'ns_group_id' => (string) $nsGroupId,
            '_csrf_token' => $token,
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'This NS group is not available for your account.',
            (string) $this->client->getResponse()->getContent(),
        );
        // On this form the first offered option is the empty "Default group" one,
        // so the fallback lands there rather than on a concrete group.
        $this->assertNsGroupSelectorFallsBackToFirstOption($rendered);
        $this->assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$user->getId()]),
        );
    }
}
