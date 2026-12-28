<?php

declare(strict_types=1);

/**
 * Translation state file maintenance.
 *
 * Tracks SHA-256 hash of the EN value at the time each non-EN locale's
 * value was translated or last refreshed. Used to detect STALE translations:
 * EN was edited after the translation, but the translation no longer
 * reflects EN semantics. This is the case `composer check:translations`
 * (untranslated detector) cannot catch – the value differs from EN, just
 * the wrong differs.
 *
 * State file: translations/.translation-state.yaml
 * Layout mirrors the source YAMLs (domain → locale → nested keys → hex hash).
 *
 * Subcommands:
 *   bootstrap
 *       Walk every (locale, domain, key) where the target file has a value
 *       and the EN file has a baseline. Compute sha256(trim(EN_value)).
 *       Overwrite the state file. Idempotent. Run once after the audit /
 *       cleanup pass on existing translations is complete.
 *
 *   check-stale
 *       Compare stored hashes with current EN. Report stale keys grouped
 *       by locale + domain. Exit non-zero if any stale found.
 *       Options: --locale=<code> --domain=<name> --verbose --quiet
 *
 *   update --locale=<code> --domain=<name> --keys=<csv>
 *       Recompute sha256 for the named keys against current EN and write
 *       to state file. Called by /translate, /translate-ru, /translate-sync
 *       after a successful translation pass + gates.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

const LOCALES = ['cs', 'de', 'es', 'fr', 'it', 'pl', 'ru', 'tr'];
const DOMAINS = ['messages', 'emails', 'validators'];

const STATE_BASENAME = '.translation-state.yaml';

$translationsDir = dirname(__DIR__, 2) . '/translations';
$stateFile = $translationsDir . '/' . STATE_BASENAME;

// ============================================================
// Helpers

function flatten(array $data, string $prefix = ''): array
{
    $out = [];
    foreach ($data as $k => $v) {
        $nk = $prefix === '' ? (string) $k : "$prefix.$k";
        if (is_array($v)) {
            $out = array_merge($out, flatten($v, $nk));
        } else {
            $out[$nk] = $v;
        }
    }
    return $out;
}

function unflatten(array $flat): array
{
    $out = [];
    foreach ($flat as $k => $v) {
        $parts = explode('.', (string) $k);
        $ref = &$out;
        foreach ($parts as $i => $part) {
            if ($i === count($parts) - 1) {
                $ref[$part] = $v;
                break;
            }
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
        }
        unset($ref);
    }
    return $out;
}

function hashValue(?string $value): string
{
    return hash('sha256', trim((string) $value));
}

function loadFlat(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $parsed = Yaml::parseFile($path);
    return flatten(is_array($parsed) ? $parsed : []);
}

function writeStateFile(string $path, array $state): void
{
    $header = <<<YAML
# Translation state file. Auto-generated.
# DO NOT hand-edit - use:
#   composer translations:bootstrap-state    (full rebuild)
#   composer translations:update-state ...   (incremental, after a translate pass)
#
# Per (domain, locale, key): sha256(trim(EN value)) at time of translation.
# Read by: composer check:translations:fresh
# Layout mirrors the source YAMLs.
# RU-only keys (no EN counterpart) are intentionally absent.
#
# See docs/guides/05-translation-guidelines.md.

YAML;
    // Sort top-level (domain) and second-level (locale) for stable diffs.
    ksort($state);
    foreach ($state as &$byLocale) {
        if (is_array($byLocale)) {
            ksort($byLocale);
        }
    }
    unset($byLocale);

    $yaml = Yaml::dump($state, 12, 2);
    file_put_contents($path, $header . "\n" . $yaml);
}

function argValue(array $argv, string $opt): ?string
{
    for ($i = 1; $i < count($argv); $i++) {
        $a = $argv[$i];
        if (str_starts_with($a, "--$opt=")) {
            return substr($a, strlen("--$opt="));
        }
        if ($a === "--$opt" && isset($argv[$i + 1])) {
            return $argv[$i + 1];
        }
    }
    return null;
}

function hasFlag(array $argv, string $flag): bool
{
    return in_array("--$flag", $argv, true);
}

// ============================================================
// Subcommand: bootstrap

function cmdBootstrap(string $translationsDir, string $stateFile): int
{
    $enFlat = [];
    foreach (DOMAINS as $domain) {
        $enFlat[$domain] = loadFlat("$translationsDir/$domain.en.yaml");
    }

    $state = [];
    $count = 0;
    $skipped = 0;

    foreach (DOMAINS as $domain) {
        foreach (LOCALES as $locale) {
            $path = "$translationsDir/$domain.$locale.yaml";
            if (!is_file($path)) {
                continue;
            }
            $locFlat = loadFlat($path);
            $hashesFlat = [];
            foreach ($locFlat as $key => $_value) {
                $enValue = $enFlat[$domain][$key] ?? null;
                if ($enValue === null) {
                    // Locale-only key (RU-only ATOL/ISPmanager etc.) - no EN baseline.
                    $skipped++;
                    continue;
                }
                if (!is_string($enValue)) {
                    continue;
                }
                $hashesFlat[$key] = hashValue($enValue);
                $count++;
            }
            if ($hashesFlat !== []) {
                $state[$domain][$locale] = unflatten($hashesFlat);
            }
        }
    }

    writeStateFile($stateFile, $state);
    printf(
        "Bootstrap complete: %d hashes written, %d locale-only keys skipped (no EN baseline).\n",
        $count,
        $skipped
    );
    printf("State file: %s\n", $stateFile);
    return 0;
}

// ============================================================
// Subcommand: check-stale

function cmdCheckStale(string $translationsDir, string $stateFile, array $argv): int
{
    if (!is_file($stateFile)) {
        fwrite(STDERR, "State file not found: $stateFile\n");
        fwrite(STDERR, "Run: composer translations:bootstrap-state\n");
        return 2;
    }

    $onlyLocale = argValue($argv, 'locale');
    $onlyDomain = argValue($argv, 'domain');
    $verbose = hasFlag($argv, 'verbose');
    $quiet = hasFlag($argv, 'quiet');

    $rawState = Yaml::parseFile($stateFile);
    $state = is_array($rawState) ? $rawState : [];

    $enFlat = [];
    foreach (DOMAINS as $domain) {
        $enFlat[$domain] = loadFlat("$translationsDir/$domain.en.yaml");
    }

    $report = [];
    $totalStale = 0;

    foreach (DOMAINS as $domain) {
        if ($onlyDomain !== null && $domain !== $onlyDomain) {
            continue;
        }
        foreach (LOCALES as $locale) {
            if ($onlyLocale !== null && $locale !== $onlyLocale) {
                continue;
            }
            $stored = $state[$domain][$locale] ?? null;
            if (!is_array($stored)) {
                continue;
            }
            $storedFlat = flatten($stored);
            $stale = [];
            foreach ($storedFlat as $key => $storedHash) {
                $enValue = $enFlat[$domain][$key] ?? null;
                if ($enValue === null) {
                    // EN key was deleted; surfaces in check:translations as missing,
                    // not as stale-of-EN. Skip.
                    continue;
                }
                if (!is_string($enValue)) {
                    continue;
                }
                $currentHash = hashValue($enValue);
                if ($currentHash !== (string) $storedHash) {
                    $stale[] = $key;
                }
            }
            if ($stale !== []) {
                sort($stale);
                $report[$locale][$domain] = $stale;
                $totalStale += count($stale);
            }
        }
    }

    if ($quiet) {
        printf("translations: stale=%d\n", $totalStale);
        return $totalStale > 0 ? 1 : 0;
    }

    if ($totalStale === 0) {
        echo "All translations fresh against current EN.\n";
        echo "State: $stateFile\n";
        return 0;
    }

    echo "# Stale translations\n\n";
    echo "Comparing current EN values to stored hashes in `.translation-state.yaml`.\n";
    echo "A key is stale when EN was edited after the translation was last refreshed.\n\n";
    echo "## Summary\n\n";
    echo "| Locale | Domain | Stale keys |\n";
    echo "|---|---|---:|\n";
    ksort($report);
    foreach ($report as $locale => $byDomain) {
        ksort($byDomain);
        foreach ($byDomain as $domain => $keys) {
            printf("| `%s` | %s | %d |\n", $locale, $domain, count($keys));
        }
    }

    if ($verbose) {
        echo "\n## Detail\n\n";
        foreach ($report as $locale => $byDomain) {
            foreach ($byDomain as $domain => $keys) {
                printf("### `%s` - %s (%d stale)\n\n", $locale, $domain, count($keys));
                foreach ($keys as $k) {
                    echo "- $k\n";
                }
                echo "\n";
            }
        }
    }

    echo "\n---\n\n";
    printf(
        "Total stale: %d. Run /translate-sync to refresh, or /translate <locale> <keys>.\n",
        $totalStale
    );
    return 1;
}

// ============================================================
// Subcommand: update

function cmdUpdate(string $translationsDir, string $stateFile, array $argv): int
{
    $locale = argValue($argv, 'locale');
    $domain = argValue($argv, 'domain');
    $keysCsv = argValue($argv, 'keys');

    if ($locale === null || $domain === null || $keysCsv === null) {
        fwrite(
            STDERR,
            "Usage: state.php update --locale=<code> --domain=<name> --keys=<key1,key2,...>\n"
        );
        return 2;
    }
    if (!in_array($locale, LOCALES, true)) {
        fwrite(STDERR, "Unknown locale: $locale (allowed: " . implode(',', LOCALES) . ")\n");
        return 2;
    }
    if (!in_array($domain, DOMAINS, true)) {
        fwrite(STDERR, "Unknown domain: $domain (allowed: " . implode(',', DOMAINS) . ")\n");
        return 2;
    }

    $keys = array_filter(array_map('trim', explode(',', $keysCsv)));
    if ($keys === []) {
        fwrite(STDERR, "No keys provided.\n");
        return 2;
    }

    $enFlat = loadFlat("$translationsDir/$domain.en.yaml");

    $state = [];
    if (is_file($stateFile)) {
        $parsed = Yaml::parseFile($stateFile);
        if (is_array($parsed)) {
            $state = $parsed;
        }
    }

    $localeFlat = isset($state[$domain][$locale]) && is_array($state[$domain][$locale])
        ? flatten($state[$domain][$locale])
        : [];

    $updated = 0;
    $skipped = [];
    foreach ($keys as $key) {
        $enValue = $enFlat[$key] ?? null;
        if (!is_string($enValue)) {
            $skipped[] = $key;
            continue;
        }
        $localeFlat[$key] = hashValue($enValue);
        $updated++;
    }

    if ($localeFlat !== []) {
        $state[$domain][$locale] = unflatten($localeFlat);
    }
    writeStateFile($stateFile, $state);

    printf("Updated %d hashes for %s/%s.\n", $updated, $domain, $locale);
    if ($skipped !== []) {
        printf(
            "Skipped %d keys (no EN counterpart): %s\n",
            count($skipped),
            implode(', ', $skipped)
        );
    }
    return 0;
}

// ============================================================
// Main

$subcommand = $argv[1] ?? null;

$exit = match ($subcommand) {
    'bootstrap' => cmdBootstrap($translationsDir, $stateFile),
    'check-stale' => cmdCheckStale($translationsDir, $stateFile, $argv),
    'update' => cmdUpdate($translationsDir, $stateFile, $argv),
    default => (function () use ($subcommand): int {
        $sub = $subcommand ?? '(none)';
        fwrite(
            STDERR,
            "Unknown subcommand: $sub\nUsage: state.php {bootstrap|check-stale|update} [options]\n"
        );
        return 2;
    })(),
};

exit($exit);
