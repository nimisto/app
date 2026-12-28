<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dns;

use App\Service\Dns\PublicSuffixList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shipped list: plain rules, wildcards, exceptions, national names, and what is left out on purpose.
 */
class PublicSuffixListTest extends TestCase
{
    #[DataProvider('names')]
    public function testContains(string $name, bool $expected): void
    {
        $list = new PublicSuffixList(dirname(__DIR__, 4) . '/config/public-suffixes.txt');

        self::assertSame($expected, $list->contains($name));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function names(): iterable
    {
        yield 'rule' => ['co.uk', true];
        yield 'name below a rule' => ['example.co.uk', false];
        yield 'ordinary name' => ['example.com', false];
        yield 'wildcard' => ['anything.ck', true];
        yield 'parent of a wildcard' => ['sch.uk', true];
        yield 'name below a wildcard' => ['shop.anything.ck', false];
        yield 'exception to a wildcard' => ['www.ck', false];
        yield 'national name in ACE' => ['xn--55qx5d.cn', true];
        yield 'reverse tree' => ['in-addr.arpa', true];
        yield 'reverse zone' => ['2.0.192.in-addr.arpa', false];
        yield 'private section' => ['github.io', false];
    }
}
