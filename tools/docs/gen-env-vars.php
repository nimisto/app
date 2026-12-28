<?php

declare(strict_types=1);

/**
 * Environment-variables reference generator.
 *
 * Regenerates the body of docs/references/01-environment-variables.md from the
 * single sources of truth for env configuration, so the variable list, dev
 * defaults and production examples can never silently drift from the actual
 * files developers and operators edit:
 *
 *   - .env                       committed dev defaults (Symfony loads it),
 *                                    grouped with "###> name ###" section blocks
 *                                    and inline "#" comments;
 *   - deploy/.env.example    the production env template (prod example
 *                                    values, plus prod-only vars and commented
 *                                    placeholders);
 *   - config (the YAML tree)     env() bindings, used to build the "where
 *                                    each variable is read" table and to flag
 *                                    config references that point at an
 *                                    undefined variable.
 *
 * Anti-drift, code-derived parts (variable existence, dev default, prod
 * example, section grouping, config bindings) come from those files. The
 * irreducible hand-authored semantics that are NOT in code – the "Required"
 * classification and the curated "Description" prose – live in the committed
 * sidecar gen-env-vars-semantics.json, seeded once from the current doc, and
 * are woven in by name. Add a var to a source file and the generator picks it
 * up; it also warns on stderr for any variable lacking a sidecar entry.
 *
 * The generator preserves everything OUTSIDE the sentinel markers verbatim
 * and replaces only the content BETWEEN them:
 *   <!-- BEGIN GENERATED: env-vars ... -->  ...  <!-- END GENERATED -->
 *
 * No Composer deps, no DB, no kernel – pure file parsing. Runs with plain php.
 *
 * Usage:
 *   php tools/docs/gen-env-vars.php           # rewrite the doc in place
 *   php tools/docs/gen-env-vars.php --stdout  # print the generated block only
 *   php tools/docs/gen-env-vars.php --check   # exit 1 if the doc is stale, write nothing
 *
 * Exit code: 0 on success, 1 when --check found drift, 2 on a missing source/doc or absent markers.
 */

const MARKER_NAME = 'env-vars';

/**
 * Friendly group label for each raw section name found in the source files.
 * Both source files name their sections differently (Symfony package names in
 * .env, "# --- X ---" headers in .env.example); this collapses them into a
 * single, reader-facing grouping. A raw section with no mapping falls through
 * to itself and is reported on stderr so a new section gets a deliberate label.
 */
const SECTION_GROUP = [
    // .env (###> name ###)
    'symfony/framework-bundle' => 'Application',
    'Application' => 'Application',
    'doctrine/doctrine-bundle' => 'Database',
    'PowerDNS API' => 'PowerDNS API',
    'symfony/mailer' => 'Email',
    'Dev alert gating' => 'Development',
    'Email' => 'Email',
    'Public ID obfuscation' => 'Security & IDs',
    'Redis cache (required in production)' => 'Redis',
    'symfony/lock' => 'Locks',
    // deploy/.env.example (# --- name ---)
    'Version' => 'Deployment (Docker)',
    'Addresses' => 'Application',
    'Secrets' => 'Security & IDs',
    'Mail' => 'Email',
    'Optional' => 'Deployment (Docker)',
];

/** Order in which groups are emitted; unmapped groups are appended after. */
const GROUP_ORDER = [
    'Application',
    'Database',
    'PowerDNS API',
    'Email',
    'Redis',
    'Locks',
    'Security & IDs',
    'Development',
    'Deployment (Docker)',
];

$toStdout = in_array('--stdout', $argv, true);

$appRoot = dirname(__DIR__, 2);
$envFile = $appRoot . '/.env';
$infraFile = $appRoot . '/deploy/.env.example';
$configDir = $appRoot . '/config';
$docFile = $appRoot . '/docs/references/01-environment-variables.md';
$sidecarFile = __DIR__ . '/gen-env-vars-semantics.json';

foreach (['env' => $envFile, 'infra' => $infraFile, 'sidecar' => $sidecarFile] as $what => $path) {
    if (!is_file($path)) {
        fwrite(STDERR, "gen-env-vars: $what source not found at $path\n");
        exit(2);
    }
}

$sidecarRaw = json_decode((string) file_get_contents($sidecarFile), true);
if (!is_array($sidecarRaw) || !isset($sidecarRaw['vars']) || !is_array($sidecarRaw['vars'])) {
    fwrite(STDERR, "gen-env-vars: malformed sidecar $sidecarFile (expected {\"vars\": {...}})\n");
    exit(2);
}
/** @var array<string, array{required?: string, description?: string, group?: string}> $semantics */
$semantics = $sidecarRaw['vars'];

// ------------------------------------------------------------------
// Parse the two env files into a single ordered variable map.

/**
 * @var array<string, array{
 *   name: string, section: string, devDefault: ?string, prodExample: ?string,
 *   prodCommented: bool, order: int
 * }> $vars
 */
$vars = [];
$order = 0;

$ensure = function (string $name) use (&$vars, &$order): void {
    if (!isset($vars[$name])) {
        $vars[$name] = [
            'name' => $name,
            'section' => '',
            'devDefault' => null,
            'prodExample' => null,
            'prodCommented' => false,
            'order' => $order++,
        ];
    }
};

// .env -> dev defaults + section (###> name ###).
$section = '';
foreach (readLines($envFile) as $line) {
    if (preg_match('/^###>\s*(.+?)\s*###$/', $line, $m)) {
        $section = $m[1];
        continue;
    }
    if (preg_match('/^###<\s*(.+?)\s*###$/', $line)) {
        $section = '';
        continue;
    }
    if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)) {
        $ensure($m[1]);
        $vars[$m[1]]['devDefault'] = unquote($m[2]);
        if ($vars[$m[1]]['section'] === '') {
            $vars[$m[1]]['section'] = $section;
        }
    }
}

// deploy/.env.example -> prod examples + prod-only vars + commented
// placeholders. Sections are "# --- name ---" headers.
$section = '';
foreach (readLines($infraFile) as $line) {
    if (preg_match('/^#\s*---\s*(.+?)\s*---\s*$/', $line, $m)) {
        $section = $m[1];
        continue;
    }
    // Active assignment.
    if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)) {
        $ensure($m[1]);
        $vars[$m[1]]['prodExample'] = unquote($m[2]);
        if ($vars[$m[1]]['section'] === '') {
            $vars[$m[1]]['section'] = $section;
        }
        continue;
    }
    // Commented-out placeholder: "# VAR=value".
    if (preg_match('/^#\s*([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)) {
        $ensure($m[1]);
        $vars[$m[1]]['prodCommented'] = true;
        if ($vars[$m[1]]['prodExample'] === null) {
            $vars[$m[1]]['prodExample'] = unquote($m[2]);
        }
        if ($vars[$m[1]]['section'] === '') {
            $vars[$m[1]]['section'] = $section;
        }
    }
}

// ------------------------------------------------------------------
// Scan config/**/*.yaml for env() bindings: %env(...:VAR)% -> [files].

/** @var array<string, array<string, true>> $bindings  var => set of rel paths */
$bindings = [];
foreach (yamlFiles($configDir) as $file) {
    $code = (string) file_get_contents($file);
    if (preg_match_all('/%env\(([^)]+)\)%/', $code, $mm)) {
        $rel = 'config/' . ltrim(str_replace($configDir, '', $file), '/');
        foreach ($mm[1] as $expr) {
            // Strip processor prefixes (resolve:, float:, bool:, ...); the var
            // name is the final colon-separated segment.
            $parts = explode(':', $expr);
            $name = trim((string) end($parts));
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $name)) {
                $bindings[$name][$rel] = true;
            }
        }
    }
}
// A config binding may reference a var that has no .env entry (e.g. a var with
// only a framework default). Surface it so it still gets documented.
foreach ($bindings as $name => $_) {
    $ensure($name);
}

// ------------------------------------------------------------------
// Assemble rows, resolve groups, weave in sidecar semantics, collect drift.

$rows = [];                 // group => list of row arrays
$missingSidecar = [];       // vars with no sidecar entry
$unmappedSections = [];     // raw section names with no group mapping

foreach ($vars as $name => $v) {
    $sem = $semantics[$name] ?? null;
    if ($sem === null) {
        $missingSidecar[] = $name;
    }

    $group = null;
    if ($v['section'] !== '') {
        if (isset(SECTION_GROUP[$v['section']])) {
            $group = SECTION_GROUP[$v['section']];
        } else {
            $group = $v['section'];
            $unmappedSections[$v['section']] = true;
        }
    }
    $group ??= ($sem['group'] ?? 'Other');

    $rows[$group][] = [
        'name' => $name,
        'required' => $sem['required'] ?? '?',
        'devDefault' => $v['devDefault'],
        'prodExample' => $v['prodExample'],
        'prodCommented' => $v['prodCommented'],
        'description' => $sem['description'] ?? '(no sidecar description – add one to gen-env-vars-semantics.json)',
        'order' => $v['order'],
        'bindings' => array_keys($bindings[$name] ?? []),
    ];
}

// Stable order within each group: first-appearance order across sources.
foreach ($rows as &$list) {
    usort($list, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
}
unset($list);

$orderedGroups = GROUP_ORDER;
foreach (array_keys($rows) as $g) {
    if (!in_array($g, $orderedGroups, true)) {
        $orderedGroups[] = $g;
    }
}

// ------------------------------------------------------------------
// Render the generated markdown block.

$out = [];
$out[] = '_This section is generated by `tools/docs/gen-env-vars.php` from `.env`,'
    . ' `deploy/.env.example` and the `env()` bindings in `config/**/*.yaml`.'
    . ' Do not edit it by hand – run the generator. Variable names, dev defaults and prod'
    . ' examples are read from those files; the **Required** column and **Description** prose'
    . ' come from the committed sidecar `tools/docs/gen-env-vars-semantics.json`._';
$out[] = '';
$out[] = 'Dev defaults are the committed values in `.env`. Prod examples are the'
    . ' placeholders in `deploy/.env.example` (`deploy/install.sh`'
    . ' generates the secrets). A `–` means the variable is not set in that file.';
$out[] = '';

foreach ($orderedGroups as $group) {
    if (!isset($rows[$group])) {
        continue;
    }
    $out[] = '### ' . $group;
    $out[] = '';
    $out[] = '| Variable | Required | Dev default (`.env`) | Prod example (`deploy/.env.example`) | Description |';
    $out[] = '|----------|----------|--------------------------|---------------------------------------------|-------------|';
    foreach ($rows[$group] as $r) {
        $prod = cell($r['prodExample']);
        if ($r['prodCommented'] && $prod !== '–') {
            $prod .= ' _(commented)_';
        }
        $out[] = sprintf(
            '| `%s` | %s | %s | %s | %s |',
            $r['name'],
            escapeCell($r['required']),
            cell($r['devDefault']),
            $prod,
            escapeCell($r['description'])
        );
    }
    $out[] = '';
}

// Config bindings table (code-derived: where each variable is actually read).
$out[] = '### Where each variable is read (config bindings)';
$out[] = '';
$out[] = 'Bindings discovered in `config/**/*.yaml` via `%env(...)%`. Variables not listed'
    . ' here are consumed elsewhere (Symfony framework defaults, `#[Autowire]` attributes in'
    . ' `src/`, or the Docker runtime), not through a config-file binding.';
$out[] = '';
$out[] = '| Variable | Read in |';
$out[] = '|----------|---------|';
ksort($bindings);
foreach ($bindings as $name => $files) {
    $list = array_keys($files);
    sort($list);
    $out[] = sprintf('| `%s` | %s |', $name, implode(', ', array_map(static fn ($f) => '`' . $f . '`', $list)));
}

$generated = implode("\n", $out);

// ------------------------------------------------------------------
// Drift report (stderr).

reportDrift($vars, $bindings, $missingSidecar, $unmappedSections);

if ($toStdout) {
    echo $generated . "\n";
    exit(0);
}

// ------------------------------------------------------------------
// Splice into the doc between the sentinel markers.

if (!is_file($docFile)) {
    fwrite(STDERR, "gen-env-vars: target doc not found at $docFile\n");
    exit(2);
}
$doc = (string) file_get_contents($docFile);

$pattern = '/(<!-- BEGIN GENERATED: ' . preg_quote(MARKER_NAME, '/') . '[^\n]*-->\n)(.*?)(\n<!-- END GENERATED -->)/s';
if (!preg_match($pattern, $doc)) {
    fwrite(STDERR, "gen-env-vars: sentinel markers for '" . MARKER_NAME . "' not found in $docFile\n");
    fwrite(STDERR, "Add a block:\n  <!-- BEGIN GENERATED: " . MARKER_NAME . " - do not edit below; regenerate with tools/docs/gen-env-vars.php -->\n  <!-- END GENERATED -->\n");
    exit(2);
}

$new = preg_replace_callback($pattern, static function (array $m) use ($generated): string {
    return $m[1] . $generated . $m[3];
}, $doc);

if (in_array('--check', $argv, true)) {
    if ($new !== $doc) {
        fwrite(STDERR, "gen-env-vars: doc is STALE - run `php tools/docs/gen-env-vars.php`\n");
        exit(1);
    }
    echo "gen-env-vars: up to date.\n";
    exit(0);
}

if ($new !== $doc) {
    file_put_contents($docFile, $new);
    fwrite(STDERR, "gen-env-vars: regenerated $docFile\n");
} else {
    fwrite(STDERR, "gen-env-vars: no change ($docFile already up to date)\n");
}
exit(0);

// ============================================================
// Helpers

/**
 * Read a file into trimmed lines (trailing newline / CR stripped).
 *
 * @return list<string>
 */
function readLines(string $path): array
{
    $raw = file($path, FILE_IGNORE_NEW_LINES);
    return $raw === false ? [] : $raw;
}

/**
 * Recursively collect *.yaml / *.yml files under a directory.
 *
 * @return list<string>
 */
function yamlFiles(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        if ($f->isFile() && in_array($f->getExtension(), ['yaml', 'yml'], true)) {
            $files[] = $f->getPathname();
        }
    }
    sort($files);
    return $files;
}

/** Strip a single pair of surrounding double or single quotes. */
function unquote(string $v): string
{
    $v = trim($v);
    if (strlen($v) >= 2) {
        $first = $v[0];
        $last = $v[strlen($v) - 1];
        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            return substr($v, 1, -1);
        }
    }
    return $v;
}

/** Render a value cell: backtick-wrapped, pipe-escaped, "–" when empty/null. */
function cell(?string $v): string
{
    if ($v === null || $v === '') {
        return '–';
    }
    return '`' . str_replace('|', '\\|', $v) . '`';
}

/** Escape a prose cell (keep inline backticks, escape table pipes). */
function escapeCell(string $v): string
{
    return str_replace('|', '\\|', $v);
}

/**
 * Print the drift report to stderr: config bindings pointing at an undefined
 * variable, variables missing a sidecar entry, and unmapped section names.
 *
 * @param array<string, array{section: string, devDefault: ?string, prodExample: ?string}> $vars
 * @param array<string, array<string, true>> $bindings
 * @param list<string> $missingSidecar
 * @param array<string, true> $unmappedSections
 */
function reportDrift(array $vars, array $bindings, array $missingSidecar, array $unmappedSections): void
{
    $undefinedBindings = [];
    foreach ($bindings as $name => $_) {
        $v = $vars[$name] ?? null;
        if ($v === null || ($v['devDefault'] === null && $v['prodExample'] === null)) {
            $undefinedBindings[] = $name;
        }
    }

    fwrite(STDERR, "--- gen-env-vars drift report ---\n");
    fwrite(STDERR, sprintf("variables: %d | config bindings: %d\n", count($vars), count($bindings)));

    if ($undefinedBindings !== []) {
        sort($undefinedBindings);
        fwrite(STDERR, "config env() bindings with NO value in .env or .env.example:\n");
        foreach ($undefinedBindings as $n) {
            fwrite(STDERR, "  - $n\n");
        }
    }
    if ($missingSidecar !== []) {
        sort($missingSidecar);
        fwrite(STDERR, "variables missing a sidecar entry (add to gen-env-vars-semantics.json):\n");
        foreach ($missingSidecar as $n) {
            fwrite(STDERR, "  - $n\n");
        }
    }
    if ($unmappedSections !== []) {
        fwrite(STDERR, "section names with no group mapping (add to SECTION_GROUP):\n");
        foreach (array_keys($unmappedSections) as $s) {
            fwrite(STDERR, "  - \"$s\"\n");
        }
    }
    if ($undefinedBindings === [] && $missingSidecar === [] && $unmappedSections === []) {
        fwrite(STDERR, "no drift.\n");
    }
    fwrite(STDERR, "---------------------------------\n");
}
