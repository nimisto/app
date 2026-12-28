<?php

declare(strict_types=1);

/**
 * Generator for the REST API reference endpoint matrix
 * (docs/api/01-api-reference.md).
 *
 * Phase-1 docs-simplification: the endpoint inventory (METHOD + path + scope +
 * one-line summary, grouped by resource) is the part of the API reference that
 * silently drifts as routes and controllers change. This script regenerates that
 * inventory from the two sources of truth in the app:
 *
 *   1. Symfony routing - `bin/console debug:router --format=json`, filtered to
 *      `/api/v1/*` (the 42 v1 REST routes) plus the legacy `/dnsmgr` compat
 *      endpoint. This yields, authoritatively, METHOD + path + `Controller::action`.
 *   2. Controller action docblocks - parsed with the PHP tokenizer (no autoload,
 *      no kernel boot - same hermetic style as tools/docs/check-docblocks.php).
 *      The docblock's first sentence becomes the summary; the action's
 *      `requirePermission($request, '<scope>')` / `denyAccessUnlessGranted('ROLE_ADMIN')`
 *      calls yield the required scope.
 *
 * The two are joined on the route's `_controller` (`Fqcn::method`), grouped by
 * resource (a small committed sidecar, gen-api-reference-semantics.json, supplies
 * the group order, titles, and the hand-authored per-group blurbs that are NOT in
 * any single docblock), and rendered as per-group Markdown tables.
 *
 * PARTIAL generation: only the block between the sentinel markers in the target
 * doc is replaced; everything outside (the conceptual prose - response envelope,
 * public-id philosophy, API-key lifecycle, the scope-free account endpoint, and the
 * hand-written per-endpoint request/response examples under "Endpoint Details")
 * is kept verbatim.
 *
 *   <!-- BEGIN GENERATED: api-reference ... -->
 *   ... generated tables ...
 *   <!-- END GENERATED -->
 *
 * Output is deterministic (no timestamps) so an unchanged codebase regenerates
 * byte-identical content and produces no spurious diff.
 *
 * Usage:
 *   php tools/docs/gen-api-reference.php            # rewrite the doc in place
 *   php tools/docs/gen-api-reference.php --stdout    # print the generated block only
 *   php tools/docs/gen-api-reference.php --check      # exit 1 if the doc is stale
 *
 * Exit code: 0 = doc written / up to date, 1 = --check found drift, 2 = error.
 */

const MARKER_NAME = 'api-reference';
const BEGIN_MARKER = '<!-- BEGIN GENERATED: api-reference - do not edit below; regenerate with tools/docs/gen-api-reference.php -->';
const END_MARKER = '<!-- END GENERATED -->';

$appRoot = dirname(__DIR__, 2);

require_once $appRoot . '/tools/route-table.php';

$docPath = $appRoot . '/docs/api/01-api-reference.md';
$sidecarPath = __DIR__ . '/gen-api-reference-semantics.json';
$controllerDirs = [
    'src/Controller/Api/V1',
    'src/Controller/Api/Compat',
];

$mode = 'write';
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--stdout') {
        $mode = 'stdout';
    } elseif ($arg === '--check') {
        $mode = 'check';
    }
}

// ---- Load the sidecar (group order / titles / blurbs) ----------------------

$sidecarRaw = @file_get_contents($sidecarPath);
if ($sidecarRaw === false) {
    fwrite(STDERR, "gen-api-reference: sidecar not found at $sidecarPath\n");
    exit(2);
}
$sidecar = json_decode($sidecarRaw, true);
if (!is_array($sidecar) || !isset($sidecar['groups']) || !is_array($sidecar['groups'])) {
    fwrite(STDERR, "gen-api-reference: malformed sidecar (expected {\"groups\": [...]})\n");
    exit(2);
}

/** @var array<string, array{key: string, title: string, blurb: string, order: int}> $groupByClass */
$groupByClass = [];
$groupOrder = [];
foreach ($sidecar['groups'] as $idx => $g) {
    $groupByClass[$g['class']] = [
        'key' => $g['key'],
        'title' => $g['title'],
        'blurb' => $g['blurb'],
        'order' => $idx,
    ];
    $groupOrder[$g['key']] = $idx;
}

// ---- 1. Routes -------------------------------------------------------------

$routes = loadRoutes($appRoot);

// ---- 2. Controller docblocks + scopes (tokenizer) --------------------------

/** @var array<string, array<string, array{doc: string|null, scope: string|null}>> $controllers fqcn => method => meta */
$controllers = [];
foreach ($controllerDirs as $dir) {
    $abs = $appRoot . '/' . $dir;
    if (!is_dir($abs)) {
        continue;
    }
    foreach (glob($abs . '/*.php') ?: [] as $file) {
        $code = file_get_contents($file);
        if ($code === false) {
            continue;
        }
        [$fqcn, $methods] = parseController($code);
        if ($fqcn !== null) {
            $controllers[$fqcn] = $methods;
        }
    }
}

// ---- 3. Join routes x docblocks into rows ----------------------------------

/** @var array<string, list<array{method: string, path: string, action: string, scope: string, summary: string}>> $rowsByGroup */
$rowsByGroup = [];
$skipped = [];

foreach ($routes as $route) {
    $controller = $route['controller'];
    if (!str_contains($controller, '::')) {
        continue;
    }
    [$fqcn, $method] = explode('::', $controller, 2);
    $short = substr((string) strrchr($fqcn, '\\'), 1);

    if (!isset($groupByClass[$short])) {
        $skipped[] = $controller;
        continue;
    }
    $group = $groupByClass[$short];

    $meta = $controllers[$fqcn][$method] ?? ['doc' => null, 'scope' => null];
    $summary = docSummary($meta['doc']);

    $rowsByGroup[$group['key']][] = [
        'method' => $route['method'],
        'path' => $route['path'],
        'action' => $short . '::' . $method,
        'scope' => scopeLabel($group['key'], $meta['scope']),
        'summary' => $summary,
    ];
}

// ---- 4. Render -------------------------------------------------------------

$totalEndpoints = 0;
foreach ($rowsByGroup as $rows) {
    $totalEndpoints += count($rows);
}

$out = [];
$out[] = BEGIN_MARKER;
$out[] = '';
$out[] = sprintf(
    'Generated by `tools/docs/gen-api-reference.php` from `bin/console debug:router` + controller docblocks. '
    . '%d endpoints across %d resource groups. Do not hand-edit between the markers - '
    . 'change the controller route/docblock (or the group blurbs in `tools/docs/gen-api-reference-semantics.json`) and rerun.',
    $totalEndpoints,
    count($rowsByGroup)
);
$out[] = '';

// Emit groups in sidecar order.
$orderedKeys = [];
foreach ($sidecar['groups'] as $g) {
    if (isset($rowsByGroup[$g['key']])) {
        $orderedKeys[$g['key']] = $g;
    }
}

foreach ($orderedKeys as $key => $g) {
    $rows = $rowsByGroup[$key];
    usort($rows, static fn (array $a, array $b): int => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);

    $out[] = '### ' . $g['title'];
    $out[] = '';
    if (trim($g['blurb']) !== '') {
        $out[] = $g['blurb'];
        $out[] = '';
    }
    $out[] = '| Method | Endpoint | Scope | Summary |';
    $out[] = '|--------|----------|-------|---------|';
    foreach ($rows as $r) {
        $out[] = sprintf(
            '| %s | `%s` | %s | %s |',
            $r['method'],
            $r['path'],
            cell($r['scope']),
            cell($r['summary'] !== '' ? $r['summary'] : '–')
        );
    }
    $out[] = '';
}

$out[] = sprintf('_Action handlers live in `%s`._', implode('`, `', $controllerDirs));
$out[] = '';
$out[] = END_MARKER;

$generated = implode("\n", $out);

if ($mode === 'stdout') {
    echo $generated . "\n";
    exit(0);
}

// ---- 5. Splice into the doc ------------------------------------------------

$doc = @file_get_contents($docPath);
if ($doc === false) {
    fwrite(STDERR, "gen-api-reference: target doc not found at $docPath\n");
    exit(2);
}

$beginPos = strpos($doc, BEGIN_MARKER);
$endPos = strpos($doc, END_MARKER);
if ($beginPos === false || $endPos === false || $endPos < $beginPos) {
    fwrite(STDERR, "gen-api-reference: sentinel markers not found in $docPath (add them once, then rerun)\n");
    exit(2);
}

$before = substr($doc, 0, $beginPos);
$after = substr($doc, $endPos + strlen(END_MARKER));
$newDoc = $before . $generated . $after;

if ($mode === 'check') {
    if ($newDoc !== $doc) {
        fwrite(STDERR, "gen-api-reference: doc is STALE - run `php tools/docs/gen-api-reference.php`\n");
        exit(1);
    }
    echo "gen-api-reference: up to date ($totalEndpoints endpoints).\n";
    exit(0);
}

if ($newDoc === $doc) {
    echo "gen-api-reference: no change ($totalEndpoints endpoints).\n";
    exit(0);
}

if (file_put_contents($docPath, $newDoc) === false) {
    fwrite(STDERR, "gen-api-reference: failed to write $docPath\n");
    exit(2);
}

echo "gen-api-reference: wrote $totalEndpoints endpoints to docs/api/01-api-reference.md\n";
if ($skipped !== []) {
    fwrite(STDERR, 'gen-api-reference: NOTE - skipped routes with no group mapping: ' . implode(', ', array_unique($skipped)) . "\n");
}
exit(0);

// ============================================================================
// Helpers

/**
 * Load the in-scope API routes: `/api/v1/*` plus the legacy `/dnsmgr` compat
 * endpoint.
 *
 * Reading the table itself belongs to tools/route-table.php; an empty one is
 * fatal here, because a reference regenerated from it would publish an empty
 * matrix between the markers.
 *
 * @return list<array{method: string, path: string, controller: string}>
 */
function loadRoutes(string $appRoot): array
{
    [$rows, $error] = readRouteTable($appRoot);
    if ($rows === []) {
        fwrite(STDERR, "gen-api-reference: $error\n");
        exit(2);
    }

    $routes = [];
    foreach ($rows as $r) {
        $path = $r['path'] ?? '';
        if (!str_starts_with($path, '/api/v1') && $path !== '/dnsmgr') {
            continue;
        }
        $controller = $r['defaults']['_controller'] ?? '';
        if ($controller === '') {
            continue;
        }
        $method = $r['method'] ?? 'ANY';
        if (is_array($method)) {
            $method = implode('|', $method);
        }
        // Normalise "GET|POST" / "ANY" for display.
        $method = $method === '' || $method === 'ANY' ? 'ANY' : str_replace('|', ', ', $method);

        $routes[] = [
            'method' => $method,
            'path' => $path,
            'controller' => $controller,
        ];
    }

    return $routes;
}

/**
 * Parse a controller's source for its top-level class and the public action
 * methods declared in it, capturing each method's preceding docblock and its
 * authorization call (requirePermission / denyAccessUnlessGranted).
 *
 * @return array{0: string|null, 1: array<string, array{doc: string|null, scope: string|null}>}
 *         the FQCN (or null) and a method => {doc, scope} map
 */
function parseController(string $code): array
{
    $tokens = token_get_all($code);
    $n = count($tokens);
    $namespace = readNamespace($tokens);

    $depth = 0;
    $inClass = false;
    $className = null;
    $classBodyDepth = null;
    $current = null;
    $currentBodyDepth = null;
    $methods = [];

    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];

        if (is_array($t)) {
            $id = $t[0];

            if (!$inClass
                && in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT], true)
                && $depth === 0
                && !isAnonymousOrConst($tokens, $i)
            ) {
                $className = nextName($tokens, $i);
                if ($className !== null) {
                    $inClass = true;
                }
            }

            if ($id === T_FUNCTION && $inClass && $depth === $classBodyDepth) {
                $name = functionName($tokens, $i);
                if ($name !== null) {
                    $info = precedingDoc($tokens, $i);
                    $current = $info['public'] ? $name : null;
                    if ($current !== null) {
                        $methods[$current] = ['doc' => $info['doc'], 'scope' => null];
                        $currentBodyDepth = null;
                    }
                }
            }

            if ($current !== null
                && $id === T_STRING
                && ($t[1] === 'requirePermission' || $t[1] === 'denyAccessUnlessGranted')
                && $methods[$current]['scope'] === null
            ) {
                $lit = nextStringLiteral($tokens, $i, $n);
                if ($lit !== null) {
                    $methods[$current]['scope'] = ($t[1] === 'denyAccessUnlessGranted')
                        ? 'ROLE:' . $lit
                        : 'SCOPE:' . $lit;
                }
            }
        }

        if ($t === '{'
            || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
        ) {
            $depth++;
            if ($inClass && $classBodyDepth === null) {
                $classBodyDepth = $depth;
            }
            if ($current !== null && $currentBodyDepth === null && $depth === $classBodyDepth + 1) {
                $currentBodyDepth = $depth;
            }
        } elseif ($t === '}') {
            if ($current !== null && $currentBodyDepth !== null && $depth === $currentBodyDepth) {
                $current = null;
                $currentBodyDepth = null;
            }
            $depth--;
        }
    }

    $fqcn = $className === null
        ? null
        : ($namespace !== '' ? $namespace . '\\' . $className : $className);

    return [$fqcn, $methods];
}

/**
 * The first string literal following token index $i, up to the next `;` or `{`.
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 */
function nextStringLiteral(array $tokens, int $i, int $n): ?string
{
    for ($k = $i + 1; $k < $n; $k++) {
        $t = $tokens[$k];
        if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
            return trim($t[1], "'\"");
        }
        if ($t === ';' || $t === '{') {
            return null;
        }
    }
    return null;
}

/**
 * Extract a one-line summary from a method docblock: the first sentence of its
 * first paragraph, with inline `{@see ...}` tags flattened to their target.
 */
function docSummary(?string $doc): string
{
    if ($doc === null) {
        return '';
    }

    $lines = preg_split('/\R/', $doc) ?: [];
    $para = [];
    foreach ($lines as $ln) {
        $ln = preg_replace('#^\s*/\*\*?#', '', $ln);
        $ln = preg_replace('#\*/\s*$#', '', (string) $ln);
        $ln = preg_replace('#^\s*\*\s?#', '', (string) $ln);
        $ln = rtrim((string) $ln);

        if (preg_match('/^\s*@/', $ln) === 1) {
            break;
        }
        if (trim($ln) === '') {
            if ($para !== []) {
                break;
            }
            continue;
        }
        $para[] = trim($ln);
    }

    $text = trim(implode(' ', $para));
    $text = preg_replace('/\{@see\s+([^}]+)\}/', '$1', $text) ?? $text;

    // First sentence: the first period followed by whitespace or end-of-string.
    if (preg_match('/^(.*?\.)(\s|$)/u', $text, $m) === 1) {
        $text = $m[1];
    }

    return trim($text);
}

/**
 * Human-readable scope label for the endpoint table.
 */
function scopeLabel(string $groupKey, ?string $scope): string
{
    if ($groupKey === 'compat') {
        return 'Integration login';
    }
    if ($scope === null) {
        return 'None';
    }
    if (str_starts_with($scope, 'ROLE:')) {
        $role = substr($scope, 5);
        return $role === 'ROLE_ADMIN' ? '`admin` (ROLE_ADMIN)' : '`' . $role . '`';
    }
    return '`' . substr($scope, 6) . '`';
}

/**
 * Escape a value for use inside a Markdown table cell.
 */
function cell(string $value): string
{
    return str_replace('|', '\\|', $value);
}

// ---- Tokenizer primitives (shared shape with tools/docs/check-docblocks.php)

/**
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 */
function readNamespace(array $tokens): string
{
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (is_array($t) && $t[0] === T_NAMESPACE) {
            $ns = '';
            for ($k = $i + 1; $k < $n; $k++) {
                $tk = $tokens[$k];
                if (is_array($tk)) {
                    if ($tk[0] === T_WHITESPACE) {
                        continue;
                    }
                    if (in_array($tk[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $ns .= $tk[1];
                        continue;
                    }
                }
                break;
            }
            return $ns;
        }
        if (is_array($t) && in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            break;
        }
    }
    return '';
}

/**
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 */
function isAnonymousOrConst(array $tokens, int $i): bool
{
    for ($p = $i - 1; $p >= 0; $p--) {
        $t = $tokens[$p];
        if (is_array($t) && $t[0] === T_WHITESPACE) {
            continue;
        }
        if (is_array($t) && ($t[0] === T_NEW || $t[0] === T_DOUBLE_COLON)) {
            return true;
        }
        return false;
    }
    return false;
}

/**
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 */
function nextName(array $tokens, int $i): ?string
{
    $n = count($tokens);
    for ($k = $i + 1; $k < $n; $k++) {
        $t = $tokens[$k];
        if (is_array($t) && $t[0] === T_WHITESPACE) {
            continue;
        }
        if (is_array($t) && $t[0] === T_STRING) {
            return $t[1];
        }
        return null;
    }
    return null;
}

/**
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 */
function functionName(array $tokens, int $i): ?string
{
    $n = count($tokens);
    for ($k = $i + 1; $k < $n; $k++) {
        $t = $tokens[$k];
        if (is_array($t) && $t[0] === T_WHITESPACE) {
            continue;
        }
        if ($t === '&') {
            continue;
        }
        // The name is the next token whose text is a valid identifier. Method
        // names may be reserved words that tokenize to their own keyword id
        // rather than T_STRING (e.g. `list` -> T_LIST, `print` -> T_PRINT,
        // `unset` -> T_UNSET), so match on the text, not the token id. A `(`
        // here means an anonymous closure (no name).
        if (is_array($t) && preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $t[1]) === 1) {
            return $t[1];
        }
        return null;
    }
    return null;
}

/**
 * Find the docblock and visibility that precede a function keyword.
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 * @return array{doc: string|null, public: bool}
 */
function precedingDoc(array $tokens, int $i): array
{
    $modifiers = [T_ABSTRACT, T_FINAL, T_STATIC, T_READONLY, T_VAR];
    $visibility = null;

    $j = $i - 1;
    while ($j >= 0) {
        $t = $tokens[$j];

        if (is_array($t)) {
            $id = $t[0];
            if ($id === T_WHITESPACE || $id === T_COMMENT) {
                $j--;
                continue;
            }
            if (in_array($id, $modifiers, true)) {
                $j--;
                continue;
            }
            if ($id === T_PUBLIC || $id === T_PROTECTED || $id === T_PRIVATE) {
                $visibility = $id === T_PUBLIC ? 'public' : ($id === T_PROTECTED ? 'protected' : 'private');
                $j--;
                continue;
            }
            if ($id === T_DOC_COMMENT) {
                return ['doc' => $t[1], 'public' => $visibility !== 'protected' && $visibility !== 'private'];
            }
            break;
        }

        if ($t === ']') {
            $bracket = 1;
            $j--;
            while ($j >= 0 && $bracket > 0) {
                $tt = $tokens[$j];
                if (is_array($tt) && $tt[0] === T_ATTRIBUTE) {
                    $bracket--;
                } elseif ($tt === ']') {
                    $bracket++;
                } elseif ($tt === '[') {
                    $bracket--;
                }
                $j--;
            }
            continue;
        }

        break;
    }

    return ['doc' => null, 'public' => $visibility !== 'protected' && $visibility !== 'private'];
}
