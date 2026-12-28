<?php

declare(strict_types=1);

namespace App\Tests\Unit\Asset;

use App\Asset\FileVersionStrategy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * asset() URLs versioned by file content: a stable short hash per content, a new one
 * when the file changes, a stat-keyed cache that spares the hash while the file stays
 * as it was, and no version for what is not a readable public file.
 */
final class FileVersionStrategyTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/asset-version-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/assets/css', 0o777, true);
        file_put_contents($this->dir . '/assets/css/app.css', 'body { color: red; }');
        file_put_contents($this->dir . '/secret.txt', 'outside');
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/assets/css/app.css');
        @unlink($this->dir . '/secret.txt');
        @rmdir($this->dir . '/assets/css');
        @rmdir($this->dir . '/assets');
        @rmdir($this->dir);
    }

    public function testTheVersionIsTheStartOfTheContentHash(): void
    {
        $strategy = new FileVersionStrategy($this->dir, new ArrayAdapter());
        $version = substr(hash('xxh128', 'body { color: red; }'), 0, 8);

        self::assertSame($version, $strategy->getVersion('assets/css/app.css'));
        self::assertSame('assets/css/app.css?v=' . $version, $strategy->applyVersion('assets/css/app.css'));
        self::assertSame('/assets/css/app.css?v=' . $version, $strategy->applyVersion('/assets/css/app.css'), 'a leading slash names the same file');
        self::assertSame('assets/css/app.css?media=print&v=' . $version, $strategy->applyVersion('assets/css/app.css?media=print'), 'an existing query keeps its place');
    }

    /** The version goes before a fragment: the server receives it and an SVG `<use>` id stays whole. */
    public function testTheVersionIsPlacedBeforeAFragment(): void
    {
        $strategy = new FileVersionStrategy($this->dir, new ArrayAdapter());
        $version = substr(hash('xxh128', 'body { color: red; }'), 0, 8);

        self::assertSame('assets/css/app.css?v=' . $version . '#mark', $strategy->applyVersion('assets/css/app.css#mark'));
        self::assertSame('assets/css/app.css?media=print&v=' . $version . '#mark', $strategy->applyVersion('assets/css/app.css?media=print#mark'));
    }

    /** A file that cannot be read stays unversioned instead of raising under the debug error handler. */
    public function testAnUnreadableFileStaysUnversioned(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads any file, so the unreadable case cannot be built');
        }
        chmod($this->dir . '/assets/css/app.css', 0o000);
        try {
            $strategy = new FileVersionStrategy($this->dir, new ArrayAdapter());
            self::assertSame('assets/css/app.css', $strategy->applyVersion('assets/css/app.css'));
        } finally {
            chmod($this->dir . '/assets/css/app.css', 0o644);
        }
    }

    public function testAChangedFileGetsANewVersionInTheNextRequest(): void
    {
        $strategy = new FileVersionStrategy($this->dir, new ArrayAdapter());
        $before = $strategy->getVersion('assets/css/app.css');
        file_put_contents($this->dir . '/assets/css/app.css', 'body { color: blue; margin: 0; }');

        self::assertSame($before, $strategy->getVersion('assets/css/app.css'), 'one version per path within a request');
        $strategy->reset();
        self::assertSame(substr(hash('xxh128', 'body { color: blue; margin: 0; }'), 0, 8), $strategy->getVersion('assets/css/app.css'));
    }

    public function testAnUnchangedStatIsServedFromTheCacheWithoutHashing(): void
    {
        $cache = new ArrayAdapter();
        $file = $this->dir . '/assets/css/app.css';
        $version = (new FileVersionStrategy($this->dir, $cache))->getVersion('assets/css/app.css');

        // Same size, same mtime, other bytes: only a re-hash could notice, and none happens.
        $mtime = (int) filemtime($file);
        file_put_contents($file, 'body { color: tan; }');
        touch($file, $mtime);
        clearstatcache();
        self::assertSame($version, (new FileVersionStrategy($this->dir, $cache))->getVersion('assets/css/app.css'));

        // A new mtime is a new key: hashed again.
        touch($file, $mtime + 60);
        clearstatcache();
        self::assertSame(substr(hash('xxh128', 'body { color: tan; }'), 0, 8), (new FileVersionStrategy($this->dir, $cache))->getVersion('assets/css/app.css'));
    }

    public function testWhatIsNotAPublicFileStaysUnversioned(): void
    {
        $strategy = new FileVersionStrategy($this->dir . '/assets', new ArrayAdapter());

        self::assertSame('', $strategy->getVersion('css/missing.css'));
        self::assertSame('css/missing.css', $strategy->applyVersion('css/missing.css'));
        self::assertSame('css', $strategy->applyVersion('css'), 'a directory');
        self::assertSame('../secret.txt', $strategy->applyVersion('../secret.txt'), 'never above the public directory');
        self::assertSame('', $strategy->getVersion(''));
    }
}
