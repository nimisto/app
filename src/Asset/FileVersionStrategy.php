<?php

declare(strict_types=1);

namespace App\Asset;

use Symfony\Component\Asset\VersionStrategy\VersionStrategyInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Versions every `asset()` URL by its file's content: `assets/css/compiled.css?v=<8 hex>`,
 * the start of the file's xxh128. nginx serves `/assets` for 30 days as `immutable`, so the
 * URL has to change exactly when the file does; a global version string had to be bumped by
 * hand and was not (framework.yaml, `framework.assets.version_strategy`).
 *
 * A request only stats the file: the version is cached in `cache.asset_version` under the
 * path, mtime and size, and the file is hashed again only when one of them changes. Within a
 * request each path is resolved once; reset() drops that memo between requests.
 *
 * @see docs/architecture/03-development-guide.md "Asset URLs and caching"
 */
final class FileVersionStrategy implements VersionStrategyInterface, ResetInterface
{
    /** @var array<string, string> path as asked => its version ('' = none) */
    private array $versions = [];

    public function __construct(
        private readonly string $publicDir,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * The version of the file a path names under the public directory: the first 8 hex
     * characters of its content hash, or '' when there is no such readable file (or the
     * path climbs out with `..`), which leaves its URL unversioned.
     *
     * @param string $path the path given to asset(), e.g. `assets/css/compiled.css`; a query or fragment is ignored
     */
    public function getVersion(string $path): string
    {
        return $this->versions[$path] ??= $this->resolve($path);
    }

    /**
     * The path with its version appended as `v`: `?v=<hash>`, or `&v=<hash>` after an
     * existing query, placed before any `#fragment` so the server still receives it and an
     * SVG `<use>` fragment id stays intact; unchanged when getVersion() has none.
     */
    public function applyVersion(string $path): string
    {
        $version = $this->getVersion($path);
        if ($version === '') {
            return $path;
        }

        $hashAt = strpos($path, '#');
        $base = $hashAt === false ? $path : substr($path, 0, $hashAt);
        $fragment = $hashAt === false ? '' : substr($path, $hashAt);

        return $base . (str_contains($base, '?') ? '&' : '?') . 'v=' . $version . $fragment;
    }

    /** Forgets the versions resolved during the request that ends. */
    public function reset(): void
    {
        $this->versions = [];
    }

    private function resolve(string $path): string
    {
        $relative = ltrim((string) preg_replace('/[?#].*$/s', '', $path), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            return '';
        }
        $file = $this->publicDir . '/' . $relative;
        if (!is_file($file) || ($stat = stat($file)) === false) {
            return '';
        }

        $key = 'v' . hash('xxh128', $relative . '|' . $stat['mtime'] . '|' . $stat['size']);

        return $this->cache->get($key, static function (ItemInterface $item, bool &$save) use ($file): string {
            // Silenced: an unreadable file stays unversioned, as documented, instead of the
            // warning becoming an exception (and a 500) under the debug error handler.
            $hash = @hash_file('xxh128', $file);
            if ($hash === false) {
                $save = false;

                return '';
            }

            return substr($hash, 0, 8);
        });
    }
}
