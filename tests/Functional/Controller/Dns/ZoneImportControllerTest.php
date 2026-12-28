<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller\Dns;

use App\Tests\Functional\FunctionalTestCase;

class ZoneImportControllerTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The import form is offered only while an NS group is available.
        $this->nsGroupId();
    }

    public function testImportRejectsNsGroupNotAvailableToUser(): void
    {
        // The import surface offers only the groups available to the user and
        // ZoneService rejects any other, but until now that rejection path had no
        // executed coverage on this form – only on /zones/create and
        // /zones/reverse/create. Without the catch it is an HTTP 500, because
        // NsGroupUnavailableException extends \RuntimeException and
        // ExceptionSubscriber maps /api paths only.
        $user = $this->loginAsNewUser('func-import-nsgroup@test.local');

        $foreignUserGroupId = $this->foreignUserGroupId($user->getUserGroupId());
        $nsGroupId = $this->createTestNsGroup('import');
        $this->db->executeStatement(
            'INSERT INTO ns_group_user_groups (ns_group_id, user_group_id) VALUES (?, ?)',
            [$nsGroupId, $foreignUserGroupId],
        );

        $crawler = $this->client->request('GET', '/zones/import');
        $this->assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        // The restricted group must not even be offered.
        $this->assertStringNotContainsString(
            'nstest-' . self::testToken(),
            (string) $this->client->getResponse()->getContent(),
        );

        $domain = 'import-nsgroup-' . self::testToken() . '.test';
        // One POST only: zoneImportLimiter allows 10 per hour per user, and looping
        // submissions inside a test is how that limit gets hit by accident.
        $rendered = $this->client->request('POST', '/zones/import', [
            'zone_content' => $this->minimalZoneFile($domain),
            'domain_name' => $domain,
            'ns_group_id' => (string) $nsGroupId,
            '_csrf_token' => $token,
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(
            'This NS group is not available for your account.',
            (string) $this->client->getResponse()->getContent(),
        );
        $this->assertNsGroupSelectorFallsBackToFirstOption($rendered);
        $this->assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$user->getId()]),
        );
    }

    public function testTheDropZoneSubmitsTheChosenFile(): void
    {
        // The drop zone is the shared components/file_drop_zone.html.twig: its
        // hidden input must keep the name the controller reads and sit inside
        // the multipart form. A file with a refused extension proves the upload
        // arrived without importing anything.
        $user = $this->loginAsNewUser('func-import-dropzone@test.local');

        $crawler = $this->client->request('GET', '/zones/import');
        $this->assertResponseIsSuccessful();
        $input = $crawler->filter('form[enctype="multipart/form-data"] input#zone_file[type="file"][name="zone_file"]');
        $this->assertCount(1, $input);
        $this->assertSame('.zone,.txt,.bind', $input->attr('accept'));
        $this->assertCount(2, $crawler->filter('label[for="zone_file"]'), 'the row label and the drop zone\'s own link');

        $path = sys_get_temp_dir() . '/func-import-' . self::testToken() . '.exe';
        file_put_contents($path, 'not a zone');
        $form = $crawler->filter('form[action$="/zones/import"]')->form();
        $form['zone_file']->upload($path);
        try {
            $this->client->submit($form);
        } finally {
            @unlink($path);
        }

        $this->assertResponseRedirects('/zones/import');
        $this->assertSame(
            [static::getContainer()->get('translator')->trans('zone.import.invalid_file_type')],
            $this->client->getRequest()->getSession()->getFlashBag()->peek('error'),
        );
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_domains WHERE user_id = ?', [$user->getId()]));
    }

    /**
     * A BIND payload small enough to parse but complete enough to reach
     * ZoneService::create(), which is where the NS-group check lives.
     */
    private function minimalZoneFile(string $domain): string
    {
        return <<<ZONE
        \$TTL 3600
        {$domain}. IN SOA ns1.example.com. admin.example.com. ( 1 3600 600 86400 3600 )
        {$domain}. IN NS ns1.example.com.
        www.{$domain}. IN A 192.0.2.1
        ZONE;
    }
}
