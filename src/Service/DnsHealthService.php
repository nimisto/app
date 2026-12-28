<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\DnsProblemRepository;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Periodic health auditor for active zones: walks every active zone in PowerDNS
 * and records, resolves, and tracks DNS problems in the `dns_problems` table.
 * Master zones are checked for a missing/erroring zone, SOA consistency, NS
 * record count and reachability, and DNSSEC key presence; slave (secondary)
 * zones are instead checked for a stalled zone transfer (their SOA/NS/records
 * arrive over AXFR from the customer's primary, so the master-zone checks do not
 * apply). Edge-triggered: admin notifications and user webhooks fire only on
 * newly detected problems, not on every cron run while one persists. Distinct
 * from the synchronous, per-request DnsHealthCheckService.
 *
 * @see PowerDnsClient PowerDNS HTTP API (zone + cryptokey reads)
 * @see DnsProblemRepository `dns_problems` upsert/resolve persistence
 * @see NsGroupService resolves a group's AXFR source addresses for slave-transfer hints
 * @see WebhookService user-facing zone.health.* events
 * @see NotificationService admin alerts
 */
class DnsHealthService
{
    public function __construct(
        private PowerDnsClient $powerDnsClient,
        private DnsProblemRepository $dnsProblemRepository,
        private NotificationService $notificationService,
        private WebhookService $webhookService,
        private TranslatorInterface $translator,
        private Connection $connection,
        private NsGroupService $nsGroupService,
    ) {
    }

    /**
     * @return array{total: int, checked: int, problems_found: int, problems_resolved: int}
     */
    public function checkAllZones(): array
    {
        $zones = $this->connection->fetchAllAssociative(
            'SELECT ud.id, ud.domain_name, ud.pdns_domain_id, ud.dnssec_enabled, ud.type, ud.user_id, ud.ns_group_id, ud.master_ip
             FROM user_domains ud
             WHERE ud.status = :status',
            ['status' => 'active']
        );

        $results = [
            'total' => count($zones),
            'checked' => 0,
            'problems_found' => 0,
            'problems_resolved' => 0,
        ];

        foreach ($zones as $zone) {
            $zoneResults = $this->checkZone($zone);
            $results['checked']++;
            $results['problems_found'] += $zoneResults['problems_found'];
            $results['problems_resolved'] += $zoneResults['problems_resolved'];
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $zone
     * @return array{problems_found: int, problems_resolved: int}
     */
    public function checkZone(array $zone): array
    {
        $now = $this->now();
        $domainId = (int) $zone['id'];
        $domainName = $zone['domain_name'];
        // PowerDNS addresses zones by their canonical name, not the numeric
        // domains.id, so use the FQDN as the zone identifier (as the rest of
        // the codebase does) rather than pdns_domain_id.
        $pdnsId = $domainName . '.';
        $problemsFound = 0;
        $problemsResolved = 0;
        $newProblems = 0;

        // 1. Check zone exists in PowerDNS
        try {
            $pdnsZone = $this->powerDnsClient->getZone($pdnsId);
        } catch (\Throwable $e) {
            if ($e->getCode() === 404) {
                $isNew = $this->dnsProblemRepository->upsert($domainId, $domainName, 'zone_missing', [
                    'message' => 'Zone not found in PowerDNS',
                ], 'critical', $now);
                $newProblems += (int) $isNew;
                $problemsFound++;

                // Edge-triggered: only raise the admin notification on first
                // detection, not on every health-check run while it persists.
                if ($isNew) {
                    $this->notificationService->notifyAdmins(
                        'dns',
                        $this->translator->trans('notification.admin.zone_missing_pdns_title'),
                        $this->translator->trans('notification.admin.zone_missing_pdns_message', [
                            '%domain%' => $domainName,
                        ]),
                    );
                }
            } else {
                $newProblems += (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'zone_error', [
                    'message' => $e->getMessage(),
                ], 'high', $now);
                $problemsFound++;
            }

            // Edge-triggered: only notify the user's webhook when the problem is
            // newly detected, not on every health-check run while it persists.
            $userId = isset($zone['user_id']) ? (int) $zone['user_id'] : null;
            if ($userId !== null && $newProblems > 0) {
                $this->webhookService->dispatch('zone.health.problem', [
                    'zone' => ['id' => (string) $domainId, 'name' => $domainName],
                    'problems_found' => $newProblems,
                ], $userId);
            }

            return ['problems_found' => $problemsFound, 'problems_resolved' => $problemsResolved];
        }

        // Zone exists – resolve any prior zone_missing/zone_error problems
        $problemsResolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'zone_missing', $now);
        $problemsResolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'zone_error', $now);

        if (($zone['type'] ?? 'master') === 'slave') {
            // Slave (secondary) zones receive their SOA, NS and records over AXFR
            // from the customer's primary, so the master-zone SOA/NS/DNSSEC checks
            // below do not apply. Instead detect a stalled transfer (an empty zone)
            // and record the IP the customer must allow on their primary.
            $slaveCheck = $this->checkSlaveTransfer($zone, $pdnsZone, $domainId, $domainName, $now);
            $problemsFound += $slaveCheck['found'];
            $problemsResolved += $slaveCheck['resolved'];
            $newProblems += $slaveCheck['new'];
        } else {
            // 2. Check SOA record consistency
            $soaCheck = $this->checkSoaConsistency($pdnsZone, $domainId, $domainName, $now);
            $problemsFound += $soaCheck['found'];
            $problemsResolved += $soaCheck['resolved'];
            $newProblems += $soaCheck['new'];

            // 3. Check NS records
            $nsCheck = $this->checkNsRecords($pdnsZone, $domainId, $domainName, $now);
            $problemsFound += $nsCheck['found'];
            $problemsResolved += $nsCheck['resolved'];
            $newProblems += $nsCheck['new'];

            // 4. Check DNSSEC chain if enabled
            if (!empty($zone['dnssec_enabled'])) {
                $dnssecCheck = $this->checkDnssecStatus($pdnsId, $domainId, $domainName, $now);
                $problemsFound += $dnssecCheck['found'];
                $problemsResolved += $dnssecCheck['resolved'];
                $newProblems += $dnssecCheck['new'];
            }
        }

        // 5. Dispatch webhook events for health changes. zone.health.problem is
        // edge-triggered on newly detected problems only ($newProblems), so a
        // persistent issue does not re-fire the webhook on every cron run;
        // zone.health.resolved is already edge-triggered via the resolved count.
        $userId = isset($zone['user_id']) ? (int) $zone['user_id'] : null;
        if ($userId !== null) {
            if ($newProblems > 0) {
                $this->webhookService->dispatch('zone.health.problem', [
                    'zone' => ['id' => (string) $domainId, 'name' => $domainName],
                    'problems_found' => $newProblems,
                ], $userId);
            }
            if ($problemsResolved > 0) {
                $this->webhookService->dispatch('zone.health.resolved', [
                    'zone' => ['id' => (string) $domainId, 'name' => $domainName],
                    'problems_resolved' => $problemsResolved,
                ], $userId);
            }
        }

        return ['problems_found' => $problemsFound, 'problems_resolved' => $problemsResolved];
    }

    /**
     * @param array<string, mixed> $pdnsZone
     * @return array{found: int, resolved: int, new: int}
     */
    private function checkSoaConsistency(array $pdnsZone, int $domainId, string $domainName, string $now): array
    {
        $found = 0;
        $resolved = 0;
        $new = 0;

        $rrsets = $pdnsZone['rrsets'] ?? [];
        $soaRecord = null;

        foreach ($rrsets as $rrset) {
            if (($rrset['type'] ?? '') === 'SOA') {
                $soaRecord = $rrset;
                break;
            }
        }

        if ($soaRecord === null) {
            $new += (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'soa_missing', [
                'message' => 'No SOA record found',
            ], 'critical', $now);
            $found++;
        } else {
            $resolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'soa_missing', $now);

            $records = $soaRecord['records'] ?? [];
            if (!empty($records)) {
                $content = $records[0]['content'] ?? '';
                $parts = preg_split('/\s+/', $content);

                if (count($parts) >= 7) {
                    $serial = (int) ($parts[2] ?? 0);
                    $refresh = (int) ($parts[3] ?? 0);
                    $retry = (int) ($parts[4] ?? 0);
                    $expire = (int) ($parts[5] ?? 0);

                    if ($refresh < 300) {
                        $new += (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'soa_low_refresh', [
                            'message' => sprintf('SOA refresh value (%d) is very low', $refresh),
                            'refresh' => $refresh,
                        ], 'low', $now);
                        $found++;
                    } else {
                        $resolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'soa_low_refresh', $now);
                    }

                    if ($expire < 604800) {
                        $new += (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'soa_low_expire', [
                            'message' => sprintf('SOA expire value (%d) is below recommended minimum (604800)', $expire),
                            'expire' => $expire,
                        ], 'low', $now);
                        $found++;
                    } else {
                        $resolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'soa_low_expire', $now);
                    }
                }
            }
        }

        return ['found' => $found, 'resolved' => $resolved, 'new' => $new];
    }

    /**
     * @param array<string, mixed> $pdnsZone
     * @return array{found: int, resolved: int, new: int}
     */
    private function checkNsRecords(array $pdnsZone, int $domainId, string $domainName, string $now): array
    {
        $found = 0;
        $resolved = 0;
        $new = 0;

        $rrsets = $pdnsZone['rrsets'] ?? [];
        $nsRecords = [];

        foreach ($rrsets as $rrset) {
            if (($rrset['type'] ?? '') === 'NS' && ($rrset['name'] ?? '') === $domainName . '.') {
                foreach ($rrset['records'] ?? [] as $record) {
                    $nsRecords[] = $record['content'] ?? '';
                }
            }
        }

        if (empty($nsRecords)) {
            $new += (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'ns_missing', [
                'message' => 'No NS records found at zone apex',
            ], 'critical', $now);
            $found++;
        } else {
            $resolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'ns_missing', $now);

            if (count($nsRecords) < 2) {
                $new += (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'ns_insufficient', [
                    'message' => sprintf('Only %d NS record(s) found; at least 2 recommended', count($nsRecords)),
                    'count' => count($nsRecords),
                ], 'medium', $now);
                $found++;
            } else {
                $resolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'ns_insufficient', $now);
            }
        }

        // Check NS server reachability
        foreach ($nsRecords as $ns) {
            $ns = rtrim($ns, '.');
            $reachable = $this->checkNsReachability($ns);

            if (!$reachable) {
                $new += (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'ns_unreachable', [
                    'message' => sprintf('NS server %s is not responding to DNS queries', $ns),
                    'nameserver' => $ns,
                ], 'high', $now);
                $found++;
            }
        }

        return ['found' => $found, 'resolved' => $resolved, 'new' => $new];
    }

    /**
     * Detect a stalled zone transfer on a slave (secondary) zone. A slave that has
     * transferred carries the primary's SOA (plus its NS and records); an absent
     * SOA means the AXFR has not succeeded - almost always because the customer's
     * primary does not allow zone transfer from this instance's AXFR source
     * addresses. The recorded `slave_no_transfer` problem carries them as
     * `axfr_source_ips` - IPv4 and IPv6, since the transfer leaves from whichever
     * family the primary is reached on - plus the configured master IP, so the
     * panel and the zone.health webhook can tell the user exactly what to add to
     * their primary's allow-transfer ACL.
     *
     * @param array<string, mixed> $zone     the `user_domains` row (uses `ns_group_id`, `master_ip`)
     * @param array<string, mixed> $pdnsZone the PowerDNS zone (its `rrsets`)
     * @return array{found: int, resolved: int, new: int}
     */
    private function checkSlaveTransfer(array $zone, array $pdnsZone, int $domainId, string $domainName, string $now): array
    {
        $hasSoa = false;
        foreach ($pdnsZone['rrsets'] ?? [] as $rrset) {
            if (($rrset['type'] ?? '') === 'SOA') {
                $hasSoa = true;
                break;
            }
        }

        if ($hasSoa) {
            return ['found' => 0, 'resolved' => $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'slave_no_transfer', $now), 'new' => 0];
        }

        $details = ['message' => 'Slave zone has not transferred from its primary - the primary is likely refusing AXFR'];
        $axfrIps = $this->axfrSourceIps($zone);
        if ($axfrIps !== []) {
            $details['axfr_source_ips'] = $axfrIps;
        }
        if (!empty($zone['master_ip'])) {
            $details['master_ip'] = (string) $zone['master_ip'];
        }

        $new = (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'slave_no_transfer', $details, 'high', $now);

        return ['found' => 1, 'resolved' => 0, 'new' => $new];
    }

    /**
     * The AXFR source addresses for a zone's NS group - both families, since a
     * secondary whose primary is reached over IPv6 transfers from our IPv6 and an
     * ACL naming only the IPv4 could never match. Resolved through the same choke
     * point the panel displays and zone creation uses
     * ({@see NsGroupService::getAxfrSourceIps}), so the problem detail, the
     * banner on the zone page and the zone's real masters list cannot drift
     * apart. Empty when the zone has no group or the group has no address.
     *
     * @param array<string, mixed> $zone
     *
     * @return list<string>
     */
    private function axfrSourceIps(array $zone): array
    {
        $groupId = isset($zone['ns_group_id']) ? (int) $zone['ns_group_id'] : 0;
        if ($groupId <= 0) {
            return [];
        }

        return $this->nsGroupService->getAxfrSourceIps($groupId);
    }

    /**
     * @return array{found: int, resolved: int, new: int}
     */
    private function checkDnssecStatus(string $pdnsId, int $domainId, string $domainName, string $now): array
    {
        $found = 0;
        $resolved = 0;
        $new = 0;

        try {
            $keys = $this->powerDnsClient->getCryptokeys($pdnsId);

            if (empty($keys)) {
                $isNew = $this->dnsProblemRepository->upsert($domainId, $domainName, 'dnssec_no_keys', [
                    'message' => 'DNSSEC enabled but no cryptographic keys found',
                ], 'high', $now);
                $new += (int) $isNew;
                $found++;

                if ($isNew) {
                    $this->notificationService->notifyAdmins(
                        'dns',
                        $this->translator->trans('notification.admin.dnssec_invalid_title'),
                        $this->translator->trans('notification.admin.dnssec_invalid_message', [
                            '%domain%' => $domainName,
                        ]),
                    );
                }
            } else {
                $resolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'dnssec_no_keys', $now);

                $hasKsk = false;
                $hasZsk = false;
                foreach ($keys as $key) {
                    if ($key['keytype'] === 'ksk' || $key['keytype'] === 'csk') {
                        $hasKsk = true;
                    }
                    if ($key['keytype'] === 'zsk' || $key['keytype'] === 'csk') {
                        $hasZsk = true;
                    }
                }

                if (!$hasKsk) {
                    $isNew = $this->dnsProblemRepository->upsert($domainId, $domainName, 'dnssec_no_ksk', [
                        'message' => 'No KSK (Key Signing Key) found',
                    ], 'high', $now);
                    $new += (int) $isNew;
                    $found++;

                    if ($isNew) {
                        $this->notificationService->notifyAdmins(
                            'dns',
                            $this->translator->trans('notification.admin.dnssec_invalid_title'),
                            $this->translator->trans('notification.admin.dnssec_invalid_message', [
                                '%domain%' => $domainName,
                            ]),
                        );
                    }
                } else {
                    $resolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'dnssec_no_ksk', $now);
                }

                if (!$hasZsk) {
                    $isNew = $this->dnsProblemRepository->upsert($domainId, $domainName, 'dnssec_no_zsk', [
                        'message' => 'No ZSK (Zone Signing Key) found',
                    ], 'high', $now);
                    $new += (int) $isNew;
                    $found++;

                    if ($isNew) {
                        $this->notificationService->notifyAdmins(
                            'dns',
                            $this->translator->trans('notification.admin.dnssec_invalid_title'),
                            $this->translator->trans('notification.admin.dnssec_invalid_message', [
                                '%domain%' => $domainName,
                            ]),
                        );
                    }
                } else {
                    $resolved += $this->dnsProblemRepository->resolveByDomainAndType($domainId, 'dnssec_no_zsk', $now);
                }
            }
        } catch (\Throwable $e) {
            $new += (int) $this->dnsProblemRepository->upsert($domainId, $domainName, 'dnssec_check_error', [
                'message' => 'Failed to check DNSSEC status: ' . $e->getMessage(),
            ], 'medium', $now);
            $found++;
        }

        return ['found' => $found, 'resolved' => $resolved, 'new' => $new];
    }

    private function checkNsReachability(string $nameserver): bool
    {
        $result = @dns_get_record($nameserver, DNS_A);

        if ($result === false || empty($result)) {
            $result = @dns_get_record($nameserver, DNS_AAAA);
        }

        return $result !== false && !empty($result);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
