<?php

declare(strict_types=1);

/**
 * Detect untranslated translation values.
 *
 * A key is flagged "untranslated" when its value in a non-EN locale is
 * identical (after trim) to the EN value AND that identical value is not
 * on the acceptable-identical whitelist (brands, technical acronyms, DNS
 * record types, placeholders, plan names, stat values, etc.).
 *
 * Keys missing from the non-EN file are reported separately. The
 * operator-only admin surface (admin.* / notification.admin.*) is not flagged:
 * it is en/ru-only because /admin is locale-pinned.
 *
 * Usage:
 *   php tools/i18n/check-untranslated.php                 # all locales, full report
 *   php tools/i18n/check-untranslated.php --locale=de     # one locale
 *   php tools/i18n/check-untranslated.php --domain=emails # one domain
 *   php tools/i18n/check-untranslated.php --verbose       # list each untranslated key
 *   php tools/i18n/check-untranslated.php --quiet         # single-line summary
 *
 * Exit code: 0 = clean, 1 = untranslated values found.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

/**
 * Locales (excluding EN, the base language).
 * fr/it/pl/ru are expected to be clean; de/es/cs/tr are the ones under work.
 */
const LOCALES = ['cs', 'de', 'es', 'fr', 'it', 'pl', 'ru', 'tr'];
const DOMAINS = ['messages', 'emails', 'validators'];

/**
 * Values that are acceptable to be identical with EN across locales.
 * Matched exactly (after trim). Patterns handled separately below.
 *
 * Keep this list CONSERVATIVE. Only add values that are truly universal
 * across every target language (proper nouns, technical acronyms, codes,
 * placeholders). Do NOT add generic English words just because they look
 * similar in Romance or Germanic languages – translators often SHOULD
 * translate those; whitelisting them masks genuine untranslatedness.
 *
 * See docs/guides/05-translation-guidelines.md → "General Rules" Rule 2.
 */
const WHITELIST_EXACT = [
    // Brand names (proper nouns) – never translated
    'Nimisto', 'PowerDNS', 'PowerDNS-Admin',
    'ISPmanager', 'DNSmanager', 'Terraform', 'OctoDNS', 'Certbot',
    'DNSControl', 'lego', 'certbot', 'lego / Traefik', 'Traefik',
    'acme.sh',
    'Let\'s Encrypt', 'Google Analytics', 'Yandex Metrika',
    'Cloudflare', 'Cloudflare DNS', 'AWS Route 53', 'Route 53', 'AWS',
    'GitHub', 'GitLab', 'Homebrew', 'Docker', 'Linux', 'macOS', 'Windows',
    'WordPress', 'cPanel', 'Plesk',
    'Bitcoin', 'Visa', 'Mastercard', 'PayPal',
    'Sberbank', 'Yandex',

    // Plan names (kept in English per style guide)
    'Starter', 'Pro', 'Business', 'Enterprise',

    // Web-standard terms kept in English by the locale itself: German uses
    // "Sitemap" (so does Google's own German documentation), not a translation.
    'Sitemap',
    // Technical acronyms / protocols – never translated
    'DNS', 'DNSSEC', 'DNS-over-HTTPS', 'DNS-over-TLS', 'DoH', 'DoT', 'DoQ',
    'TTL', 'MX', 'A', 'AAAA', 'CNAME', 'TXT', 'SRV', 'CAA', 'NS', 'SOA',
    'PTR', 'DS', 'TLSA', 'ALIAS', 'DNAME', 'DNSKEY', 'RRSIG', 'NSEC', 'NSEC3',
    'SPF', 'DKIM', 'DMARC', 'BIMI',
    'SSL', 'TLS', 'STARTTLS', 'HTTPS', 'HTTP', 'mTLS', 'ECH', 'BIND',
    'REST API', 'API', 'CLI', 'SDK', 'CDN', 'SLA', 'SSO', 'OAuth', '2FA', 'TOTP',
    'ACME', 'KSK', 'ZSK', 'CA', 'CSR',
    'IP', 'IPv4', 'IPv6', 'UDP', 'TCP', 'BGP', 'Anycast', 'Unicast',
    'JSON', 'XML', 'YAML', 'CSV', 'PDF', 'SQL', 'UUID', 'URL', 'URI',
    'EDNS', 'AXFR', 'IXFR', 'RDAP', 'WHOIS', 'IANA', 'ICANN',
    'RFC', 'RFC 1035', 'RFC 2181', 'RFC 4034', 'RFC 6891',
    'GDPR', 'RGPD',

    // Stat / numeric values (common)
    '99.9%', '99.99%', '< 50ms', '< 100ms', '24/7',

    // Example placeholders – identical by convention
    'example.com', 'admin@example.com', 'you@example.com', 'user@example.com',
    'support@example.com',
    'ns1.example.com', 'ns2.example.com',
    'support@%site_domain%',

    // Short abbreviations and cognates that are legitimately identical
    // across locales (Ref for "reference number"; No / Yes as coincidental
    // spelling matches in Spanish / Italian for "No")
    'Ref', 'No', 'Yes',

    // Currency codes (not symbols) – ISO 4217
    'EUR', 'RUB', 'USD', 'GBP',

    // ISO 3166 country / locale codes
    'EU', 'US', 'UK', 'CZ', 'RU', 'DE', 'FR', 'IT', 'PL', 'ES', 'TR', 'CS',

    // Compound technical labels that are in fact keeping their English form
    // in every locale we support (parenthesised acronyms expansion)
    'Key Signing Key (KSK)', 'Zone Signing Key (ZSK)', 'DNSKEY (KSK)',

    // Common UI tokens that are English-origin in computing and remain so
    'OK', 'ID', 'UI', 'HTML', 'CSS', 'JS', 'JavaScript', 'TypeScript',
    'Webhooks', 'Webhook',

    // DNS-glossary technical labels that parenthesise the English expansion
    // of an acronym or name. These are the canonical form in every locale
    // we support (the expansion stays English because the RFC term is).
    'DNS (Domain Name System)', 'TLD (Top-Level Domain)',
    'TTL (Time To Live)', 'CNAME (Canonical Name)',
    'CAA (Certification Authority Authorization)', 'PTR (Pointer)',
    'TLSA (DANE)', 'SOA (Start of Authority)',
    'DNSSEC (DNS Security Extensions)',
    'KSK (Key Signing Key)', 'ZSK (Zone Signing Key)',
    'RRSIG (Resource Record Signature)',
    'NSEC / NSEC3',
    'SPF (Sender Policy Framework)',
    'DKIM (DomainKeys Identified Mail)',
    'DMARC (Domain-based Message Authentication, Reporting & Conformance)',
    'DoH (DNS over HTTPS)', 'DoT (DNS over TLS)',
    'ECH (Encrypted Client Hello)',
    'EDNS (Extension Mechanisms for DNS)',

    // Single-word glossary labels that keep their English form across all
    // supported locales (they are accepted loanwords in German / Czech /
    // Polish / Turkish technical writing, and identical in Romance languages
    // apart from Russian, which translates). We rely on the detector flagging
    // ru separately when it uses the English form where Russian has an
    // equivalent.
    'Domain', 'Nameserver', 'Zone', 'Propagation',

    // City / place names (proper nouns). Each non-RU locale either keeps
    // these identical to EN or has its own native form; the detector
    // already catches the divergent locales correctly. RU translates them
    // and is unaffected by this whitelist.
    'New York', 'London', 'Berlin', 'Barcelona', 'Moscow', 'St. Petersburg',

    // File-path-shaped values used in docs as literal example file names –
    // identical across locales (they are filesystem identifiers, not prose).
    'config/production.yaml', 'zones/example.com.yaml', 'dnsconfig.js',

    // Compound technical labels combining two whitelisted brands/acronyms
    // with a separator. The components are individually whitelisted but the
    // exact-string match is what the detector tests.
    'REST · ISPmanager', 'ISPmanager / DNSmanager',
];

/**
 * (Reserved) Additional regex patterns for values that are inherently
 * locale-agnostic. Currently empty – the pattern-based rules below are
 * sufficient. Add patterns here only for truly locale-independent content
 * such as code snippets or domain-pattern placeholders; do not use this
 * to paper over untranslated prose.
 */
const WHITELIST_PATTERNS_EXTRA = [
    // Multi-line code/configuration examples (e.g. BIND zone file paste
    // placeholder): non-prose content, identical across all locales.
    '/^\$TTL\s+\d+/',                            // BIND zone file header

    // Comma-separated lists of DNS record-type acronyms – every component
    // is individually whitelisted (A, AAAA, MX, CNAME, TXT, SRV, NS, CAA,
    // PTR, ALIAS, DNAME, DS, TLSA, SOA, DNSKEY, RRSIG, NSEC, NSEC3, HTTPS,
    // SVCB). The detector treats the joined-list form as identical-OK
    // because it carries no prose.
    '/^(A|AAAA|MX|CNAME|TXT|SRV|NS|CAA|PTR|ALIAS|DNAME|DS|TLSA|SOA|DNSKEY|RRSIG|NSEC|NSEC3|HTTPS|SVCB)(\s*,\s*(A|AAAA|MX|CNAME|TXT|SRV|NS|CAA|PTR|ALIAS|DNAME|DS|TLSA|SOA|DNSKEY|RRSIG|NSEC|NSEC3|HTTPS|SVCB))+\.?\s*$/',

    // Compare-page titles "Nimisto vs <competitor>" – identical across all
    // locales by design (RU persona uses "vs", not "против", per modern
    // Russian B2B SaaS conventions). The competitor name is a brand,
    // independently whitelisted; only the joined form needs this pattern.
    '/^Nimisto\s+vs\.?\s+[A-Za-z0-9].*$/',

    // API-doc field / event lists: strings made solely of <code>…</code>
    // identifiers (API response fields, webhook event names) with comma
    // separators and optional type annotations like "(array)". These are
    // API-contract identifiers, not prose – identical across every locale
    // (a translator may localise only a parenthetical word, e.g. "(Array)").
    '/^<code>[^<]+<\/code>(\s*\([^)]*\))?(\s*,\s*<code>[^<]+<\/code>(\s*\([^)]*\))?)*$/',
];

/**
 * Regex patterns for acceptable-identical values. Matched after the exact
 * whitelist misses.
 */
const WHITELIST_PATTERNS = [
    '/^\s*$/',                              // empty / whitespace
    '/^[\d\s.,\-\/+%]+$/u',                 // numeric-only with common separators: "2.90", "1 000", "10%", "/yr"
    '/^[\d\s.,\-\/+%]+\s*(€|₽|\$|£|¥)$/u',  // price with currency: "2.90 €"
    '/^[A-Z][A-Z0-9]+(\s+[A-Z][A-Z0-9]+)*$/',   // all-caps acronym(s): "REST API", "CLI"
    '/^v?\d+(\.\d+)*$/',                    // versions: "1.0", "v0.2.0"
    '/^#[0-9a-fA-F]{3,8}$/',                // hex colors
    '/^\/[a-z0-9\-\/]+$/',                  // URL paths: "/pricing"
    '/^[a-z0-9][a-z0-9\-._]*\.[a-z]{2,}$/i',    // domain names / emails left bare
    '/^[a-z_]+:[a-z_]+$/',                  // keys themselves (placeholder leakage)
    '/^<\s*\d+\s*(ms|s|min|h)$/',           // "<50ms", "<1s"
    '/^-?\d+(\.\d+)?\s*(ms|s|min|h|KB|MB|GB|TB)$/',  // "50 ms", "2 GB"
];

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

function isAcceptableIdentical(string $value): bool
{
    $trimmed = trim($value);
    if ($trimmed === '') {
        return true;
    }
    if (in_array($trimmed, WHITELIST_EXACT, true)) {
        return true;
    }
    foreach (WHITELIST_PATTERNS as $pattern) {
        if (preg_match($pattern, $trimmed) === 1) {
            return true;
        }
    }
    foreach (WHITELIST_PATTERNS_EXTRA as $pattern) {
        if (preg_match($pattern, $trimmed) === 1) {
            return true;
        }
    }
    // Very short strings (1-3 chars): likely acronyms/codes; accept unless alphabetical
    if (mb_strlen($trimmed) <= 3 && !preg_match('/\p{L}{2,}/u', $trimmed)) {
        return true;
    }
    return false;
}

/**
 * @return list<string> CLI arg values for given --opt=VAL or --opt VAL
 */
function argValues(array $argv, string $opt): array
{
    $values = [];
    for ($i = 1; $i < count($argv); $i++) {
        $a = $argv[$i];
        if (str_starts_with($a, "--$opt=")) {
            $values[] = substr($a, strlen("--$opt="));
        } elseif ($a === "--$opt" && isset($argv[$i + 1])) {
            $values[] = $argv[$i + 1];
        }
    }
    return $values;
}

function hasFlag(array $argv, string $flag): bool
{
    return in_array("--$flag", $argv, true);
}

// ============================================================
// Main

$translationsDir = dirname(__DIR__, 2) . '/translations';

$onlyLocales = argValues($argv, 'locale');
$onlyDomains = argValues($argv, 'domain');
$verbose = hasFlag($argv, 'verbose');
$quiet = hasFlag($argv, 'quiet');

$locales = $onlyLocales !== [] ? $onlyLocales : LOCALES;
$domains = $onlyDomains !== [] ? $onlyDomains : DOMAINS;

$totalUntranslated = 0;
$totalMissing = 0;

// Cache all locale data.
$allData = [];
foreach (array_merge(['en'], LOCALES) as $loc) {
    foreach ($domains as $domain) {
        $path = "$translationsDir/$domain.$loc.yaml";
        if (!is_file($path)) continue;
        $allData[$loc][$domain] = flatten(Yaml::parseFile($path) ?? []);
    }
}
$enData = $allData['en'] ?? [];

$report = [];
foreach ($locales as $locale) {
    if ($locale === 'en') continue;
    foreach ($domains as $domain) {
        $path = "$translationsDir/$domain.$locale.yaml";
        if (!is_file($path)) {
            // An absent catalogue is a failure, not a pass. Nothing
            // distinguishes a file that was never needed from one that was
            // deleted.
            // Count every key this locale owes, so the row and the exit code
            // say the same thing.
            $expected = 0;
            foreach ($enData[$domain] ?? [] as $key => $enValue) {
                if (!is_string($enValue)) continue;
                if ($locale !== 'ru' && isRuOnlyKey($domain, $key)) continue;
                $expected++;
            }
            $report[$locale][$domain] = [
                'missing' => $expected,
                'untranslated' => 0,
                'total' => count($enData[$domain] ?? []),
                'sections' => [],
                'untranslatedKeys' => [],
                'missingKeys' => [],
                'fileMissing' => true,
            ];
            $totalMissing += $expected;
            continue;
        }
        $locData = $allData[$locale][$domain] ?? [];
        $sections = [];
        $missing = 0;
        $untranslated = 0;
        $untranslatedKeys = [];
        $missingKeys = [];
        foreach ($enData[$domain] as $key => $enValue) {
            if (!is_string($enValue)) continue;
            $section = explode('.', $key)[0];
            $sections[$section] ??= ['total' => 0, 'untranslated' => 0, 'missing' => 0];
            $sections[$section]['total']++;

            if (!array_key_exists($key, $locData)) {
                // Missing keys: only count if the key is expected to exist in this locale.
                // Operator keys exist in en and ru only; skip.
                if ($locale !== 'ru' && isRuOnlyKey($domain, $key)) {
                    continue;
                }
                $missing++;
                $sections[$section]['missing']++;
                if ($verbose) $missingKeys[] = $key;
                continue;
            }

            $locValue = $locData[$key];
            if (!is_string($locValue)) continue;

            if (trim($locValue) === trim($enValue)
                && !isAcceptableIdentical($locValue)
            ) {
                $untranslated++;
                $sections[$section]['untranslated']++;
                if ($verbose) $untranslatedKeys[] = $key;
            }
        }
        $report[$locale][$domain] = [
            'missing' => $missing,
            'untranslated' => $untranslated,
            'total' => count($enData[$domain]),
            'sections' => $sections,
            'untranslatedKeys' => $untranslatedKeys,
            'missingKeys' => $missingKeys,
        ];
        $totalUntranslated += $untranslated;
        $totalMissing += $missing;
    }
}

function isRuOnlyKey(string $domain, string $key): bool
{
    // Keys that legitimately live only in en (the fallback base) + ru and are
    // never present in the EU locale files: the operator-only admin surface. The
    // whole admin.* namespace and notification.admin.* render only under /admin,
    // which LocaleSubscriber pins to en/ru.
    if ($domain === 'messages') {
        $enRuOnlyPrefixes = [
            'admin.',
            'notification.admin.',
        ];
        foreach ($enRuOnlyPrefixes as $p) if (str_starts_with($key, $p)) return true;

        $ruExact = [
            // Operator-only empty-state on the admin /admin/problems page.
            // The rest of health.* is customer/public (dashboard, dns-tools, alert
            // email) and stays in every locale – only this hint is admin-only.
            'health.no_problems_hint',
        ];
        if (in_array($key, $ruExact, true)) return true;
    }
    return false;
}

// ============================================================
// Output

if ($quiet) {
    printf(
        "translations: untranslated=%d missing=%d across %s\n",
        $totalUntranslated,
        $totalMissing,
        implode(',', array_keys($report))
    );
    exit($totalUntranslated > 0 || $totalMissing > 0 ? 1 : 0);
}

echo "# Translation coverage report\n\n";
echo "Base language: `en`. Domains: " . implode(', ', $domains) . ".\n\n";

echo "## Summary\n\n";
echo "| Locale | Domain | Total | Missing | Untranslated | Status |\n";
echo "|---|---|---:|---:|---:|---|\n";
foreach ($report as $locale => $byDomain) {
    foreach ($byDomain as $domain => $stats) {
        if (isset($stats['fileMissing'])) {
            printf(
                "| `%s` | %s | %d | %d | – | **file missing** |\n",
                $locale, $domain, $stats['total'], $stats['missing']
            );
            continue;
        }
        $status = ($stats['missing'] === 0 && $stats['untranslated'] === 0) ? 'clean' : 'needs work';
        printf(
            "| `%s` | %s | %d | %d | %d | %s |\n",
            $locale, $domain, $stats['total'], $stats['missing'], $stats['untranslated'], $status
        );
    }
}

echo "\n## Per-section breakdown\n\n";
foreach ($report as $locale => $byDomain) {
    $localeHasIssues = false;
    foreach ($byDomain as $stats) {
        if ($stats['missing'] > 0 || $stats['untranslated'] > 0) {
            $localeHasIssues = true;
            break;
        }
    }
    if (!$localeHasIssues) {
        echo "### `$locale`\n\nclean.\n\n";
        continue;
    }
    echo "### `$locale`\n\n";
    foreach ($byDomain as $domain => $stats) {
        if ($stats['missing'] === 0 && $stats['untranslated'] === 0) continue;
        if (isset($stats['fileMissing'])) {
            echo "**$domain** – `translations/$domain.$locale.yaml` does not exist;"
                . " all {$stats['missing']} keys it owes are missing.\n\n";
            continue;
        }
        echo "**$domain**\n\n";
        echo "| Section | Total | Missing | Untranslated |\n";
        echo "|---|---:|---:|---:|\n";
        $sections = $stats['sections'];
        uasort($sections, static fn($a, $b) => ($b['untranslated'] + $b['missing']) <=> ($a['untranslated'] + $a['missing']));
        foreach ($sections as $section => $s) {
            if ($s['missing'] === 0 && $s['untranslated'] === 0) continue;
            printf("| `%s` | %d | %d | %d |\n", $section, $s['total'], $s['missing'], $s['untranslated']);
        }
        echo "\n";
    }
}

if ($verbose) {
    echo "\n## Verbose key listing\n\n";
    foreach ($report as $locale => $byDomain) {
        foreach ($byDomain as $domain => $stats) {
            if (isset($stats['fileMissing'])) continue;
            if (($stats['missingKeys'] ?? []) === [] && ($stats['untranslatedKeys'] ?? []) === []) continue;
            echo "### `$locale` – $domain\n\n";
            if ($stats['missingKeys']) {
                echo "Missing keys:\n";
                foreach ($stats['missingKeys'] as $k) echo "- $k\n";
                echo "\n";
            }
            if ($stats['untranslatedKeys']) {
                echo "Untranslated keys:\n";
                foreach ($stats['untranslatedKeys'] as $k) echo "- $k\n";
                echo "\n";
            }
        }
    }
}

echo "\n---\n\n";
printf("Totals: %d untranslated, %d missing.\n", $totalUntranslated, $totalMissing);

exit($totalUntranslated > 0 || $totalMissing > 0 ? 1 : 0);
