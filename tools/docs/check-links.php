<?php

declare(strict_types=1);

/**
 * Dead-link gate for the documentation cross-reference graph.
 *
 * What it verifies, per Markdown file in every repository present:
 *   - every git-tracked Markdown file, with no file-level exemptions
 *   - inline links `[text](target)` and reference definitions `[id]: target`
 *   - a relative target resolves to a file that exists
 *   - a `#fragment` resolves to a heading in the target file (or in the same
 *     file, for a bare `#anchor`), using GitHub's slug rules
 *
 * What it deliberately does not verify:
 *   - external URLs (http/https/mailto/tel). CI has no network egress and a
 *     third-party 404 is not our drift; link-rot there is a periodic-audit
 *     question, not a build gate.
 *   - links whose target resolves into a sibling repository that is not
 *     checked out. They are reported as "unresolved (repo absent)" and do not
 *     fail, the same convention tools/docs/gen-*.php --check uses: the app-only
 *     CI checkout gates what it can see, a local run gates the whole graph.
 *
 * Usage:
 *   php tools/docs/check-links.php                # all repos, full report
 *   php tools/docs/check-links.php --quiet        # summary only
 *   php tools/docs/check-links.php --no-anchors   # file existence only
 *   php tools/docs/check-links.php --require-all-repos
 *
 * `--require-all-repos` turns an absent repository from a skip into a failure. Without
 * it the concluding line says PARTIAL and names what was not read.
 *
 * Exit code: 0 = every relative link resolves, 1 = dead links found,
 * 2 = the scan could not be trusted (nothing enumerated, or
 * --require-all-repos with a repository missing).
 */

/** Repositories to scan: display name => path relative to the directory above this repository. */
const REPOS = [
    'workspace' => '',
    'app' => 'app',
    'docs' => 'docs',
    'infrastructure' => 'infrastructure',
    'cli' => 'cli',
];

/**
 * Individual links that are correct despite not resolving here, keyed
 * `<display path>:<target>`, each with the reason.
 *
 * Prefer this over exempting a whole file: it keeps every other link in that
 * file checked.
 */
const EXEMPT_LINKS = [
    'cli/contrib/certbot/README.md:LICENSE' => 'this README ships as the root README of the standalone public repo (public/certbot-dns-nimisto, and PyPI), where scripts/sync-public.sh preserves a sibling LICENSE; the link is relative to the published layout, not to cli/contrib/certbot/',
    'cli/contrib/octodns/README.md:LICENSE' => 'as above, for public/octodns-nimisto',
];

/**
 * Files whose relative links resolve in the tree they are written for, not in
 * this one, each with the reason.
 *
 * Use this only for a document that is authored to live somewhere else. A file
 * that merely has many dead links belongs in EXEMPT_LINKS, entry by entry, so
 * each one is justified separately.
 */
const EXEMPT_FILES = [
    'cli/contrib/dnscontrol/nimisto.md' => 'written for the DNSControl documentation tree, where its links to ../language-reference/... resolve. Rewriting them as absolute URLs would deviate from the convention every neighbouring provider page follows, which is the first thing an upstream reviewer would ask to change back.',
];

/** Link targets never resolved as paths. */
const EXTERNAL_SCHEMES = ['http:', 'https:', 'mailto:', 'tel:', 'ftp:', 'data:'];

$options = getopt('', ['quiet', 'no-anchors', 'require-all-repos']);
$requireAllRepos = isset($options['require-all-repos']);
$quiet = isset($options['quiet']);
$checkAnchors = !isset($options['no-anchors']);

$appRoot = dirname(__DIR__, 2);
$workspaceRoot = dirname($appRoot);

/**
 * GitHub's heading-to-anchor slug: lowercase, drop anything that is not a word
 * character, hyphen or space, then spaces to hyphens.
 */
function slug(string $heading): string
{
    $text = trim($heading);
    // Strip inline markdown that does not survive into the anchor.
    $text = preg_replace('/`([^`]*)`/u', '$1', $text) ?? $text;
    $text = preg_replace('/\*\*?([^*]*)\*\*?/u', '$1', $text) ?? $text;
    $text = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? $text;
    $text = mb_strtolower($text);
    $text = preg_replace('/[^\p{L}\p{N} _\-]/u', '', $text) ?? $text;

    return str_replace(' ', '-', trim($text));
}

/**
 * Anchors a Markdown file offers: one per ATX heading.
 *
 * @return list<string>
 */
function anchorsOf(string $path): array
{
    $anchors = [];
    foreach (explode("\n", (string) file_get_contents($path)) as $line) {
        if (preg_match('/^#{1,6}\s+(.*)$/u', rtrim($line), $m) === 1) {
            $anchors[] = slug($m[1]);
        }
        // Explicit HTML anchors, e.g. <a id="foo"></a> / <a name="foo">.
        if (preg_match_all('/<a\s+(?:id|name)="([^"]+)"/iu', $line, $all) > 0) {
            foreach ($all[1] as $explicit) {
                $anchors[] = mb_strtolower($explicit);
            }
        }
    }

    return $anchors;
}

/**
 * Link targets in a Markdown file, as `target => first line number`.
 *
 * @return array<string, int>
 */
function linksOf(string $path): array
{
    $found = [];
    $lines = explode("\n", (string) file_get_contents($path));
    $inFence = false;

    foreach ($lines as $index => $line) {
        if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
            $inFence = !$inFence;
            continue;
        }
        if ($inFence) {
            continue;
        }

        // Strip inline code spans first. Regexes quoted in prose look exactly
        // like links - `[a-z0-9-]{0,61}[a-z0-9])?\.` produced four false
        // positives before this - and code is never a cross-reference.
        $line = preg_replace('/`[^`]*`/u', '', $line) ?? $line;

        // Inline links: [text](target) - target up to the first space (a title
        // may follow) and not starting with `<` (autolinks are external).
        if (preg_match_all('/\[[^\]]*\]\(\s*([^)\s]+)(?:\s+"[^"]*")?\s*\)/u', $line, $all) > 0) {
            foreach ($all[1] as $target) {
                $found[$target] ??= $index + 1;
            }
        }

        // Reference definitions: [id]: target
        if (preg_match('/^\s*\[[^\]]+\]:\s*(\S+)/u', $line, $m) === 1) {
            $found[$m[1]] ??= $index + 1;
        }
    }

    return $found;
}

/** Whether a target is an external URL or otherwise not a path. */
function isExternal(string $target): bool
{
    foreach (EXTERNAL_SCHEMES as $scheme) {
        if (str_starts_with(strtolower($target), $scheme)) {
            return true;
        }
    }

    return str_starts_with($target, '//');
}

/** Collapse `a/b/../c` to `a/c` without touching the filesystem. */
function normalisePath(string $path): string
{
    $out = [];
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            array_pop($out);
            continue;
        }
        $out[] = $segment;
    }

    return implode('/', $out);
}

$dead = [];
$unresolved = [];
$checkedLinks = 0;
$checkedFiles = 0;
$externalSkipped = 0;
$placeholderSkipped = 0;
$exemptLinks = 0;
$scannedRepos = [];
$skippedRepos = [];

/** @var array<string, list<string>> $anchorCache */
$anchorCache = [];

foreach (REPOS as $repo => $subPath) {
    // The app repo is located from this script, not rebuilt from the workspace
    // root: the dev container bind-mounts it as `nimisto`, not `app`, so the
    // reconstructed path pointed at nothing and the gate aborted instead of
    // running. Every other repo is still a sibling of the workspace root.
    $root = match (true) {
        $repo === 'app' => $appRoot,
        $subPath === '' => $workspaceRoot,
        default => $workspaceRoot . '/' . $subPath,
    };
    $required = $repo === 'app';

    if (!is_dir($root . '/.git')) {
        if ($required) {
            fwrite(STDERR, "error: no git repository at {$root} - cannot enumerate the files to check.\n");
            exit(2);
        }
        $skippedRepos[] = $repo;
        continue;
    }

    $listing = shell_exec('git -C ' . escapeshellarg($root) . ' ls-files -z "*.md" 2>/dev/null');
    if (!is_string($listing)) {
        // `.git` exists but the listing failed - almost always because `git`
        // itself is missing from the image. Treating the REQUIRED repo as
        // merely "skipped" here is how this gate reported `Repos scanned: none`
        // followed by OK in CI for weeks: the $required guard above only covers
        // a missing `.git`, not a missing git binary.
        if ($required) {
            fwrite(STDERR, "error: `git ls-files` failed in {$root} - is git installed?\n");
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
            continue;
        }

        $display = $repo . '/' . $relative;
        ++$checkedFiles;

        foreach (linksOf($absolute) as $target => $line) {
            if (isExternal($target)) {
                ++$externalSkipped;
                continue;
            }

            // Template placeholders a translator or generator fills in, e.g.
            // the `({link})` in the legal-translation boilerplate.
            if (str_contains($target, '{') || str_contains($target, '}')) {
                ++$placeholderSkipped;
                continue;
            }

            if (isset(EXEMPT_FILES[$display])) {
                ++$exemptLinks;
                continue;
            }

            if (isset(EXEMPT_LINKS[$display . ':' . $target])) {
                ++$exemptLinks;
                continue;
            }

            ++$checkedLinks;

            [$pathPart, $fragment] = array_pad(explode('#', $target, 2), 2, null);

            // A bare `#anchor` points into the same file.
            if ($pathPart === '' || $pathPart === null) {
                if (!$checkAnchors || $fragment === null || $fragment === '') {
                    continue;
                }
                $anchorCache[$absolute] ??= anchorsOf($absolute);
                if (!in_array(mb_strtolower(rawurldecode($fragment)), $anchorCache[$absolute], true)) {
                    $dead[] = ['file' => $display, 'line' => $line, 'target' => $target, 'why' => 'no such heading in this file'];
                }
                continue;
            }

            // Resolve against the file's directory, as a Markdown viewer does.
            $baseDir = dirname($relative) === '.' ? '' : dirname($relative);
            $joined = ($baseDir === '' ? '' : $baseDir . '/') . $pathPart;
            $normalised = normalisePath($joined);

            // Did it walk out of this repository?
            $escapes = str_starts_with($normalised, '../') || $normalised === '..';
            $upCount = 0;
            foreach (explode('/', $joined) as $segment) {
                if ($segment === '..') {
                    ++$upCount;
                }
            }
            $depth = $baseDir === '' ? 0 : count(explode('/', $baseDir));

            if ($upCount > $depth || $escapes) {
                // Target lives in a sibling repo (or the workspace root).
                $fromWorkspace = normalisePath(($subPath === '' ? '' : $subPath . '/') . $joined);
                $candidate = $workspaceRoot . '/' . $fromWorkspace;
                if (is_file($candidate) || is_dir($candidate)) {
                    continue;
                }
                $siblingRepo = explode('/', $fromWorkspace)[0];
                if (!is_dir($workspaceRoot . '/' . $siblingRepo . '/.git')) {
                    $unresolved[] = ['file' => $display, 'line' => $line, 'target' => $target, 'why' => "repo '{$siblingRepo}' not checked out"];
                    continue;
                }
                $dead[] = ['file' => $display, 'line' => $line, 'target' => $target, 'why' => 'no such file'];
                continue;
            }

            $candidate = $root . '/' . $normalised;
            if (!is_file($candidate)) {
                if (is_dir($candidate)) {
                    continue;
                }
                $dead[] = ['file' => $display, 'line' => $line, 'target' => $target, 'why' => 'no such file'];
                continue;
            }

            if (!$checkAnchors || $fragment === null || $fragment === '' || !str_ends_with($candidate, '.md')) {
                continue;
            }

            $anchorCache[$candidate] ??= anchorsOf($candidate);
            if (!in_array(mb_strtolower(rawurldecode($fragment)), $anchorCache[$candidate], true)) {
                $dead[] = ['file' => $display, 'line' => $line, 'target' => $target, 'why' => 'file exists, no such heading'];
            }
        }
    }
}

if (!$quiet) {
    echo "# Documentation dead-link check\n\n";
    echo "Every relative link in a Markdown file must resolve to a file that exists,\n";
    echo "and every #fragment to a heading in it. External URLs are not checked.\n";
    echo "See CONTRIBUTING.md -> Documentation.\n\n";
    echo 'Repos scanned: ' . (implode(', ', $scannedRepos) ?: 'none');
    if ($skippedRepos !== []) {
        echo ' | not present (skipped): ' . implode(', ', $skippedRepos);
    }
    echo "\n";
    echo 'Markdown files: ' . $checkedFiles
        . ' | relative links checked: ' . $checkedLinks
        . ' | external skipped: ' . $externalSkipped . "\n";
    echo 'Placeholders skipped: ' . $placeholderSkipped
        . ' | links exempt by reason: ' . $exemptLinks . "\n";
    echo 'Unresolved (repo absent): ' . count($unresolved)
        . ' | dead: ' . count($dead) . "\n\n";
}

if ($requireAllRepos && $skippedRepos !== []) {
    fwrite(STDERR, 'error: --require-all-repos was given, but these repositories were not found: '
        . implode(', ', $skippedRepos) . ".\n"
        . "Run it where all of them are checked out side by side.\n");

    exit(2);
}

if ($dead === []) {
    if (!$quiet) {
        if ($scannedRepos === []) {
            echo "NOT VERIFIED - no repository was scanned, so no link was checked.\n";
            exit(2);
        }
        if ($skippedRepos !== []) {
            // Same reason as the sibling typography gate: the scope line above is
            // easy to read past, the verdict line is not. `Unresolved (repo
            // absent)` is already counted, but it took a bare OK with it.
            echo 'OK (PARTIAL) - every relative link resolves in '
                . implode(', ', $scannedRepos)
                . '; NOT checked: ' . implode(', ', $skippedRepos) . ".\n";
        } else {
            echo "OK - every relative link resolves.\n";
        }
    }

    exit(0);
}

$byFile = [];
foreach ($dead as $item) {
    $byFile[$item['file']][] = $item;
}

foreach ($byFile as $file => $items) {
    echo '## ' . $file . ' (' . count($items) . ")\n\n";
    foreach ($items as $item) {
        echo '- ' . $file . ':' . $item['line'] . ' -> ' . $item['target'] . '  (' . $item['why'] . ")\n";
    }
    echo "\n";
}

echo 'Total: ' . count($dead) . ' dead link(s) in ' . count($byFile) . " file(s).\n";
echo "Fix: correct the path, or update the inbound references if a doc moved.\n";

exit(1);
