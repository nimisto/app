<?php

declare(strict_types=1);

/**
 * Drift gate: the published client tools against the API they call.
 *
 * Four clients speak to `/api/v1` - the Go CLI, the Terraform provider, the
 * certbot plugin and the OctoDNS provider - and all four are released on their
 * own schedule, to users who upgrade whenever they feel like it. A route
 * renamed here is a 404 in someone's `terraform apply` weeks later, and nothing
 * in this repository would have said so.
 *
 * Two things are mechanically checkable, and this checks exactly those:
 *
 *   1. Every path a client calls resolves to a real route. This is the one that
 *      breaks a user's automation outright.
 *   2. Every record type the platform supports is handled by the clients that
 *      enumerate types. A client that silently cannot read a type produces a
 *      wrong plan rather than an error - the OctoDNS provider's type set and
 *      the CLI's zone-file parser both carry their own copy of that list.
 *
 * Deliberately NOT checked: `error.code`. Every client branches on the HTTP
 * status (`IsNotFound` is `StatusCode == 404`), so comparing the codes the app
 * emits against the codes clients consume would compare a set against nothing
 * and pass forever. Add the check the day a client reads `error.code`.
 *
 * Coverage of routes by clients is reported, never failed: most of `/api/v1`
 * is panel and reporting surface with no reason to appear in a CLI.
 *
 * Usage:
 *   php tools/api/check-client-drift.php            # full report
 *   php tools/api/check-client-drift.php --quiet    # summary only
 *
 * Exit code: 0 = no drift, 1 = a client calls a path that does not exist, or a
 * supported record type is missing from a client. 2 = the route table could not
 * be read, which means the gate could not do its job and must not report green.
 */

$workspace = dirname(__DIR__, 3);
$appRoot = dirname(__DIR__, 2);
$quiet = in_array('--quiet', $argv, true);

require_once $appRoot . '/tools/route-table.php';

// The client half of this gate needs the client sources. Without them only the
// record-type half runs, and reporting that as a clean bill for "every client
// path" would be untrue. See --allow-absent below.
$allowAbsent = in_array('--allow-absent', $argv, true);

/**
 * Clients that call the API: display name => [directory, file glob].
 *
 * Only the API-client layer of each tool is read. Command and resource code
 * builds paths from these, so scanning wider would add noise without adding a
 * path the client can actually request.
 */
const CLIENTS = [
    'cli' => ['cli/internal/api', '*.go'],
    'terraform' => ['cli/contrib/terraform/internal/api', '*.go'],
    'certbot' => ['cli/contrib/certbot/certbot_dns_nimisto', '*.py'],
    'octodns' => ['cli/contrib/octodns/octodns_nimisto', '*.py'],
];

/**
 * Record-type lists a client keeps its own copy of: display name => [file,
 * regex capturing the list body].
 */
const TYPE_LISTS = [
    'octodns' => [
        'cli/contrib/octodns/octodns_nimisto/__init__.py',
        '/SUPPORTS\s*=\s*\{(.*?)\}/s',
    ],
    'cli (zone-file parser)' => [
        'cli/internal/dns/bind.go',
        '/types\s*:=\s*map\[string\]bool\{(.*?)\}/s',
    ],
];

/**
 * Types a client is allowed not to handle, with the reason.
 *
 * A missing type is normally a defect; these are the cases where absence is the
 * correct behaviour and saying so here is cheaper than a special case in code.
 */
const TYPE_EXEMPT = [
    'octodns:SOA' => 'octoDNS models the SOA itself and providers do not expose it; surfacing it made every plan propose rewriting the zone apex',
    'cli (zone-file parser):SOA' => 'a BIND zone file carries its own SOA, which the platform owns - importing one would overwrite the served serial',
];

/**
 * Paths a client calls that intentionally have no route here, with the reason.
 */
const PATH_EXEMPT = [];

/**
 * @return array{0: list<string>, 1: string} normalised route paths, and an error message when empty
 */
function loadRoutePaths(string $appRoot): array
{
    [$rows, $error] = readRouteTable($appRoot);
    if ($rows === []) {
        return [[], $error];
    }

    $paths = [];
    foreach ($rows as $r) {
        $path = $r['path'] ?? '';
        if (!is_string($path) || !str_starts_with($path, '/api/v1')) {
            continue;
        }
        $paths[] = normalisePath(substr($path, strlen('/api/v1')));
    }

    return [array_values(array_unique(array_filter($paths))), ''];
}

/**
 * Reduce a path to its shape, so the many ways a client spells an id all
 * compare equal to the route that serves them.
 *
 * `/zones/{id}`, `/zones/%s`, `/zones/` (the concatenation form, where the id
 * is appended by the caller) and `/zones/{zone_id}` are one path.
 */
function normalisePath(string $path): string
{
    $path = preg_replace('/\?.*$/', '', $path) ?? $path;          // drop the query string
    $path = preg_replace('/%[sdv]/', '{}', $path) ?? $path;        // Go format verbs
    $path = preg_replace('/\{[^}]*\}/', '{}', $path) ?? $path;     // route and f-string placeholders
    // An f-string interpolation containing a quote - f'...{r["id"]}' - is cut
    // short by the literal match; treat the unterminated remainder as one.
    $path = preg_replace('/\{[^}]*$/', '{}', $path) ?? $path;
    $path = preg_replace('~/+~', '/', $path) ?? $path;
    if (str_ends_with($path, '/')) {
        // A trailing slash means the caller concatenates the next segment.
        $path = rtrim($path, '/') . '/{}';
    }

    return $path === '' ? '/' : $path;
}

/**
 * API paths a line requests, with concatenation and interpolation resolved.
 *
 * A path is rarely one literal. Go builds them as `"/webhooks/"+id+"/test"` and
 * Python as `f"{self.endpoint}/zones/{zone_id}/records"`, so reading isolated
 * literals yields fragments - `/test`, `/export` - that match no route and
 * report drift that is not there. The joins are collapsed first, then the path
 * is read out of the result.
 *
 * @return list<array{path: string, line: int}>
 */
function extractPaths(string $line, int $lineNo): array
{
    // "a" + expr + "b"  ->  "a{}b"   (Go and Python string concatenation)
    $merged = preg_replace('/[\'"]\s*\.?\+?\s*\.?\s*[A-Za-z_][\w.]*(\([^()]*\))?\s*\.?\+?\s*\.?\s*[\'"]/', '{}', $line) ?? $line;
    // "a" + expr        ->  "a"      (trailing join; the caller appends the rest)
    $merged = preg_replace('/[\'"]\s*\.?\+\s*[A-Za-z_][\w.]*(\([^()]*\))?/', '"', $merged) ?? $merged;

    $found = [];
    if (!preg_match_all('/[\'"]([^\'"\s]*\/[^\'"\s]*)[\'"]/', $merged, $m)) {
        return $found;
    }

    foreach ($m[1] as $literal) {
        // Absolute URLs and filesystem paths are not API paths.
        if (str_contains($literal, '://') || preg_match('~^/(usr|etc|var|tmp|dev)\b~', $literal)) {
            continue;
        }

        // An f-string may open with an interpolated base - f"{self.endpoint}/zones".
        // The path is what follows the interpolation, and only there: lifting the
        // tail out of any literal containing a slash turns "application/json" into
        // the path "/json".
        if (!str_starts_with($literal, '/')) {
            if (!preg_match('~\}(/[\w\-{}%./]*)~', $literal, $mm)) {
                continue;
            }
            $literal = $mm[1];
        }

        // Keep only path characters, so punctuation from the surrounding
        // expression (a closing bracket, a comma) does not become part of it.
        if (!preg_match('~^(/[\w\-{}%./]*)~', $literal, $mm)) {
            continue;
        }

        $path = normalisePath($mm[1]);

        // No route begins with a placeholder: `/{}` is what `rstrip("/")` and
        // similar leave behind once the surrounding expression is collapsed.
        if (str_starts_with($path, '/{}')) {
            continue;
        }

        $found[] = ['path' => $path, 'line' => $lineNo];
    }

    return $found;
}

/**
 * @return list<string> upper-case record types found in a literal list body
 */
function extractTypes(string $listBody): array
{
    preg_match_all('/[\'"]([A-Z][A-Z0-9]{0,9})[\'"]/', $listBody, $m);

    return array_values(array_unique($m[1]));
}

// --- the platform's own truth ----------------------------------------------

[$routePaths, $routeError] = loadRoutePaths($appRoot);
if ($routePaths === []) {
    fwrite(STDERR, "check-client-drift: $routeError\n");
    fwrite(STDERR, "The gate cannot verify anything without the route table, so this is a failure, not a skip.\n");
    exit(2);
}

$recordService = $appRoot . '/src/Service/RecordService.php';
$supportedTypes = [];
if (is_file($recordService) && preg_match('/SUPPORTED_TYPES\s*=\s*\[(.*?)\]/s', (string) file_get_contents($recordService), $m)) {
    $supportedTypes = extractTypes($m[1]);
}
if ($supportedTypes === []) {
    fwrite(STDERR, "check-client-drift: could not read RecordService::SUPPORTED_TYPES\n");
    exit(2);
}

// --- the clients ------------------------------------------------------------

$badPaths = [];
$missingTypes = [];
$usedPaths = [];
$clientsPresent = 0;
$clientsAbsent = [];

foreach (CLIENTS as $name => [$dir, $glob]) {
    $abs = $workspace . '/' . $dir;
    if (!is_dir($abs)) {
        $clientsAbsent[] = $name;
        continue;
    }
    $clientsPresent++;

    foreach (glob($abs . '/' . $glob) ?: [] as $file) {
        $base = basename($file);
        // Test files spell ids out literally ("/zones/xK9mQ2"); they exercise the
        // client rather than describing the surface it calls.
        if (str_ends_with($base, '_test.go') || str_starts_with($base, 'test_')) {
            continue;
        }
        $rel = $dir . '/' . $base;
        $lines = explode("\n", (string) file_get_contents($file));
        foreach ($lines as $lineNo => $line) {
            foreach (extractPaths($line, $lineNo + 1) as $hit) {
                $path = $hit['path'];
                $usedPaths[$path] = true;
                if (in_array($path, $routePaths, true) || isset(PATH_EXEMPT[$path])) {
                    continue;
                }
                $badPaths[] = ['client' => $name, 'file' => $rel, 'line' => $hit['line'], 'path' => $path];
            }
        }
    }
}

foreach (TYPE_LISTS as $name => [$file, $pattern]) {
    $abs = $workspace . '/' . $file;
    if (!is_file($abs)) {
        continue;
    }
    if (!preg_match($pattern, (string) file_get_contents($abs), $m)) {
        $missingTypes[] = ['client' => $name, 'type' => '(list not found)', 'file' => $file];
        continue;
    }
    $declared = extractTypes($m[1]);
    foreach ($supportedTypes as $type) {
        if (in_array($type, $declared, true) || isset(TYPE_EXEMPT["$name:$type"])) {
            continue;
        }
        $missingTypes[] = ['client' => $name, 'type' => $type, 'file' => $file];
    }
    foreach ($declared as $type) {
        if (!in_array($type, $supportedTypes, true)) {
            $missingTypes[] = ['client' => $name, 'type' => "$type (the API does not support it)", 'file' => $file];
        }
    }
}

// --- report -----------------------------------------------------------------

echo "# Client / API drift\n\n";

if (!$quiet) {
    foreach ($badPaths as $f) {
        printf("  %s:%d  [%s]\n      calls %s, which no /api/v1 route serves\n", $f['file'], $f['line'], $f['client'], $f['path']);
    }
    if ($badPaths !== []) {
        echo "\n";
    }
    foreach ($missingTypes as $f) {
        printf("  %s  [%s]\n      record type %s\n", $f['file'], $f['client'], $f['type']);
    }
    if ($missingTypes !== []) {
        echo "\n";
    }

    // Informational: routes no client touches. Most of the API is panel surface.
    $uncovered = array_values(array_diff($routePaths, array_keys($usedPaths)));
    sort($uncovered);
    printf("Routes no client calls (%d, informational): %s\n\n", count($uncovered), implode(', ', array_slice($uncovered, 0, 12)) . (count($uncovered) > 12 ? ' ...' : ''));
}

printf(
    "Routes: %d | clients read: %d | record types: %d | bad paths: %d | type drift: %d\n",
    count($routePaths),
    $clientsPresent,
    count($supportedTypes),
    count($badPaths),
    count($missingTypes)
);

if ($clientsAbsent !== []) {
    printf("Clients not checked out (skipped): %s\n", implode(', ', $clientsAbsent));
}

// No client was readable, so the path half of the contract was not checked.
if ($clientsPresent === 0) {
    echo "\nNOT VERIFIED - no client source was readable, so no client path was checked.\n";
    echo "Run this from the workspace root on the host, where cli/ and public/ exist.\n";
    if ($allowAbsent) {
        echo "Tolerated: --allow-absent was passed.\n";
        exit(0);
    }
    exit(2);
}

if ($badPaths === [] && $missingTypes === []) {
    echo "\nOK - every client path resolves and every supported record type is handled.\n";
    exit(0);
}

echo "\nFAIL - a client and the API have drifted apart.\n";
echo "Fix the client, or declare the case in PATH_EXEMPT / TYPE_EXEMPT with its reason.\n";
exit(1);
