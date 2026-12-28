<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Exception\DomainBlacklistedException;
use App\Exception\DomainConflictException;
use App\Exception\NsGroupUnavailableException;
use App\Exception\QuotaExceededException;
use App\Exception\RecordValidationException;
use App\Exception\ZoneAlreadyExistsException;
use App\Exception\ZoneExistsOnServerException;
use App\Service\Dns\IdnNormalizer;
use App\Validator\DomainNameValidator;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Import a BIND-format zone file into a new zone: parse the records, create the
 * zone via ZoneService, then add each supported record via RecordService, under the
 * same validation as a record entered by hand.
 * The SOA and the NS records of the zone itself are skipped (owned by the platform); per-record failures are
 * collected and reported, not fatal. Names and host names in values follow
 * `$ORIGIN` as in BIND.
 *
 * @see ZoneService creates the target zone
 * @see RecordService inserts the parsed records
 */
class ZoneImportService
{
    private const KNOWN_TYPES = [
        'A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA', 'PTR',
        'SOA', 'ALIAS', 'DNAME', 'DS', 'TLSA',
    ];

    public function __construct(
        private ZoneService $zoneService,
        private RecordService $recordService,
        private AuditLogService $auditLogService,
        private LoggerInterface $logger,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Parse a BIND zone file and import it as a new zone with records. The
     * domain is taken from $domainOverride, else detected from the SOA record.
     * Per-record import failures are collected in the returned `errors` list,
     * not thrown.
     *
     * @return array{zone_id: int, records_imported: int, errors: list<string>}
     *
     * @throws \InvalidArgumentException   if the domain cannot be determined or is not a valid domain name
     * @throws DomainBlacklistedException
     * @throws ZoneAlreadyExistsException
     * @throws QuotaExceededException
     * @throws ZoneExistsOnServerException
     * @throws DomainConflictException     if the name overlaps another user's zone
     * @throws NsGroupUnavailableException if $nsGroupId is not available to the user
     * @throws \RuntimeException           if no NS group is available
     */
    public function importZone(User $user, string $content, ?string $domainOverride, ?int $nsGroupId): array
    {
        $errors = [];
        $records = $this->parseBindRecords($this->logicalLines($content, $errors), $errors);
        $userId = $user->getId();

        $domainName = $domainOverride;

        if ($domainName === null || $domainName === '') {
            $domainName = $this->detectDomain($records);
        }

        if ($domainName === null || $domainName === '') {
            throw new \InvalidArgumentException('Could not determine domain name from zone file. Please specify a domain override.');
        }

        $domainName = mb_strtolower(trim($domainName));
        $domainName = rtrim($domainName, '.');

        // Reject a syntactically invalid origin before it reaches create() (which
        // would otherwise only fail later at PowerDNS sync). isValid() is
        // IDN-aware, so an internationalized origin is accepted.
        if (!DomainNameValidator::isValid($domainName)) {
            throw new \InvalidArgumentException(sprintf('Invalid domain name: "%s".', $domainName));
        }

        // The records below are written to PowerDNS, which knows the zone by its ACE name.
        $domainName = IdnNormalizer::toAscii($domainName) ?? $domainName;

        $zoneId = $this->zoneService->create($user, $domainName, $nsGroupId);

        $pdnsZoneName = $domainName . '.';
        $importedCount = 0;

        foreach ($records as $record) {
            $type = $record['type'];

            $origin = $this->absoluteOrigin($record['origin'], $pdnsZoneName);
            $fqdn = $this->absoluteName($record['name'], $this->absoluteOrigin($record['name_origin'], $pdnsZoneName), $pdnsZoneName);

            // An NS record below the zone name is a delegation and belongs to the user.
            if ($type === 'SOA' || ($type === 'NS' && $fqdn === $pdnsZoneName)) {
                continue;
            }

            if ($fqdn !== $pdnsZoneName && !str_ends_with($fqdn, '.' . $pdnsZoneName)) {
                $errors[] = sprintf('%s %s: the name is outside the zone', $type, $fqdn);

                continue;
            }

            $name = $fqdn === $pdnsZoneName ? '@' : substr($fqdn, 0, -strlen('.' . $pdnsZoneName));
            $content = $this->absoluteContent($type, $record['content'], $origin, $pdnsZoneName);

            try {
                $invalid = $this->recordService->validateRecord(
                    $type,
                    $name,
                    $record['ttl'],
                    $this->recordService->parseContent($type, $content),
                    $pdnsZoneName,
                );
                if ($invalid !== []) {
                    throw new RecordValidationException($invalid);
                }

                $this->recordService->createRecord(
                    $pdnsZoneName,
                    $type,
                    $name,
                    $record['ttl'],
                    $content,
                    $userId,
                );
                $importedCount++;
            } catch (\Throwable $e) {
                $reason = $e instanceof RecordValidationException
                    ? implode(' ', array_map(fn (string $key): string => $this->translator->trans($key), array_values($e->getErrors())))
                    : $e->getMessage();
                $errors[] = sprintf('%s %s: %s', $type, $name, $reason);
                $this->logger->warning('Failed to import record {type} {name}: {error}', [
                    'type' => $type,
                    'name' => $name,
                    'zone' => $domainName,
                    'error' => $reason,
                ]);
            }
        }

        $this->logger->info('Zone imported: {domain} with {count} records', [
            'domain' => $domainName,
            'count' => $importedCount,
        ]);

        $this->auditLogService->logAction('zone.import', 'zone', (string) $zoneId, [
            'domain_name' => $domainName,
            'records_imported' => $importedCount,
        ]);

        return [
            'zone_id' => $zoneId,
            'records_imported' => $importedCount,
            'errors' => $errors,
        ];
    }

    /**
     * Joins records continued in parentheses into one line each and drops
     * comments. A `;` or a parenthesis inside quotes belongs to the value: DKIM
     * and DMARC records consist of `;`-separated tags. Leading whitespace is kept,
     * it means "same name as the record before".
     *
     * @param list<string> $errors receives a message when a parenthesis is never closed
     *
     * @return list<string>
     */
    private function logicalLines(string $content, array &$errors): array
    {
        $lines = [];
        $line = '';
        $depth = 0;
        $inQuotes = false;
        $inComment = false;
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $content = str_replace(["\r\n", "\r"], "\n", $content) . "\n";
        $length = strlen($content);

        for ($i = 0; $i < $length; $i++) {
            $char = $content[$i];

            if ($char === "\n") {
                $inComment = false;
                $inQuotes = false;
                if ($depth > 0) {
                    $line .= ' ';
                    continue;
                }
                if (trim($line) !== '') {
                    $lines[] = rtrim($line);
                }
                $line = '';
                continue;
            }

            if ($inComment) {
                continue;
            }

            if ($char === '\\' && $content[$i + 1] !== "\n") {
                $line .= $char . $content[++$i];
                continue;
            }

            if ($char === '"') {
                $inQuotes = !$inQuotes;
            } elseif (!$inQuotes && $char === ';') {
                $inComment = true;
                continue;
            } elseif (!$inQuotes && ($char === '(' || $char === ')')) {
                $depth = max(0, $depth + ($char === '(' ? 1 : -1));
                $char = ' ';
            }

            $line .= $char;
        }

        if ($depth > 0) {
            $errors[] = sprintf('A parenthesis is not closed, the file was not read from here on: %s', mb_substr(trim($line), 0, 80));
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     * @param list<string> $errors receives a message for each line that is not imported
     *
     * @return list<array{name: string, ttl: int, type: string, content: list<string>, origin: string|null, name_origin: string|null}>
     */
    private function parseBindRecords(array $lines, array &$errors): array
    {
        $records = [];
        $defaultTtl = 3600;
        $lastName = '@';
        $origin = null;
        $lastNameOrigin = null;

        foreach ($lines as $line) {
            $tokens = $this->tokenizeLine($line);

            if (str_starts_with($tokens[0], '$')) {
                $value = $tokens[1] ?? '';
                $directive = strtoupper($tokens[0]);

                if ($directive === '$TTL' && ($ttl = $this->parseTtl($value)) !== null) {
                    $defaultTtl = $ttl;
                } elseif ($directive === '$ORIGIN' && $value === '@') {
                    continue;
                } elseif ($directive === '$ORIGIN' && $value !== '') {
                    $origin = str_ends_with($value, '.') || $origin === null
                        ? $value
                        : $value . '.' . ltrim($origin, '.');
                } else {
                    $errors[] = sprintf('Not supported: %s', $line);
                }
                continue;
            }

            $parsed = $this->parseBindLine($tokens, ctype_space($line[0]), $defaultTtl, $lastName);

            if ($parsed === null) {
                $errors[] = sprintf('Not supported: %s', mb_substr(trim($line), 0, 120));
                // Records without a name that follow belong to the name of this line.
                if (!ctype_space($line[0]) && strtoupper($tokens[0]) !== 'IN') {
                    $lastName = $tokens[0];
                    $lastNameOrigin = $origin;
                }
                continue;
            }

            // An inherited name keeps the origin it was written under.
            if ($parsed['named']) {
                $lastNameOrigin = $origin;
            }
            unset($parsed['named']);
            $lastName = $parsed['name'];
            $records[] = $parsed + ['origin' => $origin, 'name_origin' => $lastNameOrigin];
        }

        return $records;
    }

    /**
     * Reads `[name] [ttl] [class] type content`. The grammar is ambiguous for a
     * record named like a type or a number (`mx`, `10` in a reverse zone), so
     * the position decides: a name starts in the first column.
     *
     * @param non-empty-list<string> $tokens
     *
     * @return array{name: string, ttl: int, type: string, content: list<string>, named: bool}|null
     */
    private function parseBindLine(array $tokens, bool $indented, int $defaultTtl, string $lastName): ?array
    {
        $unnamed = $this->parseAfterName($tokens, $defaultTtl);
        $named = $this->parseAfterName(array_slice($tokens, 1), $defaultTtl);

        // Pasted text often has lost its indentation: `IN A 192.0.2.1` has no name.
        $startsWithClass = strtoupper($tokens[0]) === 'IN';
        // `txt IN SPF …` is a name with a type that is not supported, not a TXT record.
        $nameThenClass = strtoupper($tokens[1] ?? '') === 'IN' && $this->parseTtl($tokens[0]) === null;

        if ($unnamed !== null && ($indented || $startsWithClass || ($named === null && !$nameThenClass))) {
            return ['name' => $lastName, 'named' => false] + $unnamed;
        }

        return $named === null ? null : ['name' => $tokens[0], 'named' => true] + $named;
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{ttl: int, type: string, content: non-empty-list<string>}|null null if no supported type follows
     */
    private function parseAfterName(array $tokens, int $defaultTtl): ?array
    {
        $ttl = null;
        $class = false;

        foreach ($tokens as $i => $token) {
            if (!$class && strtoupper($token) === 'IN') {
                $class = true;
                continue;
            }

            if ($ttl === null && ($value = $this->parseTtl($token)) !== null) {
                $ttl = $value;
                continue;
            }

            $content = array_slice($tokens, $i + 1);
            $type = strtoupper($token);

            return in_array($type, self::KNOWN_TYPES, true) && $content !== []
                ? ['ttl' => $ttl ?? $defaultTtl, 'type' => $type, 'content' => $content]
                : null;
        }

        return null;
    }

    /** Seconds of a TTL such as `3600`, `1h` or `1w2d`; null if it is none. */
    private function parseTtl(string $value): ?int
    {
        if (preg_match('/^(?:\d{1,10}|(?:\d{1,6}[smhdw])+)$/i', $value) !== 1) {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        preg_match_all('/(\d+)([smhdw])/i', $value, $parts, PREG_SET_ORDER);

        return array_sum(array_map(
            static fn (array $part): int => (int) $part[1] * ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800][strtolower($part[2])],
            $parts,
        ));
    }

    /**
     * @return non-empty-list<string>
     */
    private function tokenizeLine(string $line): array
    {
        preg_match_all('/(?:"(?:\\\\.|[^"\\\\])*"?|\\\\.|[^\s"\\\\])+/', $line, $matches);

        return $matches[0] !== [] ? $matches[0] : [trim($line)];
    }

    /**
     * @param list<array{name: string, ttl: int, type: string, content: list<string>, origin: string|null, name_origin: string|null}> $records
     */
    private function detectDomain(array $records): ?string
    {
        foreach ($records as $record) {
            if ($record['type'] === 'SOA') {
                $origin = rtrim((string) $record['name_origin'], '.');
                $written = rtrim($record['name'], '.');
                $name = $written === '@' ? $origin : $written;
                $complete = $origin === '' || $name === $origin || str_ends_with(strtolower('.' . $name), strtolower('.' . $origin));
                $name = $complete
                    ? $name
                    : rtrim($this->relativeTo($record['name'], $record['name_origin']), '.');

                if ($name !== '') {
                    return $name;
                }
            }
        }

        return null;
    }

    /** Appends an origin that may itself be relative to the zone, which is not known while parsing. */
    private function relativeTo(string $name, ?string $origin): string
    {
        if ($origin === null || str_ends_with($name, '.')) {
            return $name;
        }

        return $name === '@' ? $origin : $name . '.' . ltrim($origin, '.');
    }

    private function absoluteOrigin(?string $origin, string $zone): string
    {
        return $origin === null || $origin === '@' ? $zone : $this->absoluteName($origin, $zone, $zone);
    }

    /**
     * The name in the form PowerDNS stores: absolute, lower case, ACE.
     *
     * A name that already ends with the zone is absolute even without the final dot. BIND
     * would read `example.com` in the zone example.com as `example.com.example.com.`,
     * which nobody means.
     */
    private function absoluteName(string $name, string $origin, string $zone): string
    {
        $ace = (IdnNormalizer::toAscii(mb_strtolower($name)) ?? mb_strtolower($name)) . '.';
        if ($ace === $zone || str_ends_with($ace, '.' . $zone)) {
            return $ace;
        }

        $name = mb_strtolower($this->relativeTo($name, $origin));

        return IdnNormalizer::toAscii($name) ?? $name;
    }

    /**
     * Host names in a value are relative to the origin as well, and text may stand without quotes.
     *
     * @param list<string> $content
     */
    private function absoluteContent(string $type, array $content, string $origin, string $zone): string
    {
        $host = ['NS' => 0, 'CNAME' => 0, 'ALIAS' => 0, 'DNAME' => 0, 'PTR' => 0, 'MX' => 1, 'SRV' => 3][$type] ?? null;
        if ($host !== null && isset($content[$host])) {
            $content[$host] = $this->absoluteName($content[$host], $origin, $zone);
        }

        // Long digests are often written in groups.
        if ($type === 'DS' || $type === 'TLSA') {
            $content = [...array_slice($content, 0, 3), implode('', array_slice($content, 3))];
        }

        foreach ($content as $i => $token) {
            if (($type === 'TXT' || ($type === 'CAA' && $i === 2)) && !str_starts_with($token, '"')) {
                $content[$i] = '"' . preg_replace('/(?<!\\\\)"/', '\\"', $token) . '"';
            }
        }

        return implode(' ', $content);
    }
}
