<?php

declare(strict_types=1);

namespace App\Service\Dns;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The names registries hand out domains under (`co.uk`, `com.au`), from the ICANN section of the Public Suffix List.
 * Rules with one label are left out: a zone name always has two. The section with private names (`github.io`) is left out as
 * well, because their owners do run them as zones.
 *
 * `config/public-suffixes.txt` holds the rules; `tools/dns/update-public-suffixes.php` writes it.
 *
 * @see \App\Service\DnsBlacklistService::checkPublicSuffix() the rule built on it
 */
class PublicSuffixList
{
    /** @var array<string, true>|null */
    private ?array $rules = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/public-suffixes.txt')]
        private string $file,
    ) {
    }

    /**
     * Whether the name itself is a public suffix. Names below one are not. The parent of a wildcard counts as well:
     * the list has `*.sch.uk` without `sch.uk`, and every name below that belongs to somebody else too.
     *
     * @param string $name lowercase ACE name without a trailing dot
     */
    public function contains(string $name): bool
    {
        $rules = $this->rules ??= $this->load();
        $parent = strstr($name, '.');

        return !isset($rules['!' . $name])
            && (isset($rules[$name]) || isset($rules['*.' . $name]) || ($parent !== false && isset($rules['*' . $parent])));
    }

    /**
     * @return array<string, true>
     */
    private function load(): array
    {
        $lines = file($this->file, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            throw new \RuntimeException(sprintf('Cannot read "%s".', $this->file));
        }

        return array_fill_keys(array_filter($lines, static fn (string $line): bool => !str_starts_with($line, '//')), true);
    }
}
