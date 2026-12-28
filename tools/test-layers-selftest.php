<?php

declare(strict_types=1);

/**
 * Proves that tools/test-layers.php still detects what it claims to detect.
 *
 * A guard that gates every change and can pass while detecting nothing is worse
 * than no guard, because it is trusted. Both failure modes have already
 * happened here, in one afternoon: the `Process::fromShellCommandline()` branch
 * compared `::` to a string and could never fire, while the commit message said
 * it did; and an import helper's regex escaping collapsed so that it resolved
 * nothing and the guard reported a clean tree over a deliberately dirty one.
 * Neither showed up as a failure - both showed up as silence.
 *
 * So this runs the real script against throwaway fixture projects and asserts
 * both directions. Dirty tree exits 1 and names the shape; **clean tree exits
 * 0**. The pair is the point: every positive case goes quiet on its own when the
 * guard is dead, so only "still fires" together with "still stays silent"
 * distinguishes a working guard from a broken one.
 *
 * **One shape per fixture file - do not put two in one.** `networkCalls()` keys
 * its findings by *what* is used rather than where, so a file using two shapes
 * that share a label reports only the first line. That is fine for a failure
 * message and fatal for this file: a working shape masks a broken one, which is
 * exactly how the static-factory bug survived its first negative control.
 *
 * Run via `composer test-layers:selftest`; part of `composer qa`, ahead of the
 * guard it checks. Needs no kernel, no database and no network - fixtures on
 * disk and a tokenizer.
 */

$guard = __DIR__ . '/test-layers.php';
if (!is_file($guard)) {
    fwrite(STDERR, "test-layers-selftest: cannot find {$guard}\n");
    exit(1);
}

$root = sys_get_temp_dir() . '/test-layers-selftest-' . getmypid();
register_shutdown_function(static fn () => removeTree($root));
removeTree($root);

/**
 * The fixture project the guard is pointed at: a minimal phpunit config with a
 * `unit` suite, plus two src classes for the cases that reach the network
 * through a constructed subject rather than directly.
 */
$fixtureFiles = [
    'phpunit.dist.xml' => <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <phpunit>
            <testsuites>
                <testsuite name="unit">
                    <directory>tests/Unit</directory>
                </testsuite>
            </testsuites>
        </phpunit>
        XML,
    'src/Service/Resolving.php' => <<<'PHP'
        <?php

        namespace App\Service;

        class Resolving
        {
            public function lookup(string $host): array
            {
                return dns_get_record($host, DNS_A) ?: [];
            }
        }
        PHP,
    'src/Service/Shelling.php' => <<<'PHP'
        <?php

        namespace App\Service;

        use Symfony\Component\Process\Process;

        class Shelling
        {
            public function probe(string $host): string
            {
                $process = new Process(['dig', $host]);
                $process->run();

                return $process->getOutput();
            }
        }
        PHP,
    'src/Service/Quiet.php' => <<<'PHP'
        <?php

        namespace App\Service;

        class Quiet
        {
            /** Mentions dns_get_record and shell_exec in prose only. */
            public function add(int $a, int $b): int
            {
                return $a + $b;
            }
        }
        PHP,
];

/**
 * Every case is one fixture test file: `dirty` must make the guard exit 1 with
 * `needle` in its report, `clean` must leave it at exit 0.
 *
 * @var array<int, array{name: string, verdict: string, needle?: string, body: string}> $cases
 */
$cases = [
    // --- the kernel contract, which came first -------------------------------
    [
        'name' => 'a test extending a kernel base class',
        'verdict' => 'dirty',
        'needle' => 'extends KernelTestCase',
        'body' => <<<'PHP'
            class SubjectTest extends KernelTestCase
            {
                public function testThing(): void
                {
                }
            }
            PHP,
    ],
    [
        'name' => 'a test booting the kernel itself',
        'verdict' => 'dirty',
        'needle' => 'boots the kernel directly',
        'body' => <<<'PHP'
            class SubjectTest extends TestCase
            {
                public function testThing(): void
                {
                    self::bootKernel();
                }
            }
            PHP,
    ],

    // --- every primitive the detector lists, asserted one by one ----------------
    // These prove the LIST IS HONOURED - that each name the guard claims to know
    // actually fires. They do NOT prove the list is complete: a category absent
    // from the detector is absent from any set derived from it. Completeness is
    // what a set derived from the requirements ("no kernel, no network, no
    // database" -> "how else does code reach the network?") is for, and that is
    // how the HTTP-client family below was found missing.
    [
        'name' => 'checkdnsrr() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses checkdnsrr()',
        'body' => testBody('checkdnsrr("example.com", "MX");'),
    ],
    [
        'name' => 'curl_exec() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses curl_exec()',
        'body' => testBody('curl_exec($h);'),
    ],
    [
        'name' => 'curl_init() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses curl_init()',
        'body' => testBody('curl_init("https://example.com");'),
    ],
    [
        'name' => 'fsockopen() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses fsockopen()',
        'body' => testBody('fsockopen("example.com", 80);'),
    ],
    [
        'name' => 'pfsockopen() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses pfsockopen()',
        'body' => testBody('pfsockopen("example.com", 80);'),
    ],
    [
        'name' => 'gethostbynamel() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses gethostbynamel()',
        'body' => testBody('gethostbynamel("example.com");'),
    ],
    [
        'name' => 'proc_open() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses proc_open()',
        'body' => testBody('proc_open("ls");'),
    ],
    [
        'name' => 'popen() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses popen()',
        'body' => testBody('popen("ls");'),
    ],
    [
        'name' => 'passthru() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses passthru()',
        'body' => testBody('passthru("ls");'),
    ],
    [
        'name' => 'system() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses system()',
        'body' => testBody('system("ls");'),
    ],
    [
        'name' => 'pg_connect() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'opens pg_connect()',
        'body' => testBody('pg_connect("dsn");'),
    ],
    [
        'name' => 'sqlsrv_connect() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'opens sqlsrv_connect()',
        'body' => testBody('sqlsrv_connect("dsn");'),
    ],
    [
        'name' => 'oci_connect() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'opens oci_connect()',
        'body' => testBody('oci_connect("dsn");'),
    ],

    // --- HTTP clients as classes, not function calls ---------------------------
    // Added after an acceptance run by a fourth project: the merged guard knew
    // curl_exec() but not the client objects, so a unit test issuing real
    // requests through one passed in silence. Three independent runs had gone
    // green on that hole, because none of their fixture sets covered the class
    // form - which is the argument for accepting a template against someone
    // else's fixtures rather than one's own.
    [
        'name' => 'HttpClient::create(), the static factory',
        'verdict' => 'dirty',
        'needle' => 'real HTTP client',
        'body' => testBody('HttpClient::create();', ['Symfony\\Component\\HttpClient\\HttpClient']),
    ],
    [
        'name' => 'new CurlHttpClient()',
        'verdict' => 'dirty',
        'needle' => 'CurlHttpClient',
        'body' => testBody('$c = new CurlHttpClient();', ['Symfony\\Component\\HttpClient\\CurlHttpClient']),
    ],
    [
        'name' => 'new NativeHttpClient()',
        'verdict' => 'dirty',
        'needle' => 'NativeHttpClient',
        'body' => testBody('$c = new NativeHttpClient();', ['Symfony\\Component\\HttpClient\\NativeHttpClient']),
    ],
    [
        'name' => 'new Psr18Client()',
        'verdict' => 'dirty',
        'needle' => 'Psr18Client',
        'body' => testBody('$c = new Psr18Client();', ['Symfony\\Component\\HttpClient\\Psr18Client']),
    ],
    [
        // The point of the whole family: this one must stay green, and the
        // green must mean "deliberately allowed", not "never heard of it".
        'name' => 'new MockHttpClient() is the supported seam, not a violation',
        'verdict' => 'clean',
        'body' => testBody('$c = new MockHttpClient();', ['Symfony\\Component\\HttpClient\\MockHttpClient']),
    ],

    // --- project-level exemptions ----------------------------------------------
    // Asserted rather than derived: the mechanism lives outside this file, so
    // nothing here would notice if it silently stopped being read.
    [
        'name' => 'an exempted file is allowed to reach the network',
        'verdict' => 'clean',
        'exempt' => true,
        'body' => testBody('$c = new CurlHttpClient();', ['Symfony\\Component\\HttpClient\\CurlHttpClient']),
    ],

    // --- the database contract ------------------------------------------------
    // Added when the third detector was merged in. The canon requires asserting
    // a property rather than deriving it from the design: at token level a
    // docblock naming PDO is prose "by construction", and that is exactly the
    // property which disappears silently at the next rewrite.
    [
        'name' => 'new PDO() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'opens a PDO connection',
        'body' => testBody('$c = new PDO("sqlite::memory:");'),
    ],
    [
        'name' => 'mysqli_connect() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'opens mysqli_connect()',
        'body' => testBody('mysqli_connect("localhost", "u", "p");'),
    ],
    [
        'name' => 'DriverManager::getConnection(), the static factory',
        'verdict' => 'dirty',
        'needle' => 'connection factory',
        'body' => testBody('DriverManager::getConnection([]);', ['Doctrine\\DBAL\\DriverManager']),
    ],
    [
        'name' => 'a database name in prose only is not a connection',
        'verdict' => 'clean',
        'body' => <<<'PHP'
            /** Mentions PDO and mysqli_connect in prose only. */
            class SubjectTest extends TestCase
            {
                // new PDO named here too
                public function testThing(): void
                {
                }
            }
            PHP,
    ],
    [
        'name' => 'a method call sharing a database primitive name is not one',
        'verdict' => 'clean',
        'body' => testBody('$this->pg_connect(); $connection->exec("SELECT 1");'),
    ],

    // --- PHP's own resolver and socket calls ----------------------------------
    [
        'name' => 'dns_get_record() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses dns_get_record()',
        'body' => testBody('dns_get_record("example.com", DNS_A);'),
    ],
    [
        'name' => 'gethostbyname() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses gethostbyname()',
        'body' => testBody('gethostbyname("example.com");'),
    ],
    [
        'name' => 'stream_socket_client() in the test itself',
        'verdict' => 'dirty',
        'needle' => 'uses stream_socket_client()',
        'body' => testBody('stream_socket_client("ssl://example.com:443");'),
    ],
    [
        'name' => 'file_get_contents() on an http(s) literal',
        'verdict' => 'dirty',
        'needle' => 'file_get_contents() on an http(s) URL',
        'body' => testBody('file_get_contents("https://example.com/");'),
    ],

    // --- subprocesses, in every spelling the tree could use -------------------
    [
        'name' => 'shell_exec()',
        'verdict' => 'dirty',
        'needle' => 'uses shell_exec()',
        'body' => testBody('shell_exec("dig example.com");'),
    ],
    [
        'name' => 'proc_open()',
        'verdict' => 'dirty',
        'needle' => 'uses proc_open()',
        'body' => testBody('$pipes = []; proc_open("dig", [], $pipes);'),
    ],
    [
        'name' => 'a backtick command',
        'verdict' => 'dirty',
        'needle' => 'a backtick shell command',
        'body' => testBody('$out = `dig example.com`;'),
    ],
    [
        'name' => 'new Process, plain import',
        'verdict' => 'dirty',
        'needle' => 'a Symfony Process (shells out)',
        'body' => testBody('(new Process(["dig"]))->run();', ['Symfony\Component\Process\Process']),
    ],
    [
        'name' => 'new Process, fully qualified',
        'verdict' => 'dirty',
        'needle' => 'a Symfony Process (shells out)',
        'body' => testBody('(new \Symfony\Component\Process\Process(["dig"]))->run();'),
    ],
    [
        'name' => 'new Process, aliased import',
        'verdict' => 'dirty',
        'needle' => 'a Symfony Process (shells out)',
        'body' => testBody('(new Proc(["dig"]))->run();', ['Symfony\Component\Process\Process as Proc']),
    ],
    [
        'name' => 'new Process, namespace-qualified import',
        'verdict' => 'dirty',
        'needle' => 'a Symfony Process (shells out)',
        'body' => testBody('(new Process\Process(["dig"]))->run();', ['Symfony\Component\Process']),
    ],
    [
        'name' => 'new PhpProcess, a shipped subclass',
        'verdict' => 'dirty',
        'needle' => 'a Symfony Process (shells out)',
        'body' => testBody('(new PhpProcess("<?php echo 1;"))->run();', ['Symfony\Component\Process\PhpProcess']),
    ],
    [
        // The branch that shipped broken: `::` is T_DOUBLE_COLON, an array
        // token, and comparing it to the string '::' matched nothing.
        'name' => 'Process::fromShellCommandline(), plain import',
        'verdict' => 'dirty',
        'needle' => 'a Symfony Process (shells out)',
        'body' => testBody('Process::fromShellCommandline("dig")->run();', ['Symfony\Component\Process\Process']),
    ],
    [
        'name' => 'Process::fromShellCommandline(), fully qualified',
        'verdict' => 'dirty',
        'needle' => 'a Symfony Process (shells out)',
        'body' => testBody('\Symfony\Component\Process\Process::fromShellCommandline("dig")->run();'),
    ],
    [
        'name' => 'Process::fromShellCommandline(), aliased import',
        'verdict' => 'dirty',
        'needle' => 'a Symfony Process (shells out)',
        'body' => testBody('Proc::fromShellCommandline("dig")->run();', ['Symfony\Component\Process\Process as Proc']),
    ],

    // --- one level of indirection: what the test constructs -------------------
    [
        'name' => 'a constructed subject that resolves',
        'verdict' => 'dirty',
        'needle' => 'constructs Resolving',
        'body' => testBody('(new Resolving())->lookup("example.com");', ['App\Service\Resolving']),
    ],
    [
        'name' => 'a constructed subject that shells out',
        'verdict' => 'dirty',
        'needle' => 'constructs Shelling',
        'body' => testBody('(new Shelling())->probe("example.com");', ['App\Service\Shelling']),
    ],

    // --- the true negatives ---------------------------------------------------
    [
        // The case that catches a guard which has stopped resolving anything:
        // when it is dead, every positive above goes quiet too, and only this
        // one still agreeing tells the two apart.
        'name' => 'a clean tree stays silent',
        'verdict' => 'clean',
        'body' => testBody('$this->assertSame(2, 1 + 1);'),
    ],
    [
        'name' => 'file_get_contents() on a local path is not a network call',
        'verdict' => 'clean',
        'body' => testBody('file_get_contents(__FILE__);'),
    ],
    [
        'name' => 'a mocked network-capable collaborator is not constructed',
        'verdict' => 'clean',
        'body' => testBody('$this->createMock(Resolving::class);', ['App\Service\Resolving']),
    ],
    [
        'name' => 'a primitive named only in prose is not a call',
        'verdict' => 'clean',
        'body' => testBody('(new Quiet())->add(1, 2); // dns_get_record and shell_exec named here', ['App\Service\Quiet']),
    ],
    [
        'name' => 'a method call that shares a primitive name is not one',
        'verdict' => 'clean',
        'body' => testBody('$connection = null; $connection?->exec("SELECT 1");'),
    ],
];

/**
 * Wraps one statement in the smallest test class the guard will look at.
 *
 * @param list<string> $imports `use` statements the shape needs, without the keyword
 */
function testBody(string $statement, array $imports = []): string
{
    $useLines = '';
    foreach ($imports as $import) {
        $useLines .= "use {$import};\n";
    }

    return <<<PHP
        {$useLines}
        class SubjectTest extends TestCase
        {
            public function testThing(): void
            {
                {$statement}
            }
        }
        PHP;
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($path);
}

function writeFile(string $path, string $contents): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
        fwrite(STDERR, "test-layers-selftest: cannot create {$directory}\n");
        exit(1);
    }
    file_put_contents($path, $contents);
}

echo "# test-layers self-check\n\n";
echo "Runs tools/test-layers.php against fixture projects: each dirty one must fail\n";
echo "and name the shape, each clean one must pass. One shape per fixture - see the\n";
echo "docblock for why two in a file can hide a broken check.\n\n";

foreach ($fixtureFiles as $relative => $contents) {
    writeFile($root . '/' . $relative, $contents . "\n");
}

$failures = [];
foreach ($cases as $case) {
    // Rewrite the single test file each time: the fixture holds one shape.
    $testFile = $root . '/tests/Unit/SubjectTest.php';
    writeFile($testFile, "<?php\n\nnamespace App\\Tests\\Unit;\n\nuse PHPUnit\\Framework\\TestCase;\nuse Symfony\\Bundle\\FrameworkBundle\\Test\\KernelTestCase;\n" . $case['body'] . "\n");

    // A case may declare the fixture exempt, to prove the project-level exemption
    // file is actually read. Written and removed per case so it leaks into no other.
    $exemptFile = $root . '/tools/test-layers-exempt.php';
    if ($case['exempt'] ?? false) {
        writeFile($exemptFile, "<?php\n\nreturn ['tests/Unit/SubjectTest.php' => 'declared safe by the selftest'];\n");
    }

    $output = [];
    $status = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($guard) . ' ' . escapeshellarg($root) . ' 2>&1', $output, $status);
    $report = implode("\n", $output);

    $expectedStatus = $case['verdict'] === 'dirty' ? 1 : 0;
    $ok = $status === $expectedStatus;

    if ($ok && $case['verdict'] === 'dirty') {
        $ok = str_contains($report, $case['needle'] ?? '');
    }

    printf("  %-4s %s\n", $ok ? 'ok' : 'FAIL', $case['name']);

    if (!$ok) {
        $failures[] = [
            'name' => $case['name'],
            'expected' => $case['verdict'] === 'dirty'
                ? "exit 1 naming \"{$case['needle']}\""
                : 'exit 0',
            'actual' => "exit {$status}" . ($report === '' ? ', no output' : ":\n      " . str_replace("\n", "\n      ", $report)),
        ];
    }

    unlink($testFile);
    if (is_file($exemptFile)) {
        unlink($exemptFile);
    }
}

if ($failures !== []) {
    fwrite(STDERR, "\ntest-layers-selftest - the guard no longer behaves as documented:\n");
    foreach ($failures as $failure) {
        fwrite(STDERR, "\n  {$failure['name']}\n");
        fwrite(STDERR, "    expected: {$failure['expected']}\n");
        fwrite(STDERR, "    actual:   {$failure['actual']}\n");
    }
    fwrite(STDERR, "\nA failing positive means the guard stopped detecting that shape; a failing\n");
    fwrite(STDERR, "negative means it now reports something harmless. If every positive fails at\n");
    fwrite(STDERR, "once, suspect the guard's name resolution rather than the shapes.\n");
    fwrite(STDERR, "Fix tools/test-layers.php - never delete the case that caught it.\n");
    exit(1);
}

printf("\nOK - %d cases, the guard fires on each shape and stays silent on a clean tree.\n", count($cases));
exit(0);
