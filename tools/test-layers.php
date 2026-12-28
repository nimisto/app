<?php

declare(strict_types=1);

/**
 * Guards the unit/integration split declared in the PHPUnit config.
 *
 * The `unit` suite promises a fast layer: no framework kernel, no database, no
 * network, budget under 10 seconds. That promise decays silently – a new
 * test extending KernelTestCase lands in tests/Service/ and the layer quietly starts
 * booting Symfony. This script fails the moment that happens, so the split stays real
 * instead of drifting back into one undifferentiated pile.
 *
 * It checks two things, because the layer had drifted on both:
 *
 * 1. **No kernel** – no test in the suite extends a kernel-backed base class or
 *    boots the kernel itself.
 * 2. **No network** – no test in the suite constructs a class that reaches the
 *    network, and none reaches it itself. This was added after the suite was
 *    measured making live calls on every run: eight DNSBL operators, Google's
 *    resolver, a TLS handshake and two
 *    `gethostbyname()` lookups behind the webhook SSRF guard. A layer whose
 *    duration depends on Spamhaus has no budget it can be inside of, and the
 *    gate every change must pass went red whenever one of them was down.
 *
 *    "Reaches the network" covers a **subprocess** too, not just PHP's own
 *    resolver and socket calls: two services in this codebase get out by
 *    running `dig`, so a check that only knew about `dns_get_record` would
 *    guard one door and leave the other open. A subprocess is opaque – the
 *    guard cannot read what the child will do – so the rule is that the fast
 *    layer forks nothing, and a legitimate case is a declared exemption. That
 *    is not a loss: a test that shells out is environment-dependent and slow,
 *    which is the same family of problem the layer exists to keep out.
 *
 * The network check reads **one level**: the classes a test constructs with
 * `new`, resolved through its own `use App\…` imports. Not what it mocks – a
 * PHPUnit double cannot reach the network – and not the whole dependency graph,
 * which would be more thorough and less trustworthy. One level catches every
 * case that was actually measured and stays explainable when it fires.
 *
 * Exemptions are declared in the project's tools/test-layers-exempt.php, never
 * narrow a pattern until a finding disappears.
 *
 * **Changing what this detects means adding a case to the self-check.**
 * `tools/test-layers-selftest.php` runs this script against fixture projects and
 * requires each shape to fire and a clean tree to stay silent. It exists because
 * this file has twice passed while detecting nothing - a branch comparing `::`
 * to a string, and an import helper whose escaping collapsed - and neither
 * showed up as a failure, only as silence.
 *
 * Run via `composer test-layers`; part of `composer qa` and the Stop gate, where
 * the self-check runs immediately ahead of it.
 */

/**
 * Functions that make the process talk to the network. `file_get_contents` is
 * handled separately: it is only a network call when its first argument is an
 * http(s) literal.
 */
const NETWORK_PRIMITIVES = [
    'dns_get_record',
    'gethostbyname',
    'gethostbynamel',
    'checkdnsrr',
    'fsockopen',
    'pfsockopen',
    'stream_socket_client',
    'curl_init',
    'curl_exec',
];

/**
 * Functions that hand the work to a child process. Flagged wherever they
 * appear, because the guard cannot see what the child does and two services
 * here use exactly this route to reach a nameserver.
 *
 * Only the plain-function form counts: `$connection->exec()` (Doctrine DBAL)
 * and `Foo::system()` are method calls and are skipped, as they are for the
 * network primitives above.
 */
const PROCESS_PRIMITIVES = [
    'proc_open',
    'popen',
    'exec',
    'shell_exec',
    'passthru',
    'system',
];

/**
 * HTTP clients that really talk to the network, as classes rather than function
 * calls. A layer can reach a remote API or a resolver without touching curl_exec()
 * once - through a client object - which is how this condition gets violated in
 * practice. Resolved through the file's imports, like PROCESS_CLASSES.
 *
 * **MockHttpClient is deliberately absent**: it is the supported way for the
 * fast layer to exercise HTTP, and listing it would forbid the very seam the
 * layer is supposed to use. Its exclusion is asserted by a fixture, not left
 * to follow from the list - a property that "falls out of the design" is the
 * one that disappears silently at the next rewrite.
 */
const NETWORK_CLASSES = [
    'Symfony\\Component\\HttpClient\\HttpClient',        // static factory: HttpClient::create()
    'Symfony\\Component\\HttpClient\\CurlHttpClient',
    'Symfony\\Component\\HttpClient\\NativeHttpClient',
    'Symfony\\Component\\HttpClient\\AmpHttpClient',
    'Symfony\\Component\\HttpClient\\Psr18Client',
    'Symfony\\Component\\HttpClient\\HttplugClient',
];

/**
 * Symfony's process-running classes, resolved through the file's imports so an
 * alias (`use ... as Proc`) or a namespace-qualified spelling
 * (`use Symfony\Component\Process; new Process\Process(...)`) is read the same
 * as the plain one.
 *
 * **Out of scope, deliberately:** a project subclass or wrapper of these. The
 * guard reads one level and only what it can name; chasing inheritance through
 * vendor would be more thorough and less trustworthy, which is the same call
 * made for the dependency graph. Grouped imports (`use A\{B, C};`) are not
 * parsed either - nothing here uses them.
 */
const PROCESS_CLASSES = [
    'Symfony\\Component\\Process\\Process',
    'Symfony\\Component\\Process\\PhpProcess',
    'Symfony\\Component\\Process\\PhpSubprocess',
];

/**
 * Functions that open a database connection directly, without the framework.
 * The kernel contract above catches tests that boot Symfony and get a
 * connection that way; these catch the ones that bypass it entirely, which is
 * why the assumption "the database only arrives with the kernel" is unsafe.
 */
const DATABASE_PRIMITIVES = [
    'mysqli_connect',
    'mysqli_real_connect',
    'pg_connect',
    'pg_pconnect',
    'sqlsrv_connect',
    'oci_connect',
    'oci_pconnect',
];

/** Classes whose construction opens a connection. Resolved through imports, as PROCESS_CLASSES are. */
const DATABASE_CLASSES = [
    'PDO',
    'mysqli',
    'SQLite3',
    'Doctrine\\DBAL\\Connection',
];

/** Static factories for the same thing: `DriverManager::getConnection(...)`. */
const DATABASE_FACTORIES = [
    'Doctrine\\DBAL\\DriverManager',
];

/**
 * Tests allowed to construct a network-capable class, each with the reason it
 * is safe.
 *
 * **An entry exempts the whole file, not the test that earned it.** Every reason
 * below is a claim about the tests in that file *today*; a test added tomorrow
 * inherits the exemption in silence, and nothing re-checks the claim. So re-read
 * the reason whenever the file grows, and prefer removing the entry outright by
 * giving the service the same injected-resolver seam the DNS tools took.
 */
// Exemptions live in the PROJECT, not here. This file is a verbatim copy of the
// canon template, so declaring an exemption inside it would fork the copy and cut
// the project off from future fixes - the exit the failure message used to suggest
// was structurally at odds with that rule.
//
// Create `tools/test-layers-exempt.php` returning a map of
// `relative/test/path.php => 'why this file is safe'`. It sits in the project's own
// diff, where a reviewer sees it, and the guard stays replaceable.
//
// **An entry exempts the whole file, not the test that earned it.** Every reason is
// a claim about that file *today*; a test added tomorrow inherits the exemption in
// silence. Re-read the reason whenever the file grows.

// Defaults to the app directory above tools/; pass another as the first argument
// to exercise the guard without installing it into a project first.
$appDir = $argv[1] ?? dirname(__DIR__);
$appDir = rtrim($appDir, '/');

$exemptFile = $appDir . '/tools/test-layers-exempt.php';
$exemptNetwork = is_file($exemptFile) ? (array) require $exemptFile : [];

// Symfony 7+/8 recipe ships phpunit.dist.xml; older projects have phpunit.xml.dist.
// Checking only one name silently reports "no layering" on a project that has it.
$configPath = null;
foreach (['phpunit.dist.xml', 'phpunit.xml.dist', 'phpunit.xml'] as $candidate) {
    if (is_file($appDir . '/' . $candidate)) {
        $configPath = $appDir . '/' . $candidate;
        break;
    }
}
if ($configPath === null) {
    fwrite(STDERR, "test-layers: no phpunit config found in {$appDir}\n");
    exit(1);
}

$xml = simplexml_load_file($configPath);
if ($xml === false) {
    fwrite(STDERR, "test-layers: cannot read {$configPath}\n");
    exit(1);
}

$unit = $xml->xpath('//testsuite[@name="unit"]');
if ($unit === false || $unit === []) {
    fwrite(STDERR, "test-layers: no <testsuite name=\"unit\"> in " . basename($configPath) . "\n");
    exit(1);
}
$unit = $unit[0];

$excluded = [];
foreach ($unit->exclude as $entry) {
    $excluded[$appDir . '/' . trim((string) $entry)] = true;
}

/**
 * Test classes rarely extend a framework class directly. A project base class
 * (`ApiWebTestCase extends WebTestCase`) boots the kernel once and every test
 * inherits it, so matching only the framework names undercounts badly – measured
 * on a live project: 60 files matched by name, 258 actually kernel-backed.
 *
 * So resolve the chain: seed with the framework classes, then repeatedly absorb
 * any class that extends something already known to be kernel-backed. Whatever a
 * project names its base class, it lands in the set.
 */
$kernelBases = ['WebTestCase' => true, 'KernelTestCase' => true, 'ApiTestCase' => true];

$allTestSources = [];
$treeRoot = $appDir . '/tests';
if (is_dir($treeRoot)) {
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($treeRoot, FilesystemIterator::SKIP_DOTS));
    foreach ($walk as $file) {
        if (str_ends_with($file->getPathname(), '.php')) {
            $allTestSources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }
    }
}

// Collect class => parent pairs once. The pattern is anchored to the start of a
// line and allows only declaration modifiers: a looser one also matches the word
// "class" inside a docblock ("base class for API tests"), which poisons the set
// with tokens like "for" while the real base class goes unnoticed.
$declarations = [];
foreach ($allTestSources as $source) {
    if (preg_match_all('/^\s*(?:abstract\s+|final\s+|readonly\s+)*class\s+(\w+)\s+extends\s+(\w+)/m', $source, $all, PREG_SET_ORDER) > 0) {
        foreach ($all as $m) {
            $declarations[$m[1]] = $m[2];
        }
    }
}

// Transitive closure: keep absorbing classes whose parent is already known to be
// kernel-backed, until the set stops growing.
do {
    $grew = false;
    foreach ($declarations as $class => $parent) {
        if (isset($kernelBases[$parent]) && !isset($kernelBases[$class])) {
            $kernelBases[$class] = true;
            $grew = true;
        }
    }
} while ($grew);

$offenders = [];
$candidates = [];
foreach ($unit->directory as $entry) {
    $dir = $appDir . '/' . trim((string) $entry);
    if (!is_dir($dir)) {
        fwrite(STDERR, "test-layers: unit suite points at a missing directory: {$dir}\n");
        exit(1);
    }

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = $file->getPathname();
        if (!str_ends_with($path, 'Test.php') || isset($excluded[$path])) {
            continue;
        }

        $candidates[$path] = (string) file_get_contents($path);
    }
}

// Second detector: a test that boots the kernel itself without extending anything
// recognisable. Belt and braces – the chain above misses a class defined outside tests/.
foreach ($candidates as $path => $source) {
    $rel = substr($path, strlen($appDir) + 1);
    if (preg_match('/^\s*(?:abstract\s+|final\s+|readonly\s+)*class\s+\w+\s+extends\s+(\w+)/m', $source, $m) === 1 && isset($kernelBases[$m[1]])) {
        $offenders[] = $rel . ' (extends ' . $m[1] . ')';
        continue;
    }
    if (preg_match('/(?:self|static|parent)::(?:bootKernel|createClient|getContainer|createKernel)\s*\(/', $source) === 1) {
        $offenders[] = $rel . ' (boots the kernel directly)';
    }
}

/**
 * The next token that is not whitespace or a comment.
 *
 * @param  array<int, array{0: int, 1: string, 2: int}|string> $tokens
 * @return array{0: int, 1: string, 2: int}|string|null
 */
function nextSignificant(array $tokens, int $from, int $step = 1)
{
    for ($i = $from; isset($tokens[$i]); $i += $step) {
        if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return $tokens[$i];
    }

    return null;
}

/**
 * The ways a source file can reach the network, as a label the failure message
 * can print. Covers PHP's own resolver/socket calls, `file_get_contents()` on
 * an http(s) literal, and anything that starts a child process – a subprocess
 * is opaque, and two services here reach a nameserver by running `dig`.
 *
 * Reads tokens, not raw text: DnsResolver's own docblock names three primitives
 * and a text search would report every file that merely explains itself. Method
 * and static calls are skipped too – `$this->gethostbyname()` is not PHP's, and
 * `$connection->exec()` is Doctrine's.
 *
 * Keyed by what it uses, so the message names each way out once. That means a
 * file using the same route twice reports only the first line - fine for a
 * failure message, a trap for a negative control: exercise one shape per run,
 * or a broken check hides behind a working one that shares its label.
 *
 * @return array<string, int> what it uses => the first line it uses it on
 */
function networkCalls(string $source): array
{
    $tokens = token_get_all($source);
    $found = [];
    $imports = importMap($source);

    // Single-character tokens carry no line number of their own, so keep a
    // running one - the backtick below is such a token.
    $line = 1;
    $lineOf = [];
    foreach ($tokens as $i => $token) {
        $lineOf[$i] = is_array($token) ? $token[2] : $line;
        $line = $lineOf[$i] + substr_count(is_array($token) ? $token[1] : $token, "\n");
    }

    foreach ($tokens as $i => $token) {
        // PHP does not fold `cmd` into one token; the backtick arrives as a
        // bare character. It is shell_exec by another spelling.
        if ($token === '`') {
            $found['a backtick shell command'] ??= $lineOf[$i];
            continue;
        }

        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }

        $written = ltrim($token[1], '\\');
        $name = strtolower($written);
        $before = nextSignificant($tokens, $i - 1, -1);

        // `new Process(...)`, aliased or namespace-qualified or fully qualified:
        // a shell-out behind a class name. Only when this file really means
        // Symfony's - resolveClassName() is what decides that.
        if (is_array($before) && $before[0] === T_NEW) {
            $resolvedNew = resolveClassName($written, $imports);
            if (in_array($resolvedNew, PROCESS_CLASSES, true)) {
                $found['a Symfony Process (shells out)'] ??= $token[2];
            }
            if (in_array($resolvedNew, NETWORK_CLASSES, true)) {
                $short = substr($resolvedNew, strrpos($resolvedNew, '\\') + 1);
                $found["a {$short} (real HTTP client)"] ??= $token[2];
            }
            continue;
        }

        $isNetwork = in_array($name, NETWORK_PRIMITIVES, true);
        $isProcessCall = in_array($name, PROCESS_PRIMITIVES, true);

        // Process::fromShellCommandline() is the static factory for the same
        // thing. `::` is T_DOUBLE_COLON, an array token - comparing it to the
        // string '::' silently matched nothing and let this shape through.
        $resolvedStatic = resolveClassName($written, $imports);
        if (in_array($resolvedStatic, PROCESS_CLASSES, true) || in_array($resolvedStatic, NETWORK_CLASSES, true)) {
            $after = nextSignificant($tokens, $i + 1);
            if (is_array($after) && $after[0] === T_DOUBLE_COLON) {
                $short = substr($resolvedStatic, strrpos($resolvedStatic, '\\') + 1);
                $found[in_array($resolvedStatic, PROCESS_CLASSES, true)
                    ? 'a Symfony Process (shells out)'
                    : "{$short}::… (real HTTP client)"] ??= $token[2];
            }
            continue;
        }

        if (!$isNetwork && !$isProcessCall && $name !== 'file_get_contents') {
            continue;
        }

        if (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
            continue;
        }
        if (nextSignificant($tokens, $i + 1) !== '(') {
            continue;
        }

        if ($isNetwork || $isProcessCall) {
            $found[$name . '()'] ??= $token[2];
            continue;
        }

        // file_get_contents is only a network call on an http(s) literal. A
        // variable URL is not judged: guessing would be worse than silence.
        $argument = nextSignificant($tokens, $i + 2);
        if (is_array($argument) && $argument[0] === T_CONSTANT_ENCAPSED_STRING
            && preg_match('#^[\'"]https?://#i', $argument[1]) === 1) {
            $found['file_get_contents() on an http(s) URL'] ??= $token[2];
        }
    }

    return $found;
}

/**
 * The ways a source file can reach a database without the kernel. Same token
 * discipline as networkCalls(): a method call (`$conn->exec()`) is Doctrine's,
 * not PHP's, and a docblock naming PDO is prose.
 *
 * Keyed by what it uses, so the message names each way in once - with the same
 * consequence for fixtures: one shape per fixture, or a broken check hides
 * behind a working one sharing its label.
 *
 * @return array<string, int> what it uses => the first line it uses it on
 */
function databaseCalls(string $source): array
{
    $tokens = token_get_all($source);
    $imports = importMap($source);
    $found = [];

    foreach ($tokens as $i => $token) {
        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }

        $written = $token[1];
        $name = ltrim($written, '\\');
        $before = nextSignificant($tokens, $i - 1, -1);
        $resolved = resolveClassName($written, $imports);

        if (is_array($before) && $before[0] === T_NEW) {
            if (in_array($resolved, DATABASE_CLASSES, true)) {
                $found["a {$resolved} connection"] ??= $token[2];
            }
            continue;
        }

        if (in_array($resolved, DATABASE_FACTORIES, true)) {
            $after = nextSignificant($tokens, $i + 1);
            if (is_array($after) && $after[0] === T_DOUBLE_COLON) {
                $found["{$resolved} (connection factory)"] ??= $token[2];
            }
            continue;
        }

        if (!in_array($name, DATABASE_PRIMITIVES, true)) {
            continue;
        }
        if (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
            continue;
        }
        if (nextSignificant($tokens, $i + 1) !== '(') {
            continue;
        }

        $found[$name . '()'] ??= $token[2];
    }

    return $found;
}

/**
 * Class names a file instantiates with `new`, as written in the source.
 *
 * Deliberately not what it mocks: a PHPUnit double replaces every method, so it
 * cannot reach the network however network-capable the mocked class is.
 *
 * @return list<string>
 */
function constructedClasses(string $source): array
{
    $tokens = token_get_all($source);
    $classes = [];

    foreach ($tokens as $i => $token) {
        if (!is_array($token) || $token[0] !== T_NEW) {
            continue;
        }

        $name = nextSignificant($tokens, $i + 1);
        // `new class {...}` and `new $variable` name no class to resolve.
        if (is_array($name) && in_array($name[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $classes[] = $name[1];
        }
    }

    return array_values(array_unique($classes));
}

/**
 * Maps a class name as written in a test to the src/ file that defines it,
 * through the test's own imports. Returns null for anything outside src/ –
 * vendor classes, test doubles, PHP's own.
 *
 * @param array<string, string> $imports alias => fully-qualified name
 */
function srcFileFor(string $written, array $imports, string $appDir): ?string
{
    $fqcn = resolveClassName($written, $imports);

    if (!str_starts_with($fqcn, 'App\\')) {
        return null;
    }

    $path = $appDir . '/src/' . str_replace('\\', '/', substr($fqcn, 4)) . '.php';

    return is_file($path) ? $path : null;
}

/**
 * The file's class imports, keyed by the name the code actually writes: the last
 * segment normally, the alias when there is one.
 *
 * Read from tokens, not a regex. The regex version of this was written twice and
 * got its escaping wrong twice - a backslash that has to survive a heredoc, PHP's
 * single-quote rules and PCRE at once is a coin flip, and when it loses it
 * matches nothing and the guard cheerfully reports a clean tree. The tokenizer
 * has no such failure mode.
 *
 * Skipped, because they import no class: `use function` / `use const`, and a
 * closure's `use (...)`. Grouped `use A\{B, C};` is not parsed either, nor the
 * comma form `use A, B;` beyond its first name - see PROCESS_CLASSES for why
 * that limit is declared rather than fixed. A trait `use Foo;` in a class body
 * maps Foo to itself, which changes nothing.
 *
 * @return array<string, string> written name => fully-qualified name
 */
function importMap(string $source): array
{
    $tokens = token_get_all($source);
    $imports = [];

    foreach ($tokens as $i => $token) {
        if (!is_array($token) || $token[0] !== T_USE) {
            continue;
        }

        // Read the statement up to its terminator. `(` ends a closure's use-list
        // and `{` a grouped import; both import no class name we can key on.
        $parts = [];
        for ($j = $i + 1; isset($tokens[$j]); $j++) {
            $part = $tokens[$j];
            if ($part === ';' || $part === '(' || $part === '{' || $part === ',') {
                break;
            }
            if (is_array($part) && in_array($part[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $parts[] = is_array($part) ? $part[1] : $part;
        }

        if ($parts === [] || in_array(strtolower($parts[0]), ['function', 'const'], true)) {
            continue;
        }

        $fqcn = ltrim($parts[0], '\\');
        if ($fqcn === '') {
            continue;
        }

        $alias = (count($parts) >= 3 && strtolower($parts[1]) === 'as') ? $parts[2] : lastSegment($fqcn);
        $imports[$alias] = $fqcn;
    }

    return $imports;
}

/** The part of a namespaced name after the final separator. */
function lastSegment(string $fqcn): string
{
    $position = strrpos($fqcn, '\\');

    return $position === false ? $fqcn : substr($fqcn, $position + 1);
}

/**
 * Expands a class name as written into a fully-qualified one, through the file's
 * imports: a bare imported name, an alias, a namespace-qualified name whose
 * first segment is what was imported (`use Symfony\Component\Process;` then
 * `Process\Process`), or an already fully-qualified one.
 *
 * A name that matches no import comes back as written. Both callers compare the
 * result against a known list, so an unresolvable name simply does not match.
 *
 * @param array<string, string> $imports written name => fully-qualified name
 */
function resolveClassName(string $written, array $imports): string
{
    $name = ltrim($written, '\\');
    if (str_starts_with($written, '\\')) {
        return $name;
    }

    $separator = strpos($name, '\\');
    $head = $separator === false ? $name : substr($name, 0, $separator);

    if (!isset($imports[$head])) {
        return $name;
    }

    return $imports[$head] . ($separator === false ? '' : substr($name, $separator));
}

if ($offenders !== []) {
    sort($offenders);
    fwrite(STDERR, "test-layers – these tests need the kernel but sit in the fast `unit` suite:\n");
    foreach ($offenders as $offender) {
        fwrite(STDERR, "  - {$offender}\n");
    }
    fwrite(STDERR, "\nMove each out of the fast `unit` suite in " . basename($configPath) . ", or drop\n");
    fwrite(STDERR, "its kernel dependency so it really is a unit test. How to move depends on how\n");
    fwrite(STDERR, "this project layers its suites: relocate the file when the split is by\n");
    fwrite(STDERR, "directory, or add an <exclude> under `unit` plus a <file> under `integration`\n");
    fwrite(STDERR, "when the split is by explicit file lists.\n");
    exit(1);
}

/**
 * Second contract: no network. For each test in the suite, the classes it
 * constructs are resolved to src/ and searched for a network primitive; the
 * test file itself is searched too, so an inline `dns_get_record()` is caught
 * without a service to blame.
 */
$networkOffenders = [];
$srcCallCache = [];
foreach ($candidates as $path => $source) {
    $rel = substr($path, strlen($appDir) + 1);
    if (array_key_exists($rel, $exemptNetwork)) {
        continue;
    }

    foreach (networkCalls($source) as $primitive => $line) {
        $networkOffenders[] = "{$rel}:{$line} uses {$primitive} itself";
    }

    $imports = importMap($source);
    foreach (constructedClasses($source) as $written) {
        $srcFile = srcFileFor($written, $imports, $appDir);
        if ($srcFile === null) {
            continue;
        }

        $srcCallCache[$srcFile] ??= networkCalls((string) file_get_contents($srcFile));
        foreach ($srcCallCache[$srcFile] as $primitive => $line) {
            $srcRel = substr($srcFile, strlen($appDir) + 1);
            $networkOffenders[] = "{$rel} constructs {$written} – {$srcRel}:{$line} uses {$primitive}";
        }
    }
}

if ($networkOffenders !== []) {
    sort($networkOffenders);
    $networkOffenders = array_values(array_unique($networkOffenders));
    fwrite(STDERR, "test-layers – these tests can reach the network but sit in the fast `unit` suite:\n");
    foreach ($networkOffenders as $offender) {
        fwrite(STDERR, "  - {$offender}\n");
    }
    fwrite(STDERR, "\nThe fast layer must not depend on a resolver, a socket, a subprocess or a\n");
    fwrite(STDERR, "third-party API: it makes the suite slow, flaky and red whenever someone else\n");
    fwrite(STDERR, "is down. Two exits:\n");
    fwrite(STDERR, "  1. Put the call behind an injected seam and give the test a fake, so it\n");
    fwrite(STDERR, "     asserts the logic instead of the internet.\n");
    fwrite(STDERR, "  2. Move the test into the integration layer and tag it #[Group('network')]\n");
    fwrite(STDERR, "     when the live call is the point of the test - a purpose-built suite can\n");
    fwrite(STDERR, "     then include or exclude it by policy.\n");
    fwrite(STDERR, "If neither applies, declare the file in tools/test-layers-exempt.php with the\n");
    fwrite(STDERR, "reason it is safe - NOT in this file, which holds the rules, not the\n");
    fwrite(STDERR, "exceptions. Remember it exempts the whole file, not the one test that earned it.\n");
    fwrite(STDERR, "Do not narrow the primitive lists until the finding disappears.\n");
    exit(1);
}

/**
 * Third contract: no database. Mirrors the network pass - the test's own source
 * and the src/ classes it constructs are searched for a direct connection.
 *
 * The layer claims three conditions, and a guard checking two cannot tell "never
 * violated" from "never watched".
 */
$databaseOffenders = [];
$srcDbCache = [];
foreach ($candidates as $path => $source) {
    $rel = substr($path, strlen($appDir) + 1);

    foreach (databaseCalls($source) as $primitive => $line) {
        $databaseOffenders[] = "{$rel}:{$line} opens {$primitive} itself";
    }

    $imports = importMap($source);
    foreach (constructedClasses($source) as $written) {
        $srcFile = srcFileFor($written, $imports, $appDir);
        if ($srcFile === null) {
            continue;
        }

        $srcDbCache[$srcFile] ??= databaseCalls((string) file_get_contents($srcFile));
        foreach ($srcDbCache[$srcFile] as $primitive => $line) {
            $srcRel = substr($srcFile, strlen($appDir) + 1);
            $databaseOffenders[] = "{$rel} constructs {$written} – {$srcRel}:{$line} opens {$primitive}";
        }
    }
}

if ($databaseOffenders !== []) {
    sort($databaseOffenders);
    $databaseOffenders = array_values(array_unique($databaseOffenders));
    fwrite(STDERR, "test-layers – these tests reach a database but sit in the fast `unit` suite:\n");
    foreach ($databaseOffenders as $offender) {
        fwrite(STDERR, "  - {$offender}\n");
    }
    fwrite(STDERR, "\nThe fast layer must not need a running database: it makes the suite slow and\n");
    fwrite(STDERR, "unrunnable wherever the stack is not up. Either inject the connection and give\n");
    fwrite(STDERR, "the test a fake, or move the test into the integration layer where a database\n");
    fwrite(STDERR, "is declared and budgeted.\n");
    exit(1);
}

$count = 0;
foreach ($unit->directory as $entry) {
    $dir = $appDir . '/' . trim((string) $entry);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (str_ends_with($file->getPathname(), 'Test.php') && !isset($excluded[$file->getPathname()])) {
            $count++;
        }
    }
}

$exempt = count($exemptNetwork);
$note = $exempt > 0 ? " ({$exempt} declared network exemptions)" : '';
echo "test-layers – OK: {$count} test files in the fast `unit` suite; none boot the kernel, "
    . "reach the network or open a database{$note}.\n";
exit(0);
