<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Dns;

use App\Service\Dns\IdnNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IdnNormalizerTest extends TestCase
{
    #[DataProvider('toAsciiProvider')]
    public function testToAscii(string $input, ?string $expected): void
    {
        $this->assertSame($expected, IdnNormalizer::toAscii($input));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function toAsciiProvider(): iterable
    {
        yield 'cyrillic idn' => ['педсайт.рф', 'xn--80ahcs0aoj.xn--p1ai'];
        yield 'cyrillic idn uppercased -> lowercased by ICU' => ['ПЕДСАЙТ.РФ', 'xn--80ahcs0aoj.xn--p1ai'];
        yield 'chinese tld idn' => ['пример.中国', 'xn--e1afmkfd.xn--fiqs8s'];
        yield 'apex sentinel' => ['@', '@'];
        yield 'wildcard sentinel' => ['*', '*'];
        yield 'wildcard idn label' => ['*.педсайт.рф', '*.xn--80ahcs0aoj.xn--p1ai'];
        yield 'dmarc underscore label' => ['_dmarc', '_dmarc'];
        yield 'srv underscore labels' => ['_sip._tcp.example.com', '_sip._tcp.example.com'];
        yield 'already ace no-op' => ['xn--80ahcs0aoj.xn--p1ai', 'xn--80ahcs0aoj.xn--p1ai'];
        yield 'plain ascii domain no-op' => ['example.com', 'example.com'];
        yield 'reverse ptr in-addr.arpa passthrough' => ['1.0.0.127.in-addr.arpa', '1.0.0.127.in-addr.arpa'];
        yield 'reverse ptr ip6.arpa passthrough' => ['1.0.0.0.ip6.arpa', '1.0.0.0.ip6.arpa'];
        yield 'empty -> null' => ['', null];
        yield 'over-long non-ascii label -> null' => [str_repeat('пример', 12) . '.рф', null];
        yield 'over-long pure ascii (>253) -> null' => [str_repeat('a', 260) . '.com', null];
    }

    public function testToAsciiIsIdempotent(): void
    {
        $once = IdnNormalizer::toAscii('педсайт.рф');
        $this->assertNotNull($once);
        $this->assertSame($once, IdnNormalizer::toAscii($once));
    }

    #[DataProvider('toUnicodeProvider')]
    public function testToUnicode(string $input, string $expected): void
    {
        $this->assertSame($expected, IdnNormalizer::toUnicode($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function toUnicodeProvider(): iterable
    {
        yield 'ace -> unicode' => ['xn--80ahcs0aoj.xn--p1ai', 'педсайт.рф'];
        yield 'plain ascii no-op' => ['example.com', 'example.com'];
        yield 'empty -> empty' => ['', ''];
        // A malformed punycode label cannot be decoded; the input is returned
        // unchanged rather than throwing, so a garbled stored value is safe to
        // render in a template.
        yield 'undecodable punycode returns input' => ['xn--foo bar.com', 'xn--foo bar.com'];
    }

    public function testRoundTrip(): void
    {
        $ace = IdnNormalizer::toAscii('почта.педсайт.рф');
        $this->assertSame('xn--80a1acny.xn--80ahcs0aoj.xn--p1ai', $ace);
        $this->assertSame('почта.педсайт.рф', IdnNormalizer::toUnicode((string) $ace));
    }
}
