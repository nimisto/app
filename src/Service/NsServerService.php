<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\PowerDnsException;
use App\Repository\NsGroupServerRepository;
use App\Repository\NsServerRepository;
use App\Repository\UserDomainRepository;
use App\Validator\ValidationHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Manage the individual nameservers (the `ns_servers` table): admin CRUD,
 * connection / health probing of each server's PowerDNS API, and building a
 * per-server PowerDnsClient (createClientForServer) used to provision and drain
 * slave zones. Mutations that change a server's identity (IP, master role,
 * hostname) or its published position (sort order) re-sync or drain the affected
 * groups' zones and refresh the AXFR allow-list. The hostname of a server
 * already serving zones is locked against in-place rename (it is published
 * delegation).
 *
 * @see PowerDnsClient the per-server client this builds
 * @see NsGroupService groups that bundle these servers
 * @see \App\Repository\NsServerRepository the `ns_servers` table
 */
class NsServerService
{
    private const MAX_NAME_LENGTH = 100;
    private const MAX_HOSTNAME_LENGTH = 255;
    private const MAX_SORT_ORDER = 9999;
    public function __construct(
        private NsServerRepository $nsServerRepository,
        private NsGroupServerRepository $nsGroupServerRepository,
        private UserDomainRepository $userDomainRepository,
        private HttpClientInterface $httpClient,
        private AuditLogService $auditLogService,
        private PdnsConfigService $pdnsConfigService,
        private LoggerInterface $logger,
        private CredentialEncryptionService $encryptionService,
        private string $pdnsApiUrl = '',
        private string $pdnsApiKey = '',
    ) {
    }

    /**
     * All NS servers. Each is an `ns_servers` row – see getServerById().
     *
     * @return list<array<string, mixed>>
     */
    public function getAllServers(): array
    {
        return $this->nsServerRepository->findAll();
    }

    /**
     * One NS server by id, or null. Canonical `ns_servers` row (columns incl.
     * id, name, hostname, ip_address, ipv6_address, api_url, api_tls_pin, api_key, location,
     * is_active, is_master, health_status, health_consecutive_failures,
     * created_at, updated_at) – see docs/architecture/02-database-schema.md.
     *
     * @return array<string, mixed>|null
     */
    public function getServerById(int $id): ?array
    {
        return $this->nsServerRepository->findById($id);
    }

    /**
     * Active NS servers. Each is an `ns_servers` row – see getServerById().
     *
     * @return list<array<string, mixed>>
     */
    public function getActiveServers(): array
    {
        return $this->nsServerRepository->findActive();
    }

    /**
     * Create an NS server, audit-log it, and refresh the PowerDNS AXFR
     * allow-list. Master servers with blank API fields inherit the panel's
     * PowerDNS credentials. Validates first; on failure returns the error map.
     *
     * @param int $sortOrder position within its groups' NS lists – the lowest one wins the SOA MNAME; ties break on hostname
     * @param string|null $apiTlsPin base64 SHA-256 of the public key the API presents; null trusts certificate authorities
     * @return int|array<string, string|TranslatableMessage> the new server id, or a field => validation-error map
     */
    public function createServer(string $name, string $hostname, string $ipAddress, ?string $ipv6Address, string $apiUrl, string $apiKey, ?string $location, bool $isActive, bool $isMaster = false, int $sortOrder = 0, ?string $apiTlsPin = null): int|array
    {
        $apiTlsPin = $this->normalizePin($apiTlsPin);
        $errors = $this->validateServer($name, $hostname, $ipAddress, $ipv6Address, $apiUrl, $apiKey, $isMaster, null, $sortOrder, $apiTlsPin);

        if ($errors !== []) {
            return $errors;
        }

        [$apiUrl, $apiKey] = $this->resolveApiCredentials($apiUrl, $apiKey, $isMaster);
        $ipv6Address = $this->normalizeIpv6($ipv6Address);

        $id = $this->nsServerRepository->create([
            'name' => $name,
            'hostname' => $hostname,
            'ip_address' => $ipAddress,
            'ipv6_address' => $ipv6Address,
            'api_url' => $apiUrl,
            'api_tls_pin' => $apiTlsPin,
            'api_key' => $this->encryptionService->encrypt(['key' => $apiKey]),
            'location' => $location,
            'is_active' => $isActive ? 1 : 0,
            'is_master' => $isMaster ? 1 : 0,
            'sort_order' => $sortOrder,
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('ns_server.create', 'ns_server', (string) $id, [
            'name' => $name,
            'hostname' => $hostname,
            'ip' => $ipAddress,
            'ipv6' => $ipv6Address,
            'sort_order' => $sortOrder,
        ]);

        $this->pdnsConfigService->syncAxfrIps();

        return $id;
    }

    /**
     * Update an NS server. Rejects an in-place hostname change while the server
     * still serves zones (returns `hostname` => `admin.ns_server.hostname_locked`).
     * A changed IP (v4/v6), master role, or sort order marks the server's groups'
     * zones pending re-sync. A blank API key keeps the stored one while the API URL
     * is unchanged. Audit-logs and refreshes the AXFR allow-list.
     * Validates first; on failure returns the error map.
     *
     * @param int $sortOrder position within its groups' NS lists – the lowest one wins the SOA MNAME; ties break on hostname
     * @param string|null $apiTlsPin base64 SHA-256 of the public key the API presents; null trusts certificate authorities
     * @return array<string, string|TranslatableMessage> field => validation-error map (empty on success)
     */
    public function updateServer(int $id, string $name, string $hostname, string $ipAddress, ?string $ipv6Address, string $apiUrl, string $apiKey, ?string $location, bool $isActive, bool $isMaster = false, int $sortOrder = 0, ?string $apiTlsPin = null): array
    {
        $existing = $this->nsServerRepository->findById($id);

        // The form never shows the stored key; a blank field keeps it, but only for the same
        // address, or the key could be sent to a server of the editor's choice.
        if (trim($apiKey) === '' && $existing !== null && trim($apiUrl) === $existing['api_url']) {
            try {
                $apiKey = $this->encryptionService->decrypt($existing['api_key'])['key'];
            } catch (\RuntimeException $e) {
                // APP_SECRET has changed: the key has to be entered again.
                $this->logger->warning('Failed to decrypt the API key of server {server}', ['server' => $existing['hostname'], 'error' => $e->getMessage()]);
            }
        }

        $apiTlsPin = $this->normalizePin($apiTlsPin);
        $errors = $this->validateServer($name, $hostname, $ipAddress, $ipv6Address, $apiUrl, $apiKey, $isMaster, $id, $sortOrder, $apiTlsPin);

        if ($errors !== []) {
            return $errors;
        }

        $ipv6Address = $this->normalizeIpv6($ipv6Address);

        // A nameserver hostname is a published identity: registrars delegate to
        // it and glue records point at it. Renaming it in place for a server
        // that already serves zones silently breaks delegation for every domain
        // in this server's groups. The safe path is add-new-NS / drain /
        // remove-old, never an in-place rename.
        if ($existing !== null
            && trim($hostname) !== ($existing['hostname'] ?? '')
            && $this->serverHasActiveZones($id)
        ) {
            return ['hostname' => 'admin.ns_server.hostname_locked'];
        }

        [$apiUrl, $apiKey] = $this->resolveApiCredentials($apiUrl, $apiKey, $isMaster);

        $this->nsServerRepository->update($id, [
            'name' => $name,
            'hostname' => $hostname,
            'ip_address' => $ipAddress,
            'ipv6_address' => $ipv6Address,
            'api_url' => $apiUrl,
            'api_tls_pin' => $apiTlsPin,
            'api_key' => $this->encryptionService->encrypt(['key' => $apiKey]),
            'location' => $location,
            'is_active' => $isActive ? 1 : 0,
            'is_master' => $isMaster ? 1 : 0,
            'sort_order' => $sortOrder,
            'updated_at' => $this->now(),
        ]);

        $this->auditLogService->logAction('ns_server.update', 'ns_server', (string) $id, [
            'name' => $name,
            'hostname' => $hostname,
            'ip' => $ipAddress,
            'ipv6' => $ipv6Address,
            'sort_order' => $sortOrder,
        ]);

        // A changed IP (v4 or v6) or master role invalidates the slave zones
        // already on this server's groups (wrong AXFR master). A changed sort
        // order changes what the zones publish: the NS rrset sequence and, for
        // the new first server of a group, the SOA MNAME. Without a re-sync the
        // new order would only reach zones that happen to sync later, leaving
        // the group's zones disagreeing about their primary. Re-sync them
        // asynchronously.
        $ipChanged = $existing !== null && ($existing['ip_address'] ?? '') !== $ipAddress;
        $ipv6Changed = $existing !== null && ($existing['ipv6_address'] ?? null) !== $ipv6Address;
        $masterChanged = $existing !== null && (bool) ($existing['is_master'] ?? false) !== $isMaster;
        $sortOrderChanged = $existing !== null && (int) ($existing['sort_order'] ?? 0) !== $sortOrder;
        if ($ipChanged || $ipv6Changed || $masterChanged || $sortOrderChanged) {
            foreach ($this->nsGroupServerRepository->findGroupsByServerId($id) as $group) {
                $this->userDomainRepository->markGroupPending((int) $group['id']);
            }
        }

        $this->pdnsConfigService->syncAxfrIps();

        return [];
    }

    /**
     * Whether any group this server belongs to has active zones.
     */
    private function serverHasActiveZones(int $serverId): bool
    {
        foreach ($this->nsGroupServerRepository->findGroupsByServerId($serverId) as $group) {
            if ($this->userDomainRepository->countByNsGroup((int) $group['id']) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Preview the impact of deleting a server: how many groups it belongs to
     * and how many zones those groups hold.
     *
     * @return array{affected_groups: int, affected_zones: int}
     */
    public function getServerDeletionImpact(int $id): array
    {
        $groups = $this->nsGroupServerRepository->findGroupsByServerId($id);
        $affectedZones = 0;

        foreach ($groups as $group) {
            $affectedZones += $this->userDomainRepository->countByNsGroup((int) $group['id']);
        }

        return [
            'affected_groups' => count($groups),
            'affected_zones' => $affectedZones,
        ];
    }

    /**
     * Delete an NS server: drain its slave zone copies (never a master/panel
     * server), detach it from all groups, remove the row, mark the affected
     * groups' zones pending so their NS records rebuild without the departed
     * hostname, audit-log, and refresh the AXFR allow-list.
     */
    public function deleteServer(int $id): void
    {
        $server = $this->nsServerRepository->findById($id);

        // Capture affected groups before detaching the server from them.
        $affectedGroupIds = array_map(
            static fn (array $group): int => (int) $group['id'],
            $this->nsGroupServerRepository->findGroupsByServerId($id)
        );

        // Remove this server's slave copies of the group zones so it stops
        // answering for them once it leaves. Never drain a master (panel)
        // server – it holds the authoritative data.
        if ($server !== null && empty($server['is_master'])) {
            $this->drainSlaveZonesFromServer($server, $affectedGroupIds);
        }

        $this->nsGroupServerRepository->removeServerFromAllGroups($id);
        $this->nsServerRepository->delete($id);

        // Rebuild the remaining zones' NS records without the departed hostname.
        foreach ($affectedGroupIds as $groupId) {
            $this->userDomainRepository->markGroupPending($groupId);
        }

        $this->auditLogService->logAction('ns_server.delete', 'ns_server', (string) $id, [
            'name' => $server['name'] ?? null,
            'hostname' => $server['hostname'] ?? null,
        ]);

        $this->pdnsConfigService->syncAxfrIps();
    }

    /**
     * Drain one NS group's slave zones from servers that have just left that
     * group (membership unchecked, server itself kept). Master (panel) servers
     * are skipped – they hold the authoritative data. Best-effort: zones that
     * are already absent on the server are ignored.
     *
     * @param int[] $serverIds
     */
    public function drainGroupFromServers(int $nsGroupId, array $serverIds): void
    {
        foreach ($serverIds as $serverId) {
            $server = $this->nsServerRepository->findById((int) $serverId);

            if ($server === null || !empty($server['is_master'])) {
                continue;
            }

            $this->drainGroupZonesFromServer($server, $nsGroupId);
        }
    }

    /**
     * Remove **one** zone's copy from an NS group's slave servers – the drain a
     * zone that has moved to another group needs, once its grace period has
     * elapsed.
     *
     * Deliberately not {@see drainGroupFromServers()}: that one is group-wide and
     * deletes every zone of the group from the server, which here would wipe
     * other customers' zones off nameservers that are still serving them.
     *
     * A server that cannot be reached is logged and skipped, never thrown, so
     * one unreachable nameserver does not stop the drain on the rest. That makes
     * the return value the **only** signal the caller gets, which is why it
     * reports failures separately: the removal count cannot answer "is this zone
     * gone from every member I asked about", because a server that never held a
     * copy answers 404 and is deliberately counted as a removal – "nothing to
     * remove" is the outcome the drain wants, and treating it as a failure would
     * keep a caller's tracking row open forever. A caller that closes such a row
     * must therefore key that on `failed === 0`.
     *
     * @param string    $pdnsName         PowerDNS canonical zone name (with trailing dot)
     * @param list<int> $excludeServerIds servers that must keep the copy – the
     *        members of the zone's current group. Two groups may share member
     *        servers, and draining a shared one would remove the zone from a
     *        server that is still supposed to answer for it.
     * @return array{removed: int, failed: int} `removed` = servers the copy is
     *         gone from (an already-absent zone counts, the delete 404s and is
     *         swallowed); `failed` = servers that could not be reached. Only
     *         `failed === 0` means every non-excluded member of the group is
     *         clear
     */
    public function removeZoneFromGroupServers(string $pdnsName, int $nsGroupId, array $excludeServerIds = []): array
    {
        $removed = 0;
        $failed = 0;

        foreach ($this->nsGroupServerRepository->findSlaveServersByGroupId($nsGroupId) as $server) {
            // findSlaveServersByGroupId() already excludes masters; the explicit
            // guard matches drainGroupFromServers() and keeps a future caller
            // that hands us a different list safe – a master (panel) server
            // holds the authoritative data and is never drained.
            if (!empty($server['is_master'])) {
                continue;
            }

            if (in_array((int) $server['id'], $excludeServerIds, true)) {
                continue;
            }

            try {
                $this->createClientForServer($server)->deleteZone($pdnsName);
                $removed++;
            } catch (PowerDnsException $e) {
                if ($e->getCode() === 404) {
                    // The server does not have the zone: the outcome this drain
                    // wants, reached early. Counting it as a failure would keep a
                    // caller's tracking row open forever over a server that never
                    // held a copy.
                    $removed++;

                    continue;
                }

                $failed++;
                $this->logRemovalFailure($pdnsName, $server, $e);
            } catch (\Throwable $e) {
                $failed++;
                $this->logRemovalFailure($pdnsName, $server, $e);
            }
        }

        return ['removed' => $removed, 'failed' => $failed];
    }

    /**
     * @param array<string, mixed> $server
     */
    private function logRemovalFailure(string $pdnsName, array $server, \Throwable $e): void
    {
        $this->logger->warning('Failed to remove zone {zone} from server {server}: {error}', [
            'zone' => $pdnsName,
            'server' => $server['hostname'] ?? (string) ($server['id'] ?? ''),
            'error' => $e->getMessage(),
        ]);
    }

    /**
     * Best-effort removal of a departing server's slave zones for every zone in
     * the given groups. Ignores zones that are already absent on the server.
     *
     * @param array<string, mixed> $server
     * @param int[] $groupIds
     */
    private function drainSlaveZonesFromServer(array $server, array $groupIds): void
    {
        foreach ($groupIds as $groupId) {
            $this->drainGroupZonesFromServer($server, $groupId);
        }
    }

    /**
     * Delete every zone of a single NS group from one server, copies of secondary zones included.
     *
     * @param array<string, mixed> $server
     */
    private function drainGroupZonesFromServer(array $server, int $nsGroupId): void
    {
        foreach ($this->userDomainRepository->findActiveByNsGroup($nsGroupId) as $zone) {
            try {
                $this->createClientForServer($server)->deleteZone($zone['domain_name'] . '.');
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to drain zone {zone} from server {server}: {error}', [
                    'zone' => $zone['domain_name'],
                    'server' => $server['hostname'] ?? (string) ($server['id'] ?? ''),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Probe a server by id (the admin "Test connection" action).
     *
     * @return array{success: bool, version?: string, daemon_type?: string, error?: string}
     */
    public function testConnection(int $id): array
    {
        $server = $this->nsServerRepository->findById($id);

        if ($server === null) {
            return ['success' => false, 'error' => 'Server not found'];
        }

        return $this->probeServer($server);
    }

    /**
     * Probe a single server's PowerDNS API and return the result.
     *
     * Shared by the manual "Test connection" action and the automated
     * health-check command. Uses a short timeout so a dead server fails fast.
     *
     * @param array<string, mixed> $server
     *
     * @return array{success: bool, version?: string, daemon_type?: string, error?: string}
     */
    public function probeServer(array $server): array
    {
        try {
            $info = $this->createClientForServer($server, 5.0)->getServerInfo();

            return [
                'success' => true,
                'version' => $info['version'] ?? 'unknown',
                'daemon_type' => $info['daemon_type'] ?? 'unknown',
            ];
        } catch (PowerDnsException $e) {
            return [
                'success' => false,
                'error' => $e->getPdnsError() ?: $e->getMessage(),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Probe every active server, persist the result, and report state changes.
     *
     * Admins are alerted only when a server reaches $alertThreshold consecutive
     * failures (filtering transient blips) and once when it recovers, so a
     * sustained outage produces a single alert rather than one per run.
     *
     * @return list<array{
     *     server: array<string, mixed>,
     *     status: string,
     *     error: ?string,
     *     consecutive_failures: int,
     *     newly_down: bool,
     *     recovered: bool
     * }>
     */
    public function runHealthChecks(int $alertThreshold = 2): array
    {
        $events = [];
        $now = $this->now();

        foreach ($this->nsServerRepository->findActive() as $server) {
            $previousStatus = $server['health_status'] ?? 'unknown';
            $previousFailures = (int) ($server['health_consecutive_failures'] ?? 0);

            $result = $this->probeServer($server);

            if ($result['success']) {
                $status = 'ok';
                $error = null;
                $failures = 0;
                // Recovery alert only when we had previously crossed the threshold.
                $recovered = $previousStatus === 'error' && $previousFailures >= $alertThreshold;
                $newlyDown = false;
            } else {
                $status = 'error';
                $error = mb_substr((string) ($result['error'] ?? 'Unknown error'), 0, 500);
                $failures = $previousFailures + 1;
                $recovered = false;
                // Alert exactly once, on the run that reaches the threshold.
                $newlyDown = $failures === $alertThreshold;
            }

            $this->nsServerRepository->updateHealth((int) $server['id'], $status, $error, $failures, $now);

            $events[] = [
                'server' => $server,
                'status' => $status,
                'error' => $error,
                'consecutive_failures' => $failures,
                'newly_down' => $newlyDown,
                'recovered' => $recovered,
            ];
        }

        return $events;
    }

    /**
     * Build a PowerDnsClient bound to one server's API URL/key (optionally with
     * a short timeout for health probes).
     *
     * @param array<string, mixed> $server an `ns_servers` row (uses api_url, api_tls_pin and the encrypted api_key)
     */
    public function createClientForServer(array $server, ?float $timeout = null): PowerDnsClient
    {
        return new PowerDnsClient(
            $server['api_url'],
            $this->encryptionService->decrypt($server['api_key'])['key'],
            $this->httpClient,
            $timeout,
            $server['api_tls_pin'] ?? null,
        );
    }

    /**
     * @return array<string, string|TranslatableMessage>
     */
    private function validateServer(string $name, string $hostname, string $ipAddress, ?string $ipv6Address, string $apiUrl, string $apiKey, bool $isMaster = false, ?int $excludeId = null, int $sortOrder = 0, ?string $apiTlsPin = null): array
    {
        $errors = [];

        $name = trim($name);
        $hostname = trim($hostname);
        $ipAddress = trim($ipAddress);
        $ipv6Address = trim((string) $ipv6Address);
        $apiUrl = trim($apiUrl);
        $apiKey = trim($apiKey);

        if ($name === '') {
            $errors['name'] = 'admin.ns_server.name_required';
        } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $errors['name'] = new TranslatableMessage('validator.string.too_long', ['%max%' => self::MAX_NAME_LENGTH], 'validators');
        }

        if ($hostname === '') {
            $errors['hostname'] = 'admin.ns_server.hostname_required';
        } elseif (mb_strlen($hostname) > self::MAX_HOSTNAME_LENGTH) {
            $errors['hostname'] = new TranslatableMessage('validator.hostname.too_long', [], 'validators');
        } elseif (!ValidationHelper::isValidFqdn($hostname)) {
            $errors['hostname'] = new TranslatableMessage('validator.fqdn.invalid', [], 'validators');
        } elseif ($this->nsServerRepository->hostnameExists($hostname, $excludeId)) {
            $errors['hostname'] = 'admin.ns_server.hostname_exists';
        }

        // The primary address is the IPv4 (A) glue record – keep it strictly
        // IPv4 so the dedicated ipv6_address field owns the AAAA glue.
        if ($ipAddress === '') {
            $errors['ip_address'] = 'admin.ns_server.ip_required';
        } elseif (!ValidationHelper::isValidIpv4($ipAddress)) {
            $errors['ip_address'] = 'admin.ns_server.ip_invalid';
        }

        // IPv6 is optional; when present it must be a valid IPv6 literal.
        if ($ipv6Address !== '' && !ValidationHelper::isValidIpv6($ipv6Address)) {
            $errors['ipv6_address'] = 'admin.ns_server.ipv6_invalid';
        }

        // A master (panel) server uses the panel's own PowerDNS API, taken from
        // the PDNS_API_URL/PDNS_API_KEY env config, so these fields are optional
        // for it. A still-provided URL must be well-formed.
        if ($apiUrl === '') {
            if (!$isMaster) {
                $errors['api_url'] = 'admin.ns_server.api_url_required';
            }
        } elseif (!ValidationHelper::isValidUrl($apiUrl)) {
            $errors['api_url'] = 'admin.ns_server.api_url_invalid';
        } elseif (!$isMaster && $this->sendsKeyInClear($apiUrl)) {
            $errors['api_url'] = 'admin.ns_server.api_url_not_encrypted';
        }

        if ($apiTlsPin !== null) {
            if (preg_match('#^[A-Za-z0-9+/]{43}=\z#', $apiTlsPin) !== 1) {
                $errors['api_tls_pin'] = 'admin.ns_server.api_tls_pin_invalid';
            } elseif (stripos($apiUrl, 'https://') !== 0) {
                $errors['api_tls_pin'] = 'admin.ns_server.api_tls_pin_needs_https';
            }
        }

        if ($apiKey === '' && !$isMaster) {
            $errors['api_key'] = 'admin.ns_server.api_key_required';
        }

        // Ordering is a small hand-maintained scale (0 = first), not an id –
        // keep it inside a range an operator can reason about.
        if ($sortOrder < 0 || $sortOrder > self::MAX_SORT_ORDER) {
            $errors['sort_order'] = new TranslatableMessage(
                'admin.ns_server.sort_order_invalid',
                ['%max%' => self::MAX_SORT_ORDER]
            );
        }

        return $errors;
    }

    /**
     * For a master (panel) server with blank API fields, inherit the panel's
     * own PowerDNS API credentials so the stored record stays functional for
     * health checks and the "Test connection" action.
     *
     * @return array{0: string, 1: string} [apiUrl, apiKey]
     */
    private function resolveApiCredentials(string $apiUrl, string $apiKey, bool $isMaster): array
    {
        if ($isMaster && trim($apiUrl) === '') {
            return [$this->pdnsApiUrl, $this->pdnsApiKey];
        }

        return [$apiUrl, $apiKey];
    }

    /**
     * Whether an API address would carry the key over a public network without encryption: anything but HTTPS,
     * unless the host is a private address or a single-label name, which only a local network resolves.
     */
    private function sendsKeyInClear(string $apiUrl): bool
    {
        if (strtolower((string) parse_url($apiUrl, \PHP_URL_SCHEME)) === 'https') {
            return false;
        }

        $host = trim((string) parse_url($apiUrl, \PHP_URL_HOST), '[]');

        return filter_var($host, \FILTER_VALIDATE_IP) !== false
            ? ValidationHelper::isPublicIpAddress($host)
            : str_contains($host, '.');
    }

    /**
     * A pin as it is stored: without the `sha256//` curl writes in front of it, null when blank.
     */
    private function normalizePin(?string $pin): ?string
    {
        $pin = preg_replace('#^sha256//#', '', trim((string) $pin));

        return $pin !== '' ? $pin : null;
    }

    /**
     * Normalize an optional IPv6 input to a trimmed string or null (so a blank
     * field is stored as NULL rather than an empty string).
     */
    private function normalizeIpv6(?string $ipv6Address): ?string
    {
        $ipv6Address = trim((string) $ipv6Address);

        return $ipv6Address !== '' ? $ipv6Address : null;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
