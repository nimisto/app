<?php

declare(strict_types=1);

/**
 * Typography gate: en dash only (U+2013), never em dash (U+2014).
 *
 * The rule applies to every file: translations, templates, JS strings, Markdown,
 * code comments. Prefer no dash at all where the sentence reads naturally without.
 *
 * Scope: every file git tracks in this repository, and in the neighbouring
 * repositories of the project when they are checked out next to it. One that is
 * absent is reported as skipped and does not fail the run.
 *
 * Method: `git ls-files` per repository, so untracked scratch files, vendor/,
 * node_modules/ and var/ are never read. Binary files are skipped by extension
 * and by a NUL sniff, because the byte sequence of an em dash occurs by chance
 * inside PNGs (public/assets/images/og-for-hosting-providers-ru.png matches).
 *
 * This file deliberately never contains the character it forbids: the needle
 * is built from its codepoint, so the gate does not have to exempt itself.
 *
 * Usage:
 *   php tools/typography/check-en-dash.php             # all repos, full report
 *   php tools/typography/check-en-dash.php --quiet     # summary only
 *   php tools/typography/check-en-dash.php --repo=app  # one repo
 *   php tools/typography/check-en-dash.php --require-all-repos
 *
 * `--require-all-repos` turns an absent repository from a skip into a failure. Without
 * it the concluding line says PARTIAL and names what was not read. It is ignored with
 * `--repo=`.
 *
 * Exit code: 0 = clean, 1 = em dashes found outside the declared exemptions,
 * 2 = the scan could not be trusted (no repo enumerated, or --require-all-repos
 * with one missing).
 */

/** The forbidden character, by codepoint, so this file stays clean itself. */
const EM_DASH = "\u{2014}";

/** The replacement, for the hint printed with each finding. */
const EN_DASH = "\u{2013}";

/**
 * Repositories to scan, in report order: display name => path relative to the
 * directory above this repository.
 */
const REPOS = [
    'workspace' => '',
    'app' => 'app',
    'docs' => 'docs',
    'infrastructure' => 'infrastructure',
    'cli' => 'cli',
];

/**
 * Paths exempt from the rule, each with the reason it is exempt.
 *
 * A pattern is an `fnmatch` glob over the display path (`<repo>/<path>`), so
 * `app/README.md` and `docs/*` are both expressible. Keep every
 * entry justified - this is the list a reviewer reads to decide whether the
 * gate still means anything. Two honest options when the gate fails: fix the
 * text, or add an entry here saying why the character belongs.
 */
const EXEMPT = [
];

/**
 * Literal strings whose em dash is correct, each with the reason.
 *
 * Checked against the whole matched line, so a line containing one of these
 * is allowed. Use this - not a path exemption - when a single value inside an
 * otherwise-enforced file legitimately carries the character.
 */
const ALLOWED_LINES = [
    'Новая Гвинея' =>
        'the canonical Russian spelling of Papua New Guinea puts U+2014 between the parts of the compound proper noun.',
];

/** Extensions never read as text. */
const BINARY_EXTENSIONS = [
    'png', 'jpg', 'jpeg', 'gif', 'ico', 'webp', 'avif', 'bmp', 'tiff',
    'woff', 'woff2', 'ttf', 'otf', 'eot',
    'pdf', 'docx', 'xlsx', 'zip', 'gz', 'tgz', 'bz2', 'xz', 'phar',
    'mo', 'so', 'dylib', 'dll', 'exe', 'wasm',
    'mp3', 'mp4', 'webm', 'ogg', 'wav',
];

$options = getopt('', ['verbose', 'quiet', 'repo:', 'require-all-repos']);
$verbose = isset($options['verbose']);
$quiet = isset($options['quiet']);
$onlyRepo = $options['repo'] ?? null;
$requireAllRepos = isset($options['require-all-repos']) && $onlyRepo === null;

$appRoot = dirname(__DIR__, 2);
$workspaceRoot = dirname($appRoot);

/**
 * Exemptions a neighbouring repository declares for itself in `.en-dash-exempt` at its
 * root, one `<glob> # <reason>` per line, the glob relative to that repository.
 *
 * @return array<string, string> glob over the display path => reason
 */
function declaredExemptions(): array
{
    global $workspaceRoot;

    $found = [];
    foreach (REPOS as $name => $subPath) {
        $file = rtrim($workspaceRoot . '/' . $subPath, '/') . '/.en-dash-exempt';
        if ($name === 'app' || !is_file($file)) {
            continue;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$glob, $reason] = array_map('trim', explode('#', $line, 2)) + [1 => ''];
            if ($glob !== '' && $reason !== '') {
                $found[$name . '/' . $glob] = $reason;
            }
        }
    }

    return $found;
}

/** Whether a display path is exempt, and by which reason. */
function exemptReason(string $displayPath): ?string
{
    static $exempt = null;
    $exempt ??= EXEMPT + declaredExemptions();
    foreach ($exempt as $pattern => $reason) {
        // fnmatch without FNM_PATHNAME: `*` spans directory separators, so
        // `docs/archive/*` covers the whole subtree.
        if (fnmatch($pattern, $displayPath)) {
            return $reason;
        }
    }

    return null;
}

/** Whether a matched line is allowed wholesale, and by which reason. */
function allowedLineReason(string $line): ?string
{
    foreach (ALLOWED_LINES as $needle => $reason) {
        if (str_contains($line, $needle)) {
            return $reason;
        }
    }

    return null;
}

/** Whether a path should be read as text at all. */
function looksBinary(string $absolute, string $relative): bool
{
    $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
    if (in_array($extension, BINARY_EXTENSIONS, true)) {
        return true;
    }

    $handle = @fopen($absolute, 'rb');
    if ($handle === false) {
        return true;
    }
    $head = (string) fread($handle, 8000);
    fclose($handle);

    return str_contains($head, "\0");
}

/** Byte offset of the em dash within a line, as a 1-based character column. */
function column(string $line, int $byteOffset): int
{
    return mb_strlen(substr($line, 0, $byteOffset)) + 1;
}

$findings = [];
$exemptFiles = [];
$allowedLines = 0;
$scanned = 0;
$skippedRepos = [];
$scannedRepos = [];

foreach (REPOS as $repo => $subPath) {
    if ($onlyRepo !== null && $repo !== $onlyRepo) {
        continue;
    }

    // The app repo is located from this script, not rebuilt from the workspace
    // root: the dev container bind-mounts it as `nimisto`, not `app`, so the
    // reconstructed path pointed at nothing and the gate aborted instead of
    // running. Every other repo is still a sibling of the workspace root.
    $root = match (true) {
        $repo === 'app' => $appRoot,
        $subPath === '' => $workspaceRoot,
        default => $workspaceRoot . '/' . $subPath,
    };

    // The repo this script lives in is never optional. A checkout that cannot
    // be enumerated must fail loudly rather than let the gate pass on zero
    // files - a silently empty scan is how a gate stops meaning anything.
    $required = $repo === 'app';

    if (!is_dir($root . '/.git')) {
        if ($required) {
            fwrite(STDERR, "error: no git repository at {$root} - cannot enumerate the files to check.\n");
            exit(2);
        }
        $skippedRepos[] = $repo;
        continue;
    }

    $command = 'git -C ' . escapeshellarg($root) . ' ls-files -z 2>/dev/null';
    $listing = shell_exec($command);
    if (!is_string($listing) || $listing === '') {
        if ($required) {
            fwrite(STDERR, "error: `git ls-files` returned nothing for {$root}.\n");
            exit(2);
        }
        $skippedRepos[] = $repo;
        continue;
    }

    $scannedRepos[] = $repo;

    foreach (explode("\0", rtrim($listing, "\0")) as $relative) {
        if ($relative === '') {
            continue;
        }

        $absolute = $root . '/' . $relative;
        if (!is_file($absolute)) {
            continue; // deleted from the working tree but still in the index
        }

        $display = $repo . '/' . $relative;

        if (looksBinary($absolute, $relative)) {
            continue;
        }

        $contents = (string) file_get_contents($absolute);
        ++$scanned;
        if (!str_contains($contents, EM_DASH)) {
            continue;
        }

        $reason = exemptReason($display);
        if ($reason !== null) {
            $exemptFiles[$display] = $reason;
            continue;
        }

        foreach (explode("\n", $contents) as $index => $line) {
            $offset = 0;
            while (($at = strpos($line, EM_DASH, $offset)) !== false) {
                $offset = $at + strlen(EM_DASH);
                if (allowedLineReason($line) !== null) {
                    ++$allowedLines;
                    continue;
                }
                $findings[] = [
                    'path' => $display,
                    'line' => $index + 1,
                    'column' => column($line, $at),
                    'text' => trim($line),
                ];
            }
        }
    }
}

if (!$quiet) {
    echo "# En-dash typography check\n\n";
    echo 'No file may contain an em dash (U+2014). Use an en dash (' . EN_DASH
        . ") with spaces,\nor rephrase without a dash. Rule: CONTRIBUTING.md.\n\n";
    echo 'Repos scanned: ' . (implode(', ', $scannedRepos) ?: 'none');
    if ($skippedRepos !== []) {
        echo ' | not present (skipped): ' . implode(', ', $skippedRepos);
    }
    echo "\n";
    echo 'Files read: ' . $scanned . ' | exempt files: ' . count($exemptFiles)
        . ' | allowed lines: ' . $allowedLines
        . ' | violations: ' . count($findings) . "\n\n";
}

if ($requireAllRepos && $skippedRepos !== []) {
    fwrite(STDERR, 'error: --require-all-repos was given, but these repositories were not found: '
        . implode(', ', $skippedRepos) . ".\n"
        . "Run this on the host from the workspace root, where all five are present.\n");

    exit(2);
}

if ($findings === []) {
    if (!$quiet) {
        if ($skippedRepos !== []) {
            // Never a bare OK after a partial scan. The scope line above is easy
            // to read past; the verdict line is not, and a green covering 1 of 5
            // repositories had been read as a green for the whole workspace.
            echo 'OK (PARTIAL) - no em dashes in ' . implode(', ', $scannedRepos)
                . '; NOT checked: ' . implode(', ', $skippedRepos) . ".\n";
        } else {
            echo "OK - no em dashes outside the declared exemptions.\n";
        }
    }

    exit(0);
}

$byFile = [];
foreach ($findings as $finding) {
    $byFile[$finding['path']][] = $finding;
}

foreach ($byFile as $path => $items) {
    echo '## ' . $path . ' (' . count($items) . ")\n\n";
    foreach ($items as $item) {
        echo '- ' . $path . ':' . $item['line'] . ':' . $item['column'] . "\n";
        if ($verbose) {
            echo '      ' . mb_substr($item['text'], 0, 160) . "\n";
        }
    }
    echo "\n";
}

echo 'Total: ' . count($findings) . ' em dash(es) in ' . count($byFile) . " file(s).\n";
echo 'Fix: replace with an en dash (' . EN_DASH . ") or rephrase without a dash.\n";
echo "If an occurrence is correct, add it to EXEMPT or ALLOWED_LINES with a reason.\n";

exit(1);
