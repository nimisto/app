<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Every list page opens with the shared filter bar (components/list_filter_bar.html.twig):
 * one `flow-root` > `flex` row of components/list_filter_dropdown triggers – a one-line
 * label, a menu of links – that wraps where the page has more filters than a narrow screen
 * holds, and a GET form (the search box, or a date filter's custom range where a list has
 * no search) that carries the active filters as hidden fields. /zones is
 * covered by its own tests.
 */
class ListFilterBarTest extends FunctionalTestCase
{
    /**
     * @param string                     $first  the first trigger's label, up to its colon
     * @param 'search'|'range'|null      $form   the GET form that keeps the filters: the search box, the custom date range, none
     * @param array<string, string>|null $hidden that form's hidden fields
     */
    #[DataProvider('listProvider')]
    public function testListOpensWithTheSharedFilterBar(string $url, bool $admin, string $first, bool $wrap, ?string $form, ?array $hidden): void
    {
        $email = 'func-list-bar-' . md5($url) . '@test.local';
        $admin ? $this->loginAsAdmin($email) : $this->loginAsNewUser($email);

        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $row = $page->filter('main div.border-b.pb-4 > div.flow-root > div.flex');
        self::assertCount(1, $row, 'one bar');
        self::assertContains($wrap ? 'flex-wrap' : 'divide-x', explode(' ', (string) $row->attr('class')));

        $trigger = $row->children()->first();
        self::assertSame($first, preg_replace('/:.*$/s', '', trim($trigger->filter('button > span.whitespace-nowrap')->text())));
        self::assertGreaterThan(0, $trigger->filter('[role="menu"] > a[role="menuitem"]')->count(), 'its menu');

        $search = $page->filter('main form[method="get"]')->reduce(static fn (Crawler $f): bool => $f->filter('input[name="search"]')->count() > 0);
        $range = $page->filter('main [x-show="showCustom"] form[method="get"]');
        self::assertCount($form === 'search' ? 1 : 0, $search, 'the search box');
        if ($form === null) {
            self::assertCount(0, $range);

            return;
        }
        $kept = [];
        foreach (($form === 'search' ? $search : $range)->filter('input[type="hidden"]') as $input) {
            $kept[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertSame($hidden, $kept);
    }

    /** @return array<string, array{string, bool, string, bool, 'search'|'range'|null, array<string, string>|null}> */
    public static function listProvider(): array
    {
        return [
            'blacklist' => ['/admin/blacklist?search=x&sort=oldest', true, 'Sort', false, 'search', ['sort' => 'oldest']],
            'users' => ['/admin/users?status=active&role=admin', true, 'Sort', true, 'search', ['status' => 'active', 'role' => 'admin']],
            'activity (client)' => ['/settings/activity?action=login.success&sort=oldest', false, 'Sort', true, 'range', ['action' => 'login.success', 'sort' => 'oldest', 'date_from' => '', 'date_to' => '']],
            'activity (admin)' => ['/settings/activity?user_filter=all&action=login.success&date_from=2026-01-01&date_to=2026-01-31', true, 'Sort', true, 'search', ['user_filter' => 'all', 'action' => 'login.success', 'date_from' => '2026-01-01', 'date_to' => '2026-01-31']],
            'api logs' => ['/settings/api-logs?method=GET&sort=oldest', false, 'Sort', true, 'range', ['method' => 'GET', 'sort' => 'oldest', 'date_from' => '', 'date_to' => '']],
        ];
    }

    /** The search box's × drops the search alone, as on /zones – every filter and the sort stay. */
    public function testUserSearchClearKeepsEveryOtherParameter(): void
    {
        $this->loginAsAdmin('func-list-bar-clear@test.local');

        $page = $this->client->request('GET', '/admin/users?search=a&status=active&role=user&user_group=-1&sort=oldest');
        self::assertResponseIsSuccessful();

        $clear = $page->filter('main form[method="get"]')
            ->reduce(static fn (Crawler $f): bool => $f->filter('input[name="search"]')->count() > 0)
            ->filter('a');
        self::assertCount(1, $clear, 'the × link');
        self::assertSame(
            ['/admin/users', ['status' => 'active', 'role' => 'user', 'user_group' => '-1', 'sort' => 'oldest']],
            self::splitUrl((string) $clear->attr('href')),
        );
    }

    /**
     * "All time" in a date filter is the list without `date_from`/`date_to` (and on its first page),
     * keeping the other filters – not the current dates again.
     *
     * @param array<string, string> $kept the query "All time" must carry
     */
    #[DataProvider('allTimeProvider')]
    public function testAllTimeDropsTheDatesAndThePage(string $url, array $kept): void
    {
        $this->loginAsNewUser('func-list-bar-all-time-' . md5($url) . '@test.local');

        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $allTime = $page->filter('main [role="menu"] > a[role="menuitem"]')
            ->reduce(static fn (Crawler $a): bool => trim($a->text()) === 'All time');
        self::assertCount(1, $allTime, 'the "All time" preset');
        self::assertSame([(string) parse_url($url, PHP_URL_PATH), $kept], self::splitUrl((string) $allTime->attr('href')));
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function allTimeProvider(): array
    {
        return [
            'activity' => ['/settings/activity?action=login.success&sort=oldest&date_from=2026-01-01&date_to=2026-01-31&page=2', ['action' => 'login.success', 'sort' => 'oldest']],
            'api logs' => ['/settings/api-logs?method=GET&status_code=200&sort=oldest&date_from=2026-01-01&date_to=2026-01-31&page=2', ['method' => 'GET', 'status_code' => '200', 'sort' => 'oldest']],
        ];
    }

    /** @return array{string, array<int|string, mixed>} a link's path and its parsed query */
    private static function splitUrl(string $href): array
    {
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);

        return [(string) parse_url($href, PHP_URL_PATH), $query];
    }
}
