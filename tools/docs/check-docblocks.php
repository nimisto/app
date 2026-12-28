<?php

declare(strict_types=1);

/**
 * Code-reference docblock-presence gate.
 *
 * Enforces the docblock standard documented in CONTRIBUTING.md ->
 * "Documentation": every non-deprecated class-like
 * (class / interface / trait / enum) in src/ carries a class-level docblock,
 * and every public method carries a method docblock. This is the CI/local
 * guard that keeps the generated API reference and the per-subsystem
 * narratives in docs/references/code/ from silently drifting.
 *
 * Scope of this check: docblock PRESENCE only. It deliberately does NOT
 * validate array-shape correctness in @param/@return - PHPStan (level 6)
 * already verifies array shapes and fails analysis on a wrong shape. This
 * script catches the complementary gap PHPStan cannot: a public symbol with
 * no docblock at all (so no contract prose, no @throws, no shape to verify).
 *
 * Method, not Reflection: the file is parsed with the PHP tokenizer, so it
 * never autoloads or boots the application. It runs unmodified in the CI
 * image (php:8.4-cli-alpine) with no extensions beyond the tokenizer and no
 * Composer dependencies - the same hermetic style as tools/i18n/*.php.
 *
 * Skipped by design:
 *   - Constructors (__construct) - pure dependency injection in this codebase,
 *     no contract prose to write.
 *   - Anything carrying @deprecated in its docblock.
 *   - Methods declared protected/private (the standard requires a docblock
 *     only when their logic is non-obvious - not machine-checkable, left to
 *     review). Inherited methods are checked once, on the class that declares
 *     them, not on every subclass.
 *   - The explicit ALLOW_LIST below (framework boilerplate, e.g. App\Kernel).
 *
 * Usage:
 *   php tools/docs/check-docblocks.php            # full report, exit 1 on gaps
 *   php tools/docs/check-docblocks.php --quiet     # single-line summary
 *
 * Exit code: 0 = every public symbol documented, 1 = gaps found.
 */

/**
 * Symbols intentionally exempt from the docblock requirement.
 *
 * Entries are either a fully-qualified class name (the whole class is
 * skipped - class docblock and all its methods) or a "Fqcn::method"
 * reference (only that method is skipped). Keep this list SHORT and
 * justified: every entry is a place the standard genuinely does not apply,
 * not a place documentation was skipped. The default posture is strict.
 */
const ALLOW_LIST = [
    // Symfony micro-kernel glue. Framework boilerplate (boot/configure
    // hooks), excluded from PHPStan too (see phpstan.neon excludePaths).
    'App\\Kernel',
];

/**
 * Framework-contract methods exempt from the docblock requirement, scoped by
 * the directory where the contract applies. These are interface methods whose
 * meaning is fixed by Symfony/Twig and whose body is a literal wiring map; the
 * real logic they wire (event handlers, Twig callbacks) is documented on those
 * targets, and the subsystem narrative carries the map. The scoping keeps the
 * exemption precise - a same-named method elsewhere (e.g. a domain
 * `validate()` in src/Service) is still required to be documented.
 *
 * @var array<string, list<string>> directory prefix => exempt method names
 */
const FRAMEWORK_CONTRACT_METHODS = [
    // Twig ExtensionInterface registration hooks (return TwigFilter/Function
    // lists wired to callbacks that are documented individually).
    'src/Twig/' => ['getFilters', 'getFunctions', 'getTests', 'getOperators'],
    // Symfony ConstraintValidatorInterface / Constraint contract methods.
    'src/Validator/' => [
        'validate', 'getTargets', 'validatedBy', 'getDefaultOption', 'getRequiredOptions',
    ],
];

/**
 * Trivial accessor name pattern. Applied only to the single ORM entity layer
 * (src/Entity/), where getters/setters restate the typed property and a
 * docblock would be purely tautological - the standard explicitly allows
 * exempting trivial DTO getters. Exception value-object accessors and service
 * methods are NOT covered: they carry meaning beyond the type and stay
 * required.
 */
const ENTITY_ACCESSOR_PATTERN = '/^(get|is|has|set|add|remove|with)[A-Z0-9]/';

const SRC_DIR = 'src';

/**
 * One missing-docblock finding.
 *
 * @phpstan-type Gap array{file: string, line: int, symbol: string, kind: string}
 */

$appRoot = dirname(__DIR__, 2);
$srcPath = $appRoot . '/' . SRC_DIR;

if (!is_dir($srcPath)) {
    fwrite(STDERR, "check-docblocks: src directory not found at $srcPath\n");
    exit(2);
}

$quiet = in_array('--quiet', $argv, true);

// Any non-flag arguments restrict the check to those files (used by the
// pre-commit hook to gate only the staged src/ files). Paths may be absolute
// or relative to the app root; files outside src/ or not present are ignored.
$explicitFiles = array_values(array_filter(
    array_slice($argv, 1),
    static fn (string $a): bool => !str_starts_with($a, '--')
));

$gaps = [];
$classesScanned = 0;
$methodsScanned = 0;

$files = [];
if ($explicitFiles !== []) {
    foreach ($explicitFiles as $arg) {
        $abs = str_starts_with($arg, '/') ? $arg : $appRoot . '/' . $arg;
        $real = realpath($abs);
        if ($real === false || !is_file($real) || !str_starts_with($real, $srcPath . '/')) {
            continue;
        }
        if (pathinfo($real, PATHINFO_EXTENSION) === 'php') {
            $files[] = $real;
        }
    }
} else {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcPath, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $fileInfo) {
        /** @var SplFileInfo $fileInfo */
        if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
            $files[] = $fileInfo->getPathname();
        }
    }
}
sort($files);

foreach ($files as $file) {
    $rel = SRC_DIR . '/' . ltrim(str_replace($srcPath, '', $file), '/');
    $code = file_get_contents($file);
    if ($code === false) {
        fwrite(STDERR, "check-docblocks: cannot read $file\n");
        exit(2);
    }

    $result = scanFile($code);
    if ($result === null) {
        // No top-level class-like declaration (e.g. a pure config/helper
        // file). Nothing to check.
        continue;
    }

    [$class, $methods] = $result;
    $fqcn = $class['fqcn'];

    if (in_array($fqcn, ALLOW_LIST, true)) {
        continue;
    }

    if (!isDeprecated($class['doc'])) {
        $classesScanned++;
        if ($class['doc'] === null) {
            $gaps[] = [
                'file' => $rel,
                'line' => $class['line'],
                'symbol' => $fqcn,
                'kind' => $class['kind'],
            ];
        }
    }

    foreach ($methods as $method) {
        if (!$method['public']) {
            continue;
        }
        if ($method['name'] === '__construct') {
            continue;
        }
        if (in_array($fqcn . '::' . $method['name'], ALLOW_LIST, true)) {
            continue;
        }
        if (isExemptByRule($rel, $method['name'])) {
            continue;
        }
        if (isDeprecated($method['doc'])) {
            continue;
        }
        $methodsScanned++;
        if ($method['doc'] === null) {
            $gaps[] = [
                'file' => $rel,
                'line' => $method['line'],
                'symbol' => $fqcn . '::' . $method['name'] . '()',
                'kind' => 'public method',
            ];
        }
    }
}

usort($gaps, static function (array $a, array $b): int {
    return [$a['file'], $a['line']] <=> [$b['file'], $b['line']];
});

if ($quiet) {
    printf(
        "docblocks: %d gap(s) across %d classes / %d public methods scanned\n",
        count($gaps),
        $classesScanned,
        $methodsScanned
    );
    exit($gaps === [] ? 0 : 1);
}

echo "# Docblock presence check (src/)\n\n";
echo "Standard: CONTRIBUTING.md -> \"Documentation\".\n";
echo "Checks docblock PRESENCE on every non-deprecated class-like and public method.\n";
echo "Array-shape correctness is verified separately by PHPStan (level 6).\n\n";

if ($gaps === []) {
    printf(
        "OK - %d classes and %d public methods all carry docblocks.\n",
        $classesScanned,
        $methodsScanned
    );
    exit(0);
}

echo "Missing docblocks:\n\n";
foreach ($gaps as $gap) {
    printf("  %s:%d - %s (%s)\n", $gap['file'], $gap['line'], $gap['symbol'], $gap['kind']);
}
echo "\n";
printf(
    "FAIL - %d symbol(s) without a docblock (%d classes / %d public methods scanned).\n",
    count($gaps),
    $classesScanned,
    $methodsScanned
);
echo "Fix: add a docblock per the standard, mark the symbol @deprecated, or - only\n";
echo "when the standard genuinely does not apply - add it to ALLOW_LIST in this script.\n";
exit(1);

// ============================================================
// Tokenizer

/**
 * Parse a PHP source string for its top-level class-like declaration and the
 * methods declared directly in its body.
 *
 * Brace depth is tracked so that methods of anonymous classes (`new class
 * {...}` inside a method body) are not mistaken for top-level methods. Curly
 * tokens opened by string interpolation (`"{$x}"`) are balanced too, so the
 * depth counter stays correct in files that interpolate.
 *
 * @param string $code PHP source of a single file
 * @return array{
 *     0: array{fqcn: string, name: string, kind: string, doc: string|null, line: int},
 *     1: list<array{name: string, public: bool, doc: string|null, line: int}>
 * }|null the declared class plus its top-level methods, or null when the file
 *         declares no top-level class-like symbol
 */
function scanFile(string $code): ?array
{
    $tokens = token_get_all($code);
    $n = count($tokens);

    $namespace = readNamespace($tokens);

    $depth = 0;
    $class = null;
    $classBodyDepth = null;
    $methods = [];

    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];

        if (is_array($t)) {
            $id = $t[0];

            if ($class === null
                && in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)
                && $depth === 0
                && !isAnonymousOrConst($tokens, $i)
            ) {
                $name = nextName($tokens, $i);
                if ($name !== null) {
                    $class = [
                        'fqcn' => $namespace !== '' ? $namespace . '\\' . $name : $name,
                        'name' => $name,
                        'kind' => kindWord($id),
                        'doc' => precedingDoc($tokens, $i)['doc'],
                        'line' => $t[2],
                    ];
                }
            }

            if ($id === T_FUNCTION && $class !== null && $depth === $classBodyDepth) {
                $name = functionName($tokens, $i);
                if ($name !== null) {
                    $info = precedingDoc($tokens, $i);
                    $methods[] = [
                        'name' => $name,
                        'public' => $info['public'],
                        'doc' => $info['doc'],
                        'line' => $t[2],
                    ];
                }
            }
        }

        // Brace depth. Increment on a block `{`, on T_CURLY_OPEN (`{$x}`) and
        // on T_DOLLAR_OPEN_CURLY_BRACES (`${x}`) so interpolation braces stay
        // balanced against their plain `}` close token.
        if ($t === '{'
            || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
        ) {
            $depth++;
            if ($class !== null && $classBodyDepth === null) {
                $classBodyDepth = $depth;
            }
        } elseif ($t === '}') {
            $depth--;
        }
    }

    if ($class === null) {
        return null;
    }

    return [$class, $methods];
}

/**
 * Read the file's namespace from its token stream.
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 * @return string the namespace (empty string for the global namespace)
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
        // A class-like keyword before any namespace means global namespace.
        if (is_array($t) && in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            break;
        }
    }
    return '';
}

/**
 * Whether a T_CLASS token is part of `new class` (anonymous) or `Foo::class`
 * rather than a real top-level declaration.
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 * @param int $i index of the class-like keyword token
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
 * The declared name following a class-like keyword (the next T_STRING).
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 * @param int $i index of the class-like keyword token
 * @return string|null the type name, or null if none follows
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
 * The method name following a T_FUNCTION token, or null if the function is
 * anonymous (a closure - `function (` or `function &(`), which is not a
 * named method.
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 * @param int $i index of the T_FUNCTION token
 * @return string|null the method name, or null for a closure
 */
function functionName(array $tokens, int $i): ?string
{
    $n = count($tokens);
    for ($k = $i + 1; $k < $n; $k++) {
        $t = $tokens[$k];
        if (is_array($t) && $t[0] === T_WHITESPACE) {
            continue;
        }
        // Reference-returning method: `function &name(`.
        if ($t === '&') {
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
 * Find the docblock and visibility that precede a class-like or function
 * keyword, scanning back over whitespace, modifiers and attribute groups.
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 * @param int $i index of the keyword token (T_CLASS family or T_FUNCTION)
 * @return array{doc: string|null, public: bool} the immediately preceding
 *         T_DOC_COMMENT text (or null), and whether the symbol is public
 *         (true unless an explicit protected/private modifier was seen)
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

        // Attribute group close `]`: skip back to its matching `#[`.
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

        // Any other token (`{`, `}`, `;`, name, ...) ends the run.
        break;
    }

    return ['doc' => null, 'public' => $visibility !== 'protected' && $visibility !== 'private'];
}

/**
 * Whether a public method is exempt by a framework-contract or entity-accessor
 * rule (see FRAMEWORK_CONTRACT_METHODS and ENTITY_ACCESSOR_PATTERN).
 *
 * @param string $rel    file path relative to the app root (e.g. src/Twig/AppExtension.php)
 * @param string $method method name
 */
function isExemptByRule(string $rel, string $method): bool
{
    // EventSubscriberInterface::getSubscribedEvents is the same literal
    // event => handler map wherever it appears (app subscribers, dev mailer
    // subscriber), so it is exempt globally rather than per directory.
    if ($method === 'getSubscribedEvents') {
        return true;
    }
    foreach (FRAMEWORK_CONTRACT_METHODS as $prefix => $names) {
        if (str_starts_with($rel, $prefix) && in_array($method, $names, true)) {
            return true;
        }
    }
    if (str_starts_with($rel, 'src/Entity/') && preg_match(ENTITY_ACCESSOR_PATTERN, $method) === 1) {
        return true;
    }
    return false;
}

/**
 * Whether a docblock marks its symbol as deprecated.
 *
 * @param string|null $doc the docblock text, or null when absent
 */
function isDeprecated(?string $doc): bool
{
    return $doc !== null && str_contains($doc, '@deprecated');
}

/**
 * Human-readable kind for a class-like token id.
 *
 * @param int $id one of T_CLASS / T_INTERFACE / T_TRAIT / T_ENUM
 */
function kindWord(int $id): string
{
    return match ($id) {
        T_INTERFACE => 'interface',
        T_TRAIT => 'trait',
        T_ENUM => 'enum',
        default => 'class',
    };
}
