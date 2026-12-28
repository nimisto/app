<?php

declare(strict_types=1);

/**
 * Database-schema documentation generator.
 *
 * Regenerates the application-database table reference in
 * docs/architecture/02-database-schema.md directly from the LIVE schema of the
 * `nimisto_panel` connection (information_schema), so the doc can never drift
 * from the migrations again. The live schema is the source of truth and equals
 * the cumulative effect of migrations/*.
 *
 * What it derives from information_schema, per table: every column (type,
 * nullability, default, auto_increment, inline PK/UNIQUE/FK markers), the
 * primary key, secondary indexes, unique constraints, and foreign keys with
 * their ON DELETE rule.
 *
 * What it cannot derive lives in a committed sidecar,
 * tools/docs/db-schema-semantics.json (seeded once from the hand-written doc):
 * the human "Description" text for each column, the one-line purpose of each
 * table, the section grouping/order, and free-form notes. The generator weaves
 * these in; it never invents them.
 *
 * Partial generation: only the body between the GENERATED markers is replaced.
 * The conceptual header (overview, conventions) above the
 * marker and the entire PowerDNS section below it are preserved verbatim - the
 * PowerDNS backend is managed by PowerDNS itself and is absent from the dev DB,
 * so it stays hand-written.
 *
 * Excluded by design: framework bookkeeping tables (doctrine_migration_versions,
 * messenger_messages, sessions) - their schema is owned by Symfony/Doctrine, not
 * by the application domain.
 *
 * Usage (run inside the php container, from the app root):
 *   php tools/docs/gen-db-schema.php            # rewrite the doc in place
 *   php tools/docs/gen-db-schema.php --stdout    # print the doc to stdout, write nothing
 *   php tools/docs/gen-db-schema.php --check     # exit 1 if the doc is stale, write nothing
 *
 * Drift signalling: tables present in the DB but missing from the sidecar are
 * still emitted (under an "Other tables" section) and reported on STDERR;
 * sidecar tables missing from the DB, and columns with no description, are
 * reported on STDERR too. A non-empty drift report is informational, not a
 * failure - exit code is 0 unless generation itself fails.
 */

const EXCLUDED_TABLES = [
    'doctrine_migration_versions',
    'messenger_messages',
    'sessions',
];

const BEGIN_MARKER = '<!-- BEGIN GENERATED: db-schema - do not edit below; regenerate with tools/docs/gen-db-schema.php -->';
const END_MARKER = '<!-- END GENERATED -->';

const APP_DB_ANCHOR = '## Application Database: `nimisto_panel`';
const PDNS_ANCHOR = '## PowerDNS Database';

$appRoot = dirname(__DIR__, 2);
$docPath = $appRoot . '/docs/architecture/02-database-schema.md';
$sidecarPath = __DIR__ . '/db-schema-semantics.json';

$toStdout = in_array('--stdout', $argv, true);
$checkOnly = in_array('--check', $argv, true);

// --- Load sidecar ----------------------------------------------------------
$sidecarRaw = file_get_contents($sidecarPath);
if ($sidecarRaw === false) {
    fwrite(STDERR, "gen-db-schema: cannot read sidecar at $sidecarPath\n");
    exit(2);
}
/** @var array{sections: list<array{title: string, items: list<array{table?: string, prose?: string}>}>, tables: array<string, array{description: string, columns: array<string,string>, notes: list<string>}>} $sidecar */
$sidecar = json_decode($sidecarRaw, true, 512, JSON_THROW_ON_ERROR);

// --- Connect to the live schema -------------------------------------------
require $appRoot . '/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv($appRoot . '/.env');
$kernel = new App\Kernel($_SERVER['APP_ENV'] ?? 'dev', (bool) ($_SERVER['APP_DEBUG'] ?? true));
$kernel->boot();
/** @var Doctrine\DBAL\Connection $conn */
$conn = $kernel->getContainer()->get('doctrine.dbal.default_connection');
$db = $conn->getDatabase();

$schema = introspect($conn, (string) $db);

// --- Build the generated body ---------------------------------------------
[$body, $drift] = renderBody($schema, $sidecar);

// --- Splice into the doc ---------------------------------------------------
$doc = file_get_contents($docPath);
if ($doc === false) {
    fwrite(STDERR, "gen-db-schema: cannot read doc at $docPath\n");
    exit(2);
}

$markerBlock = BEGIN_MARKER . "\n\n" . $body . "\n" . END_MARKER;
$newDoc = splice($doc, $markerBlock);

if ($toStdout) {
    echo $newDoc;
} elseif ($checkOnly) {
    if ($newDoc !== $doc) {
        fwrite(STDERR, "gen-db-schema: doc is STALE - run `php tools/docs/gen-db-schema.php`\n");
        exit(1);
    }
    echo "gen-db-schema: up to date ({$drift['generated']} tables).\n";
} else {
    file_put_contents($docPath, $newDoc);
    fwrite(STDERR, "gen-db-schema: wrote " . realpath($docPath) . "\n");
}

// --- Drift report (STDERR) -------------------------------------------------
fwrite(STDERR, "\n--- drift report ---\n");
fwrite(STDERR, sprintf("tables generated: %d\n", $drift['generated']));
if ($drift['undocumented'] !== []) {
    fwrite(STDERR, "DB tables missing from sidecar (emitted under \"Other tables\"): "
        . implode(', ', $drift['undocumented']) . "\n");
}
if ($drift['missingFromDb'] !== []) {
    fwrite(STDERR, "sidecar tables missing from live DB (skipped): "
        . implode(', ', $drift['missingFromDb']) . "\n");
}
if ($drift['colsNoDesc'] !== []) {
    fwrite(STDERR, "columns with no description:\n");
    foreach ($drift['colsNoDesc'] as $t => $cols) {
        fwrite(STDERR, "  $t: " . implode(', ', $cols) . "\n");
    }
}
if ($drift['undocumented'] === [] && $drift['missingFromDb'] === [] && $drift['colsNoDesc'] === []) {
    fwrite(STDERR, "no drift: doc and live schema agree.\n");
}

exit(0);

// ===========================================================================

/**
 * Read the full structure of every non-excluded base table in the schema.
 *
 * @return array<string, array{
 *     columns: list<array{name: string, type: string, nullable: bool, default: string|null, extra: string, key: string}>,
 *     pk: list<string>,
 *     uniques: list<array{name: string, cols: list<string>}>,
 *     indexes: list<array{name: string, cols: list<string>}>,
 *     fks: array<string, array{table: string, col: string, onDelete: string}>
 * }> table name => structure
 */
function introspect(Doctrine\DBAL\Connection $conn, string $db): array
{
    $tableNames = $conn->fetchFirstColumn(
        'SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?
         ORDER BY TABLE_NAME',
        [$db, 'BASE TABLE']
    );

    $columns = $conn->fetchAllAssociative(
        'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_KEY, ORDINAL_POSITION
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ?
         ORDER BY TABLE_NAME, ORDINAL_POSITION',
        [$db]
    );

    $stats = $conn->fetchAllAssociative(
        'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = ?
         ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
        [$db]
    );

    $fkRows = $conn->fetchAllAssociative(
        'SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
         FROM information_schema.KEY_COLUMN_USAGE k
         JOIN information_schema.REFERENTIAL_CONSTRAINTS r
           ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL
         ORDER BY k.TABLE_NAME, k.ORDINAL_POSITION',
        [$db]
    );

    $schema = [];
    foreach ($tableNames as $t) {
        if (in_array($t, EXCLUDED_TABLES, true)) {
            continue;
        }
        $schema[$t] = ['columns' => [], 'pk' => [], 'uniques' => [], 'indexes' => [], 'fks' => []];
    }

    foreach ($columns as $c) {
        $t = $c['TABLE_NAME'];
        if (!isset($schema[$t])) {
            continue;
        }
        $schema[$t]['columns'][] = [
            'name' => $c['COLUMN_NAME'],
            'type' => $c['COLUMN_TYPE'],
            'nullable' => $c['IS_NULLABLE'] === 'YES',
            'default' => $c['COLUMN_DEFAULT'],
            'extra' => (string) $c['EXTRA'],
            'key' => (string) $c['COLUMN_KEY'],
        ];
    }

    // Foreign keys: keyed by local column.
    foreach ($fkRows as $f) {
        $t = $f['TABLE_NAME'];
        if (!isset($schema[$t])) {
            continue;
        }
        $schema[$t]['fks'][$f['COLUMN_NAME']] = [
            'table' => $f['REFERENCED_TABLE_NAME'],
            'col' => $f['REFERENCED_COLUMN_NAME'],
            'onDelete' => (string) $f['DELETE_RULE'],
        ];
    }

    // Indexes: gather columns per index, then classify.
    $byIndex = [];
    foreach ($stats as $s) {
        $t = $s['TABLE_NAME'];
        if (!isset($schema[$t])) {
            continue;
        }
        $key = $t . "\0" . $s['INDEX_NAME'];
        if (!isset($byIndex[$key])) {
            $byIndex[$key] = [
                'table' => $t,
                'name' => $s['INDEX_NAME'],
                'unique' => ((int) $s['NON_UNIQUE']) === 0,
                'cols' => [],
            ];
        }
        $col = $s['COLUMN_NAME'];
        if ($s['SUB_PART'] !== null) {
            $col .= '(' . $s['SUB_PART'] . ')';
        }
        $byIndex[$key]['cols'][] = $col;
    }

    foreach ($byIndex as $idx) {
        $t = $idx['table'];
        if ($idx['name'] === 'PRIMARY') {
            $schema[$t]['pk'] = $idx['cols'];
            continue;
        }
        if ($idx['unique']) {
            $schema[$t]['uniques'][] = ['name' => $idx['name'], 'cols' => $idx['cols']];
        } else {
            $schema[$t]['indexes'][] = ['name' => $idx['name'], 'cols' => $idx['cols']];
        }
    }

    return $schema;
}

/**
 * Render the full generated body (all sections + tables) and collect drift.
 *
 * @param array<string, array{columns: list<array<string,mixed>>, pk: list<string>, uniques: list<array{name:string,cols:list<string>}>, indexes: list<array{name:string,cols:list<string>}>, fks: array<string,array{table:string,col:string,onDelete:string}>}> $schema
 * @param array{sections: list<array{title:string, items:list<array{table?:string, prose?:string}>}>, tables: array<string,array{description:string, columns:array<string,string>, notes:list<string>}>} $sidecar
 * @return array{0: string, 1: array{generated:int, undocumented:list<string>, missingFromDb:list<string>, colsNoDesc:array<string,list<string>>}}
 */
function renderBody(array $schema, array $sidecar): array
{
    $out = [];
    $out[] = '_This section is generated from the live `nimisto_panel` schema by `tools/docs/gen-db-schema.php`.'
        . ' Do not edit it by hand. Per-column descriptions, table summaries, section grouping and notes'
        . ' come from the committed sidecar `tools/docs/db-schema-semantics.json`._';

    $drift = ['generated' => 0, 'undocumented' => [], 'missingFromDb' => [], 'colsNoDesc' => []];
    $emitted = [];

    foreach ($sidecar['sections'] as $section) {
        $out[] = '';
        $out[] = '### ' . $section['title'];

        foreach ($section['items'] as $item) {
            if (isset($item['prose'])) {
                $out[] = '';
                $out[] = $item['prose'];
                continue;
            }
            $t = $item['table'] ?? '';
            if (!isset($schema[$t])) {
                $drift['missingFromDb'][] = $t;
                continue;
            }
            $meta = $sidecar['tables'][$t] ?? ['description' => '', 'columns' => [], 'notes' => []];
            [$block, $noDesc] = renderTable($t, $schema[$t], $meta);
            $out[] = '';
            $out[] = $block;
            $emitted[$t] = true;
            $drift['generated']++;
            if ($noDesc !== []) {
                $drift['colsNoDesc'][$t] = $noDesc;
            }
        }
    }

    // Tables in the DB that no sidecar section references.
    $orphans = array_values(array_filter(
        array_keys($schema),
        static fn (string $t): bool => !isset($emitted[$t])
    ));
    sort($orphans);
    if ($orphans !== []) {
        $drift['undocumented'] = $orphans;
        $out[] = '';
        $out[] = '### Other tables';
        $out[] = '';
        $out[] = '_Present in the live schema but not yet described in the sidecar. Add a section entry and'
            . ' descriptions in `tools/docs/db-schema-semantics.json`._';
        foreach ($orphans as $t) {
            $meta = $sidecar['tables'][$t] ?? ['description' => '', 'columns' => [], 'notes' => []];
            [$block, $noDesc] = renderTable($t, $schema[$t], $meta);
            $out[] = '';
            $out[] = $block;
            $drift['generated']++;
            if ($noDesc !== []) {
                $drift['colsNoDesc'][$t] = $noDesc;
            }
        }
    }

    return [implode("\n", $out) . "\n", $drift];
}

/**
 * Render one table: heading, summary, column table, structural lines, notes.
 *
 * @param array{columns: list<array<string,mixed>>, pk: list<string>, uniques: list<array{name:string,cols:list<string>}>, indexes: list<array{name:string,cols:list<string>}>, fks: array<string,array{table:string,col:string,onDelete:string}>} $struct
 * @param array{description: string, columns: array<string,string>, notes: list<string>} $meta
 * @return array{0: string, 1: list<string>} rendered block, and the names of columns that had no description
 */
function renderTable(string $name, array $struct, array $meta): array
{
    $pk = $struct['pk'];
    $singlePk = count($pk) === 1 ? $pk[0] : null;

    $lines = [];
    $lines[] = '#### `' . $name . '`';
    if (($meta['description'] ?? '') !== '') {
        $lines[] = '';
        $lines[] = $meta['description'];
    }
    $lines[] = '';
    $lines[] = '| Column | Type | Description |';
    $lines[] = '|--------|------|-------------|';

    $noDesc = [];
    foreach ($struct['columns'] as $col) {
        $cname = $col['name'];
        $typeCell = buildTypeCell($col, $struct['fks'][$cname] ?? null, $singlePk);
        $desc = $meta['columns'][$cname] ?? '';
        if ($desc === '') {
            $noDesc[] = $cname;
        }
        $lines[] = '| ' . $cname . ' | ' . $typeCell . ' | ' . $desc . ' |';
    }

    // Structural lines.
    if (count($pk) > 1) {
        $lines[] = '';
        $lines[] = '**Primary key**: (' . implode(', ', $pk) . ')';
    }
    foreach ($struct['uniques'] as $u) {
        if (count($u['cols']) > 1) {
            $lines[] = '';
            $lines[] = '**Unique constraint**: (' . implode(', ', $u['cols']) . ')';
        }
    }
    if ($struct['indexes'] !== []) {
        $parts = [];
        foreach ($struct['indexes'] as $idx) {
            $parts[] = formatIndex($idx);
        }
        $lines[] = '';
        $lines[] = '**Indexes**: ' . implode(', ', $parts);
    }

    foreach ($meta['notes'] ?? [] as $note) {
        $lines[] = '';
        $lines[] = $note;
    }

    return [implode("\n", $lines), $noDesc];
}

/**
 * Compose the inline "Type" cell: canonical type plus PK/AI/UNIQUE/FK/NULL/DEFAULT.
 *
 * @param array{name:string, type:string, nullable:bool, default:string|null, extra:string, key:string} $col
 * @param array{table:string, col:string, onDelete:string}|null $fk
 * @param string|null $singlePk the column name when the PK is single-column, else null
 */
function buildTypeCell(array $col, ?array $fk, ?string $singlePk): string
{
    $parts = [formatType($col['type'])];

    if ($singlePk !== null && $col['name'] === $singlePk) {
        $parts[] = 'PK';
    }
    if (stripos($col['extra'], 'auto_increment') !== false) {
        $parts[] = 'AI';
    }
    if ($col['key'] === 'UNI') {
        $parts[] = 'UNIQUE';
    }
    if ($fk !== null) {
        $ref = 'FK(' . $fk['table'] . '.' . $fk['col'] . ')';
        if (!in_array($fk['onDelete'], ['NO ACTION', ''], true)) {
            $ref .= ' ON DELETE ' . $fk['onDelete'];
        }
        $parts[] = $ref;
    }
    if ($col['nullable']) {
        $parts[] = 'NULL';
    }
    $default = formatDefault($col['type'], $col['default'], $col['extra']);
    if ($default !== null) {
        $parts[] = 'DEFAULT ' . $default;
    }

    return implode(', ', $parts);
}

/**
 * Canonicalise a COLUMN_TYPE: uppercase the type keyword while preserving
 * enum/set value literals verbatim.
 */
function formatType(string $columnType): string
{
    if (preg_match('/^(enum|set)\((.*)\)$/is', $columnType, $m) === 1) {
        return strtoupper($m[1]) . '(' . $m[2] . ')';
    }
    return strtoupper($columnType);
}

/**
 * Format a COLUMN_DEFAULT for display, or null when the column has no default.
 *
 * Handles MySQL 8 quirks: CURRENT_TIMESTAMP (+ ON UPDATE), the charset-introducer
 * form for expression defaults (`_utf8mb4'[]'` -> `'[]'`), numeric literals
 * (unquoted) and string/enum literals (quoted).
 */
function formatDefault(string $columnType, ?string $default, string $extra): ?string
{
    if ($default === null) {
        return null;
    }

    if (stripos($default, 'current_timestamp') !== false) {
        $s = 'CURRENT_TIMESTAMP';
        if (stripos($extra, 'on update current_timestamp') !== false) {
            $s .= ' ON UPDATE CURRENT_TIMESTAMP';
        }
        return $s;
    }

    // Charset-introducer expression default, e.g. _utf8mb4'[]' or _utf8mb4\'[]\'.
    if (preg_match("/^_[a-zA-Z0-9]+(.*)$/s", $default, $m) === 1 && str_contains($default, "'")) {
        $v = str_replace(["\\'", '\\\\'], ["'", '\\'], $m[1]);
        return $v;
    }

    if (isNumericType($columnType)) {
        return $default;
    }

    return "'" . $default . "'";
}

/**
 * Whether a COLUMN_TYPE is a numeric type (so its default needs no quotes).
 */
function isNumericType(string $columnType): bool
{
    return preg_match('/^(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|bit)\b/i', $columnType) === 1;
}

/**
 * Format one secondary index as "name (cols)", collapsing to "(col)" when the
 * index name merely repeats its single column.
 *
 * @param array{name: string, cols: list<string>} $idx
 */
function formatIndex(array $idx): string
{
    $cols = '(' . implode(', ', $idx['cols']) . ')';
    if (count($idx['cols']) === 1 && $idx['name'] === $idx['cols'][0]) {
        return $cols;
    }
    return $idx['name'] . ' ' . $cols;
}

/**
 * Splice the marker block into the doc: replace between existing markers, or -
 * on first run - between the application-DB heading and the PowerDNS heading.
 */
function splice(string $doc, string $markerBlock): string
{
    $beginPos = strpos($doc, BEGIN_MARKER);
    $endPos = strpos($doc, END_MARKER);

    if ($beginPos !== false && $endPos !== false) {
        $pre = substr($doc, 0, $beginPos);
        $post = substr($doc, $endPos + strlen(END_MARKER));
        return $pre . $markerBlock . $post;
    }

    // First run: locate the anchors.
    $appPos = strpos($doc, APP_DB_ANCHOR);
    $pdnsPos = strpos($doc, PDNS_ANCHOR);
    if ($appPos === false || $pdnsPos === false) {
        fwrite(STDERR, "gen-db-schema: could not locate section anchors in the doc\n");
        exit(2);
    }
    $appLineEnd = strpos($doc, "\n", $appPos);
    $appLineEnd = $appLineEnd === false ? strlen($doc) : $appLineEnd;

    $pre = substr($doc, 0, $appLineEnd) . "\n\n";
    $post = "\n\n---\n\n" . substr($doc, $pdnsPos);
    return $pre . $markerBlock . $post;
}
