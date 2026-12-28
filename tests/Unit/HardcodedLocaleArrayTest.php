<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Detects hardcoded locale arrays in PHP / Twig – patterns like
 * ['en', 'ru', 'de', ...] that should instead flow through
 * SettingsService::getEnabledLanguages() / enabled_languages().
 *
 * An administrator chooses the enabled languages, so a hardcoded list offers
 * a disabled language or hides an enabled one.
 *
 * The test uses an allow-list of files where hardcoded locale arrays
 * are legitimate (the master ALL_LOCALES list, routing, test fixtures).
 * Any new match outside the allow-list fails the build.
 */
class HardcodedLocaleArrayTest extends TestCase
{
    /**
     * Files allowed to contain hardcoded locale arrays.
     * Each entry justifies *why* the hardcode is acceptable there.
     */
    private const ALLOW_LIST = [
        // Master lists – these DEFINE what "all locales" means.
        'src/Controller/Admin/SystemSettingsController.php' => 'ALL_LANGUAGES constant is the master list – admin picks from it',

        // Test code with mock fixtures.
        'tests/Unit/Service/SettingsServiceTest.php' => 'Unit test mocks and fixtures',
        'tests/Unit/Service/ProfileServiceTest.php' => 'Unit test mocks',
        'tests/Functional/Infrastructure/ConfigurationValidationTest.php' => 'Test fixtures',
        'tests/Unit/HardcodedLocaleArrayTest.php' => 'Self – allow-list references locale codes',
    ];

    private const SCAN_DIRS = ['src', 'templates', 'config'];

    /**
     * Patterns that signal a hardcoded locale list. All variants detect two or
     * more known locale codes adjacent to each other, with various syntaxes:
     *  - PHP: `['en', 'ru', 'de', ...]`, `'en', 'ru', ...`
     *  - Twig: `['en', 'ru', ...]`, `in ['ru', 'tr']`
     */
    private const PATTERN = '#["\'](en|ru|de|es|tr|cs|pl|fr|it)["\']\s*,\s*["\'](en|ru|de|es|tr|cs|pl|fr|it)["\']#';

    public function testNoNewHardcodedLocaleArrays(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $offenders = [];

        foreach (self::SCAN_DIRS as $dir) {
            $abs = $projectDir . '/' . $dir;
            if (!is_dir($abs)) {
                continue;
            }
            $iter = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS)
            );
            /** @var \SplFileInfo $file */
            foreach ($iter as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $ext = $file->getExtension();
                if (!in_array($ext, ['php', 'twig'], true)) {
                    continue;
                }
                $relative = str_replace($projectDir . '/', '', $file->getPathname());
                if (isset(self::ALLOW_LIST[$relative])) {
                    continue;
                }

                $lines = file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [];
                foreach ($lines as $lineNumber => $line) {
                    if (preg_match(self::PATTERN, $line)) {
                        $offenders[] = sprintf(
                            '%s:%d – %s',
                            $relative,
                            $lineNumber + 1,
                            trim($line)
                        );
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Hardcoded locale arrays detected. Convert to SettingsService::getEnabledLanguages() / enabled_languages(), or add to ALLOW_LIST with a justification.\n\n"
                . implode("\n", $offenders)
        );
    }

    public function testAllowListFilesExist(): void
    {
        $projectDir = dirname(__DIR__, 2);
        foreach (array_keys(self::ALLOW_LIST) as $relative) {
            $this->assertFileExists(
                $projectDir . '/' . $relative,
                "Allow-list references non-existent file: {$relative}. Remove from ALLOW_LIST or restore the file."
            );
        }
    }
}
