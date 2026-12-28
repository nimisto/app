<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\DnssecStateException;
use App\Exception\PowerDnsException;
use App\Repository\DnssecRetiredKeyRepository;
use App\Repository\UserDomainRepository;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Manage DNSSEC for a zone via PowerDNS cryptokeys: enable (create KSK+ZSK),
 * disable (remove all keys), KSK/ZSK rotation, and reading the signing status /
 * DS records to hand to the registrar. Keeps the `dnssec_enabled` flag on the
 * zone row in sync, audit-logs, notifies the owner, and dispatches dnssec.*
 * webhooks. Master zones only – DNSSEC on a slave is managed on its master server.
 *
 * A rotation never leaves a moment in which a resolver cannot validate: the old and the new
 * key sign together. A superseded ZSK is recorded in `dnssec_retired_keys` at once; a
 * superseded KSK only when the user confirms that the registrar has the new DS record
 * (completeKskRollover()). cleanupRetiredKeys() deletes recorded keys after their grace
 * period, and until then they keep signing.
 *
 * @see PowerDnsClient cryptokey endpoints
 * @see \App\Repository\UserDomainRepository the `dnssec_enabled` flag
 * @see \App\Repository\DnssecRetiredKeyRepository retired-key tracking for cleanup
 */
class DnssecService
{
    public function __construct(
        private PowerDnsClient $powerDnsClient,
        private UserDomainRepository $userDomainRepository,
        private AuditLogService $auditLogService,
        private NotificationService $notificationService,
        private WebhookService $webhookService,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private DnssecRetiredKeyRepository $retiredKeyRepository,
        private RecordService $recordService,
    ) {
    }

    /**
     * Current DNSSEC status: whether any active key exists, the normalised key
     * list (id, type, algorithm, bits, active/published flags, dnskey, ds, and
     * `retiring` for a superseded key that still signs until the cleanup deletes
     * it), and the flattened DS records of the active keys that are not retiring.
     * While a KSK rotation waits for the registrar, both DS records are listed.
     *
     * @return array{enabled: bool, keys: list<array<string, mixed>>, ds_records: list<string>}
     * @throws PowerDnsException
     */
    public function getDnssecStatus(string $pdnsZoneName): array
    {
        $cryptokeys = $this->powerDnsClient->getCryptokeys($pdnsZoneName);

        $activeKeys = array_filter($cryptokeys, fn(array $key): bool => ($key['active'] ?? false) === true);
        $retiringIds = count($activeKeys) > 2 ? $this->retiredKeyRepository->findKeyIdsForZone($pdnsZoneName) : [];

        $dsRecords = [];
        foreach ($activeKeys as $key) {
            if (in_array((int) ($key['id'] ?? 0), $retiringIds, true)) {
                continue;
            }
            foreach ($key['ds'] ?? [] as $ds) {
                $dsRecords[] = $ds;
            }
        }

        return [
            'enabled' => $activeKeys !== [],
            'keys' => array_map(fn(array $key): array => [
                'id' => (int) ($key['id'] ?? 0),
                'type' => $key['keytype'] ?? 'unknown',
                'algorithm' => $key['algorithm'] ?? '',
                'bits' => (int) ($key['bits'] ?? 0),
                'active' => (bool) ($key['active'] ?? false),
                'published' => (bool) ($key['published'] ?? false),
                'dnskey' => $key['dnskey'] ?? '',
                'ds' => $key['ds'] ?? [],
                'retiring' => in_array((int) ($key['id'] ?? 0), $retiringIds, true),
            ], $cryptokeys),
            'ds_records' => $dsRecords,
        ];
    }

    /**
     * How far the rotation of each key type is, read from a `getDnssecStatus()` result.
     *
     * `awaiting_ds`: the old and the new KSK both sign, and the old one stays until
     * completeKskRollover(). `retiring`: the superseded key signs until the cleanup deletes
     * it. In both states rotateKey() refuses another rotation of that type.
     *
     * @param array{enabled: bool, keys: list<array<string, mixed>>, ds_records: list<string>} $status
     *
     * @return array{ksk: 'none'|'awaiting_ds'|'retiring', zsk: 'none'|'retiring'}
     */
    public function getRolloverState(array $status): array
    {
        $active = ['ksk' => 0, 'zsk' => 0];
        $retiring = ['ksk' => 0, 'zsk' => 0];
        foreach ($status['keys'] as $key) {
            $type = $key['type'] ?? '';
            if (!isset($active[$type]) || ($key['active'] ?? false) !== true) {
                continue;
            }
            $active[$type]++;
            $retiring[$type] += ($key['retiring'] ?? false) === true ? 1 : 0;
        }

        return [
            'ksk' => match (true) {
                $active['ksk'] - $retiring['ksk'] > 1 => 'awaiting_ds',
                $active['ksk'] > 1 => 'retiring',
                default => 'none',
            },
            'zsk' => $active['zsk'] > 1 ? 'retiring' : 'none',
        ];
    }

    /**
     * Break a DNSSEC status down into copy-ready registrar values: the newest active
     * KSK's DS records split into their fields (Key Tag / Algorithm / Digest
     * Type / Digest) and the active KSK DNSKEY split into Flags / Protocol /
     * Algorithm / Public Key, each keeping the full `raw` string. Only the KSK
     * (DNSKEY flags 257) is registrar-relevant, so the ZSK is never exported;
     * `dnskey` is null when there is no active KSK. During a rotation this is the
     * new key, the one the registrar has to get. The SHA-256 record comes first,
     * because it is the one to enter; a SHA-1 record, which RFC 8624 rules out for
     * new delegations, comes last. Panel-only helper – the API
     * contract (`getDnssecStatus()`) is unchanged.
     *
     * @param array{enabled: bool, keys: list<array<string, mixed>>, ds_records: list<string>} $status a `getDnssecStatus()` result
     *
     * @return array{
     *     ds: list<array{key_tag: int, algorithm: int, digest_type: int, digest: string, raw: string}>,
     *     dnskey: array{flags: int, protocol: int, algorithm: int, public_key: string, raw: string}|null
     * } parsed DS records and the active KSK DNSKEY (null when no active KSK exists)
     */
    public function buildRegistrarExport(array $status): array
    {
        $ds = [];
        $dnskey = null;

        $ksks = array_filter(
            $status['keys'],
            static fn(array $key): bool => ($key['type'] ?? null) === 'ksk' && ($key['active'] ?? false) === true,
        );
        usort($ksks, static fn(array $a, array $b): int => ($b['id'] ?? 0) <=> ($a['id'] ?? 0));

        foreach (array_slice($ksks, 0, 1) as $key) {
            $keyDs = $key['ds'] ?? [];
            if (is_array($keyDs)) {
                foreach ($keyDs as $dsString) {
                    if (!is_string($dsString)) {
                        continue;
                    }
                    $parsed = self::parseDs($dsString);
                    if ($parsed !== null) {
                        $ds[] = $parsed;
                    }
                }
            }

            $dnskeyString = $key['dnskey'] ?? '';
            if (is_string($dnskeyString) && $dnskeyString !== '') {
                $dnskey = self::parseDnskey($dnskeyString);
            }
        }

        $rank = static fn(array $record): int => match ($record['digest_type']) {
            2 => 0,
            1 => 2,
            default => 1,
        };
        usort($ds, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));

        return ['ds' => $ds, 'dnskey' => $dnskey];
    }

    /**
     * Enable DNSSEC: create an active KSK and ZSK (ECDSA P-256), set the zone's
     * dnssec_enabled flag, propagate the signing change to the public slave
     * nameservers (rectify + SOA serial bump + NOTIFY, best-effort), audit-log,
     * notify the owner, and dispatch dnssec.enabled. Rejected for slave zones.
     * Only a missing key is created: a second one of a type would look like a rotation, and
     * an earlier attempt may have stopped halfway.
     *
     * A zone with ALIAS records is refused. PowerDNS cannot sign the addresses it looks up
     * for them, so validating resolvers would reject those names.
     *
     * @throws DnssecStateException if the zone holds ALIAS records
     * @throws PowerDnsException    if the zone is a slave (422) or on a PowerDNS API failure
     */
    public function enableDnssec(int $zoneId, string $pdnsZoneName): void
    {
        $zone = $this->userDomainRepository->findById($zoneId);
        if ($zone !== null && $zone['type'] === 'slave') {
            throw new PowerDnsException('DNSSEC cannot be enabled on slave zones. Manage DNSSEC on the master server.', 422);
        }

        $created = $this->recordService->withZoneLock($pdnsZoneName, fn(): bool => $this->createMissingKeys($pdnsZoneName));

        $this->userDomainRepository->updateDnssec($zoneId, true);

        $this->propagateSigningChange($pdnsZoneName);

        if (!$created) {
            return;
        }

        $this->logger->info('DNSSEC enabled for zone {zone}', ['zone' => $pdnsZoneName]);

        $this->auditLogService->logAction('dnssec.enable', 'zone', (string) $zoneId, [
            'domain_name' => rtrim($pdnsZoneName, '.'),
        ]);

        $zone = $this->userDomainRepository->findById($zoneId);
        if ($zone !== null) {
            $this->notificationService->notify(
                (int) $zone['user_id'],
                'dns',
                $this->translator->trans('notification.dns.dnssec_enabled_title'),
                $this->translator->trans('notification.dns.dnssec_enabled_message', ['%domain%' => rtrim($pdnsZoneName, '.')]),
            );

            $this->webhookService->dispatch('dnssec.enabled', [
                'zone' => ['id' => (string) $zoneId, 'name' => rtrim($pdnsZoneName, '.')],
            ], (int) $zone['user_id']);
        }
    }

    /**
     * Sign the zone with a KSK and a ZSK, unless it has them.
     *
     * @return bool whether a key was created
     *
     * @throws DnssecStateException if the zone holds ALIAS records
     * @throws PowerDnsException
     */
    private function createMissingKeys(string $pdnsZoneName): bool
    {
        // PowerDNS calls a KSK without a ZSK beside it a CSK.
        $missing = array_filter([
            'ksk' => $this->activeKeyIds($pdnsZoneName, 'ksk') === [] && $this->activeKeyIds($pdnsZoneName, 'csk') === [],
            'zsk' => $this->activeKeyIds($pdnsZoneName, 'zsk') === [],
        ]);
        if ($missing === []) {
            return false;
        }

        foreach ($this->powerDnsClient->getZone($pdnsZoneName)['rrsets'] ?? [] as $rrset) {
            if (($rrset['type'] ?? null) === 'ALIAS') {
                throw new DnssecStateException(
                    'dnssec.error.alias_records',
                    'DNSSEC cannot be enabled on a zone with ALIAS records. Replace them with A and AAAA records first.',
                );
            }
        }

        foreach (array_keys($missing) as $keyType) {
            $this->powerDnsClient->createCryptokey($pdnsZoneName, [
                'keytype' => $keyType,
                'active' => true,
                'algorithm' => 'ecdsap256sha256',
            ]);
        }

        return true;
    }

    /**
     * Disable DNSSEC: delete every cryptokey, clear the zone's dnssec_enabled
     * flag, propagate the change to the public slave nameservers (rectify + SOA
     * serial bump + NOTIFY, best-effort) so they drop the now-stale signatures,
     * audit-log, notify the owner, and dispatch dnssec.disabled.
     *
     * @throws PowerDnsException
     */
    public function disableDnssec(int $zoneId, string $pdnsZoneName): void
    {
        $cryptokeys = $this->powerDnsClient->getCryptokeys($pdnsZoneName);

        foreach ($cryptokeys as $key) {
            $keyId = (int) ($key['id'] ?? 0);
            if ($keyId > 0) {
                $this->powerDnsClient->deleteCryptokey($pdnsZoneName, $keyId);
            }
        }

        $this->userDomainRepository->updateDnssec($zoneId, false);

        $this->propagateSigningChange($pdnsZoneName);

        $this->logger->info('DNSSEC disabled for zone {zone}', ['zone' => $pdnsZoneName]);

        $this->auditLogService->logAction('dnssec.disable', 'zone', (string) $zoneId, [
            'domain_name' => rtrim($pdnsZoneName, '.'),
        ]);

        $zone = $this->userDomainRepository->findById($zoneId);
        if ($zone !== null) {
            $this->notificationService->notify(
                (int) $zone['user_id'],
                'dns',
                $this->translator->trans('notification.dns.dnssec_disabled_title'),
                $this->translator->trans('notification.dns.dnssec_disabled_message', ['%domain%' => rtrim($pdnsZoneName, '.')]),
            );

            $this->webhookService->dispatch('dnssec.disabled', [
                'zone' => ['id' => (string) $zoneId, 'name' => rtrim($pdnsZoneName, '.')],
            ], (int) $zone['user_id']);
        }
    }

    /**
     * Start the rotation of a key of the given type ("ksk"/"zsk"): create a fresh active key
     * next to the present one, propagate the signing change to the public slave nameservers
     * (rectify + SOA serial bump + NOTIFY, best-effort) and audit-log it.
     *
     * Both keys sign from now on, because resolvers hold the old DNSKEY set in their caches
     * and, for a KSK, the parent zone still publishes the old DS record. The old ZSK is
     * recorded for deletion after the grace period right away. The old KSK is not: only
     * the user knows when the registrar has the new DS record, see completeKskRollover().
     *
     * @throws DnssecStateException if a rotation of this type is still running
     * @throws PowerDnsException
     */
    public function rotateKey(int $zoneId, string $pdnsZoneName, string $keyType): void
    {
        $this->recordService->withZoneLock($pdnsZoneName, function () use ($zoneId, $pdnsZoneName, $keyType): void {
            $oldKeyIds = $this->activeKeyIds($pdnsZoneName, $keyType);
            if (count($oldKeyIds) > 1) {
                throw new DnssecStateException(
                    'dnssec.error.rotation_in_progress',
                    sprintf('The previous %s rotation is not finished.', strtoupper($keyType)),
                );
            }

            // Before the new key exists: an old key that nobody recorded would never be deleted
            // and block every further rotation. Without a new key the cleanup drops the record.
            if ($keyType === 'zsk') {
                $this->retireKeys($zoneId, $pdnsZoneName, $keyType, $oldKeyIds);
            }

            $this->powerDnsClient->createCryptokey($pdnsZoneName, [
                'keytype' => $keyType,
                'active' => true,
                'algorithm' => 'ecdsap256sha256',
            ]);
        });

        $this->propagateSigningChange($pdnsZoneName);

        $this->logger->info('DNSSEC {keyType} rotated for zone {zone}', [
            'keyType' => $keyType,
            'zone' => $pdnsZoneName,
        ]);

        $this->auditLogService->logAction('dnssec.key_rotate', 'zone', (string) $zoneId, [
            'domain_name' => rtrim($pdnsZoneName, '.'),
            'key_type' => $keyType,
        ]);
    }

    /**
     * Finish a KSK rotation after the user has replaced the DS record at the registrar.
     *
     * The superseded KSK is recorded for deletion and goes on signing for the grace period,
     * because resolvers keep the old DS record until its TTL has passed.
     *
     * @throws DnssecStateException if no KSK rotation waits for the registrar
     * @throws PowerDnsException
     */
    public function completeKskRollover(int $zoneId, string $pdnsZoneName): void
    {
        $this->recordService->withZoneLock($pdnsZoneName, function () use ($zoneId, $pdnsZoneName): void {
            $waiting = array_values(array_diff(
                $this->activeKeyIds($pdnsZoneName, 'ksk'),
                $this->retiredKeyRepository->findKeyIdsForZone($pdnsZoneName),
            ));
            if (count($waiting) < 2) {
                throw new DnssecStateException('dnssec.error.no_rotation', 'No KSK rotation is waiting for the registrar.');
            }

            $this->retireKeys($zoneId, $pdnsZoneName, 'ksk', array_slice($waiting, 1));
        });

        $this->auditLogService->logAction('dnssec.ksk_rollover_complete', 'zone', (string) $zoneId, [
            'domain_name' => rtrim($pdnsZoneName, '.'),
        ]);
    }

    /**
     * Ids of the active keys of one type, newest first.
     *
     * @return list<int>
     * @throws PowerDnsException
     */
    private function activeKeyIds(string $pdnsZoneName, string $keyType): array
    {
        $ids = [];
        foreach ($this->powerDnsClient->getCryptokeys($pdnsZoneName) as $key) {
            if (($key['keytype'] ?? '') === $keyType && ($key['active'] ?? false) === true) {
                $ids[] = (int) ($key['id'] ?? 0);
            }
        }
        rsort($ids);

        return $ids;
    }

    /**
     * Starts the grace period after which cleanupRetiredKeys() deletes the keys.
     *
     * @param list<int> $keyIds
     */
    private function retireKeys(int $zoneId, string $pdnsZoneName, string $keyType, array $keyIds): void
    {
        $retiredAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        foreach ($keyIds as $keyId) {
            $this->retiredKeyRepository->record($zoneId, $pdnsZoneName, $keyId, $keyType, $retiredAt);
        }
    }

    /**
     * Delete the zone's tracked retired keys whose grace period has elapsed
     * (recorded by rotateKey() and completeKskRollover(), listed by the repository as due at or before
     * `$cutoff`), and return how many cryptokeys were actually deleted.
     *
     * The decision is made against a fresh re-fetch of the live PowerDNS
     * cryptokeys, never the tracking table alone, so the guards hold even if the
     * table is stale:
     *  - a recorded key that is already gone from PowerDNS just has its stale
     *    tracking row dropped (idempotent, not counted as a delete);
     *  - a key is deleted only if a newer active key of its type has taken over;
     *  - a recorded key that is itself the newest active one is never deleted –
     *    its tracking row is dropped instead;
     *  - only keys past the cutoff are ever touched.
     *
     * On `$dryRun` nothing is mutated (no cryptokey delete, no row delete, no
     * propagation): the return value is the count that *would* be deleted. When
     * at least one key is actually deleted, the signing change is propagated to
     * the public slave nameservers once (best-effort, logged).
     *
     * @return int the number of cryptokeys deleted (or, on dry-run, that would be deleted)
     * @throws PowerDnsException on a PowerDNS read/delete failure
     */
    public function cleanupRetiredKeys(int $zoneId, string $pdnsZoneName, string $cutoff, bool $dryRun = false): int
    {
        $dueRows = $this->retiredKeyRepository->findDueForZone($pdnsZoneName, $cutoff);
        if ($dueRows === []) {
            return 0;
        }

        // Re-fetch the live cryptokeys once and decide against that, not the
        // (possibly stale) tracking table.
        $liveKeys = $this->powerDnsClient->getCryptokeys($pdnsZoneName);

        /** @var array<int, array<string, mixed>> $liveById */
        $liveById = [];
        /** @var array<string, int> $newestActive highest active key id by type */
        $newestActive = [];
        foreach ($liveKeys as $liveKey) {
            $liveId = (int) ($liveKey['id'] ?? 0);
            if ($liveId <= 0) {
                continue;
            }
            $liveById[$liveId] = $liveKey;
            if (($liveKey['active'] ?? false) === true) {
                $type = (string) ($liveKey['keytype'] ?? '');
                $newestActive[$type] = max($newestActive[$type] ?? 0, $liveId);
            }
        }

        $deleted = 0;
        $mutated = false;

        foreach ($dueRows as $row) {
            $keyId = $row['pdns_key_id'];
            $rowId = $row['id'];

            // Idempotent: the recorded key is already gone from PowerDNS -> the
            // tracking row is stale; drop it and reconcile (not a delete).
            if (!isset($liveById[$keyId])) {
                if (!$dryRun) {
                    $this->retiredKeyRepository->delete($rowId);
                }
                continue;
            }

            $liveKey = $liveById[$keyId];

            $type = (string) ($liveKey['keytype'] ?? '');
            $successor = $newestActive[$type] ?? 0;

            // The key in charge must survive; its tracking row is stale.
            if ($successor === $keyId) {
                if (!$dryRun) {
                    $this->retiredKeyRepository->delete($rowId);
                }
                continue;
            }

            // Without a newer active key this one may be all the zone has.
            if ($successor < $keyId) {
                continue;
            }

            if (!$dryRun) {
                $this->powerDnsClient->deleteCryptokey($pdnsZoneName, $keyId);
                $this->retiredKeyRepository->delete($rowId);
                $this->auditLogService->logAction('dnssec.key_cleanup', 'zone', (string) $zoneId, [
                    'domain_name' => rtrim($pdnsZoneName, '.'),
                    'key_type' => $type,
                ]);
                $mutated = true;
            }

            unset($liveById[$keyId]);
            $deleted++;
        }

        if ($mutated) {
            $this->propagateSigningChange($pdnsZoneName);

            $this->logger->info('DNSSEC cleaned up {count} retired key(s) for zone {zone}', [
                'count' => $deleted,
                'zone' => $pdnsZoneName,
            ]);
        }

        return $deleted;
    }

    /**
     * The zone's DS records (to publish at the registrar), from the active keys.
     *
     * @return list<string>
     * @throws PowerDnsException
     */
    public function getDsRecords(string $pdnsZoneName): array
    {
        $status = $this->getDnssecStatus($pdnsZoneName);

        return $status['ds_records'];
    }

    /**
     * Push a completed signing change out to the public slave nameservers:
     * rectify the master's DNSSEC metadata, then bump the SOA serial (so the
     * slaves re-AXFR the re-signed zone) and NOTIFY them. Best-effort – a
     * PowerDNS failure here is logged and swallowed so it never rolls back the
     * key mutation that already succeeded. Rectify and bump/notify are guarded
     * independently: on a disabled zone rectify may fail (no longer secured)
     * while the serial bump still needs to run so slaves drop the old RRSIGs.
     */
    private function propagateSigningChange(string $pdnsZoneName): void
    {
        try {
            $this->powerDnsClient->rectifyZone($pdnsZoneName);
        } catch (\Throwable $e) {
            $this->logger->warning('DNSSEC rectify failed for zone {zone}: {error}', [
                'zone' => $pdnsZoneName,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $this->bumpSoaSerial($pdnsZoneName);
            $this->powerDnsClient->notifySlaves($pdnsZoneName);
        } catch (\Throwable $e) {
            $this->logger->warning('DNSSEC serial bump / notify failed for zone {zone}: {error}', [
                'zone' => $pdnsZoneName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Re-PATCH the zone apex SOA rrset with its current content unchanged. The
     * zone runs with SOA-EDIT-API=DEFAULT, so any rrset PATCH makes PowerDNS
     * bump the serial monotonically – which is what tells the slaves to AXFR
     * the freshly (re-)signed zone. No-op if the SOA rrset cannot be found.
     */
    private function bumpSoaSerial(string $pdnsZoneName): void
    {
        $zone = $this->powerDnsClient->getZone($pdnsZoneName);

        $rrsets = $zone['rrsets'] ?? [];
        if (!is_array($rrsets)) {
            return;
        }

        foreach ($rrsets as $rrset) {
            if (!is_array($rrset)) {
                continue;
            }
            if (($rrset['type'] ?? null) !== 'SOA' || ($rrset['name'] ?? null) !== $pdnsZoneName) {
                continue;
            }

            $records = $rrset['records'] ?? [];
            if (!is_array($records) || $records === []) {
                return;
            }

            $rebuilt = [];
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $rebuilt[] = [
                    'content' => (string) ($record['content'] ?? ''),
                    'disabled' => (bool) ($record['disabled'] ?? false),
                ];
            }

            if ($rebuilt === []) {
                return;
            }

            $this->powerDnsClient->updateRecords($pdnsZoneName, [[
                'name' => $pdnsZoneName,
                'type' => 'SOA',
                'ttl' => (int) ($rrset['ttl'] ?? 3600),
                'changetype' => 'REPLACE',
                'records' => $rebuilt,
            ]]);

            return;
        }
    }

    /**
     * Parse a PowerDNS DS string ("<key_tag> <algorithm> <digest_type>
     * <digest>") into its fields, keeping the original string as `raw`. Returns
     * null when the string does not have the four expected tokens.
     *
     * @return array{key_tag: int, algorithm: int, digest_type: int, digest: string, raw: string}|null
     */
    private static function parseDs(string $ds): ?array
    {
        $raw = trim($ds);
        $parts = preg_split('/\s+/', $raw, 4);
        if ($parts === false || count($parts) < 4) {
            return null;
        }

        return [
            'key_tag' => (int) $parts[0],
            'algorithm' => (int) $parts[1],
            'digest_type' => (int) $parts[2],
            'digest' => $parts[3],
            'raw' => $raw,
        ];
    }

    /**
     * Parse a DNSKEY string ("<flags> <protocol> <algorithm> <public_key>")
     * into its fields, keeping the original string as `raw`. Returns null when
     * the string does not have the four expected tokens.
     *
     * @return array{flags: int, protocol: int, algorithm: int, public_key: string, raw: string}|null
     */
    private static function parseDnskey(string $dnskey): ?array
    {
        $raw = trim($dnskey);
        $parts = preg_split('/\s+/', $raw, 4);
        if ($parts === false || count($parts) < 4) {
            return null;
        }

        return [
            'flags' => (int) $parts[0],
            'protocol' => (int) $parts[1],
            'algorithm' => (int) $parts[2],
            'public_key' => $parts[3],
            'raw' => $raw,
        ];
    }
}
