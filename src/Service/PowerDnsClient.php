<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\PowerDnsException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Thin HTTP client for one PowerDNS authoritative server's REST API (the
 * `/api/v1/servers/localhost` zones, rrsets, and cryptokeys endpoints). All
 * master-side DNS I/O flows through here; the panel never writes the PowerDNS
 * database directly. Every call sends the `X-API-Key` header and raises
 * PowerDnsException carrying the HTTP status on a >= 400 response or a
 * transport failure (status 0). The `$zoneId` arguments are PowerDNS zone ids,
 * i.e. the zone name with a trailing dot.
 *
 * With a pin (base64 SHA-256 of the public key) the server is recognised by exactly that key instead of a
 * certificate authority, which is how the self-signed certificate of a secondary nameserver is trusted.
 *
 * One instance points at the master server (autowired from env); per-slave-
 * server instances are built by NsServerService::createClientForServer().
 *
 * @see PowerDnsException carries the PowerDNS HTTP status code
 * @see NsServerService builds a client per slave server
 * @see ZoneService / RecordService / DnssecService the main callers
 */
class PowerDnsClient
{
    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private HttpClientInterface $httpClient,
        private ?float $timeout = null,
        ?string $tlsPin = null,
    ) {
        if ($tlsPin !== null) {
            // The pin replaces the chain and the name: curl refuses every other public key before it sends anything.
            $this->httpClient = $httpClient->withOptions([
                'peer_fingerprint' => ['pin-sha256' => [$tlsPin]],
                'verify_peer' => false,
                'verify_host' => false,
            ]);
        }
    }

    /**
     * Server metadata (`/servers/localhost`), used as a connectivity probe.
     *
     * @return array<string, mixed>
     * @throws PowerDnsException
     */
    public function getServerInfo(): array
    {
        return $this->request('GET', '/api/v1/servers/localhost');
    }

    /**
     * Create a zone from a raw PowerDNS zone payload (name, kind, rrsets, ...).
     *
     * @param array<string, mixed> $data PowerDNS zone-creation body
     *
     * @return array<string, mixed> the created PowerDNS zone object
     * @throws PowerDnsException
     */
    public function createZone(array $data): array
    {
        return $this->request('POST', '/api/v1/servers/localhost/zones', $data);
    }

    /**
     * Create a Slave/secondary zone that AXFRs from the given master IP(s).
     *
     * @param list<string> $masters master server IPs
     *
     * @return array<string, mixed> the created PowerDNS zone object
     * @throws PowerDnsException
     */
    public function createSlaveZone(string $name, array $masters): array
    {
        return $this->request('POST', '/api/v1/servers/localhost/zones', [
            'name' => $name,
            'kind' => 'Slave',
            'masters' => $masters,
        ]);
    }

    /**
     * Fetch a zone with its rrsets.
     *
     * @return array<string, mixed> the PowerDNS zone object (incl. `rrsets`, `serial`)
     * @throws PowerDnsException
     */
    public function getZone(string $zoneId): array
    {
        return $this->request('GET', '/api/v1/servers/localhost/zones/' . urlencode($zoneId));
    }

    /**
     * Whether the zone exists. A 404 returns false; any other error propagates.
     *
     * @throws PowerDnsException on a non-404 PowerDNS error
     */
    public function zoneExists(string $zoneId): bool
    {
        try {
            $this->request('GET', '/api/v1/servers/localhost/zones/' . urlencode($zoneId));

            return true;
        } catch (PowerDnsException $e) {
            if ($e->getStatusCode() === 404) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * Delete a zone (the caller treats a 404 as already-deleted).
     *
     * @throws PowerDnsException
     */
    public function deleteZone(string $zoneId): void
    {
        $this->request('DELETE', '/api/v1/servers/localhost/zones/' . urlencode($zoneId));
    }

    /**
     * Apply rrset changes to a zone (PATCH; each rrset carries its changetype
     * REPLACE/DELETE).
     *
     * @param list<array<string, mixed>> $rrsets PowerDNS rrset change list
     *
     * @return array<string, mixed>
     * @throws PowerDnsException
     */
    public function updateRecords(string $zoneId, array $rrsets): array
    {
        return $this->request('PATCH', '/api/v1/servers/localhost/zones/' . urlencode($zoneId), [
            'rrsets' => $rrsets,
        ]);
    }

    /**
     * Update an existing zone's master (primary) IPs for AXFR, in place.
     *
     * @param list<string> $masters
     * @throws PowerDnsException
     */
    public function updateZoneMasters(string $zoneId, array $masters): void
    {
        $this->request('PUT', '/api/v1/servers/localhost/zones/' . urlencode($zoneId), [
            'masters' => $masters,
        ]);
    }

    /**
     * Send DNS NOTIFY to the zone's slaves so they AXFR sooner.
     *
     * @throws PowerDnsException
     */
    public function notifySlaves(string $zoneId): void
    {
        $this->request('PUT', '/api/v1/servers/localhost/zones/' . urlencode($zoneId) . '/notify');
    }

    /**
     * Rebuild the zone's DNSSEC metadata (NSEC/NSEC3 chain and ordernames) so
     * the master re-signs a consistent zone after a cryptokey change.
     *
     * @throws PowerDnsException
     */
    public function rectifyZone(string $zoneId): void
    {
        $this->request('PUT', '/api/v1/servers/localhost/zones/' . urlencode($zoneId) . '/rectify');
    }

    /**
     * Export a zone as a BIND-format zone file (raw text).
     *
     * Asks for `text/plain` explicitly: from PowerDNS 5.1 the endpoint answers the
     * HTTP client's default `Accept: *\/*` with a JSON envelope (`{"zone": ...}`)
     * instead of the zone file, while 4.9 and 5.1 both return the file for
     * `text/plain`.
     *
     * @throws PowerDnsException
     */
    public function exportZone(string $zoneId): string
    {
        $options = [
            'headers' => [
                'X-API-Key' => $this->apiKey,
                'Accept' => 'text/plain',
            ],
        ];

        if ($this->timeout !== null) {
            $options['timeout'] = $this->timeout;
        }

        try {
            $response = $this->httpClient->request('GET', $this->baseUrl . '/api/v1/servers/localhost/zones/' . urlencode($zoneId) . '/export', $options);

            $statusCode = $response->getStatusCode();

            if ($statusCode >= 400) {
                throw new PowerDnsException(
                    sprintf('PowerDNS API error: HTTP %d', $statusCode),
                    $statusCode,
                    $response->getContent(false),
                );
            }

            return $response->getContent();
        } catch (TransportExceptionInterface $e) {
            throw new PowerDnsException(
                sprintf('PowerDNS API transport error: %s', $e->getMessage()),
                0,
                $e->getMessage(),
                $e,
            );
        }
    }

    /**
     * Trigger an immediate AXFR re-transfer of a slave zone from its master.
     *
     * @throws PowerDnsException
     */
    public function retransferZone(string $zoneId): void
    {
        $this->request('PUT', '/api/v1/servers/localhost/zones/' . urlencode($zoneId) . '/axfr-retrieve');
    }

    /**
     * List the zone's DNSSEC cryptokeys (KSK/ZSK, with DS material).
     *
     * @return list<array<string, mixed>>
     * @throws PowerDnsException
     */
    public function getCryptokeys(string $zoneId): array
    {
        return $this->requestList('GET', '/api/v1/servers/localhost/zones/' . urlencode($zoneId) . '/cryptokeys');
    }

    /**
     * Create a DNSSEC cryptokey for the zone (keytype/algorithm in $data).
     *
     * @param array<string, mixed> $data cryptokey payload
     *
     * @return array<string, mixed> the created cryptokey
     * @throws PowerDnsException
     */
    public function createCryptokey(string $zoneId, array $data): array
    {
        return $this->request('POST', '/api/v1/servers/localhost/zones/' . urlencode($zoneId) . '/cryptokeys', $data);
    }

    /**
     * Update a cryptokey (e.g. toggle its `active` flag during rollover).
     *
     * @param array<string, mixed> $data fields to change
     * @throws PowerDnsException
     */
    public function updateCryptokey(string $zoneId, int $keyId, array $data): void
    {
        $this->request('PUT', '/api/v1/servers/localhost/zones/' . urlencode($zoneId) . '/cryptokeys/' . $keyId, $data);
    }

    /**
     * Delete a cryptokey from the zone.
     *
     * @throws PowerDnsException
     */
    public function deleteCryptokey(string $zoneId, int $keyId): void
    {
        $this->request('DELETE', '/api/v1/servers/localhost/zones/' . urlencode($zoneId) . '/cryptokeys/' . $keyId);
    }

    /**
     * Server-wide PowerDNS statistics (used by the read-only stats surface).
     *
     * @return array<string, mixed>
     * @throws PowerDnsException
     */
    public function getServerStats(): array
    {
        return $this->request('GET', '/api/v1/servers/localhost/statistics');
    }

    /**
     * Issue a request whose body is a JSON array (list endpoints, e.g.
     * cryptokeys) and decode it to a list.
     *
     * @return list<array<string, mixed>>
     * @throws PowerDnsException on a >= 400 response or transport error
     */
    private function requestList(string $method, string $path): array
    {
        $options = [
            'headers' => [
                'X-API-Key' => $this->apiKey,
            ],
        ];

        if ($this->timeout !== null) {
            $options['timeout'] = $this->timeout;
        }

        try {
            $response = $this->httpClient->request($method, $this->baseUrl . $path, $options);

            $statusCode = $response->getStatusCode();

            if ($statusCode >= 400) {
                $content = $response->getContent(false);
                $decoded = json_decode($content, true);
                $pdnsError = $decoded['error'] ?? $content;

                throw new PowerDnsException(
                    sprintf('PowerDNS API error: %s (HTTP %d)', $pdnsError, $statusCode),
                    $statusCode,
                    is_string($pdnsError) ? $pdnsError : $content,
                );
            }

            $content = $response->getContent();
        } catch (TransportExceptionInterface $e) {
            throw new PowerDnsException(
                sprintf('PowerDNS API transport error: %s', $e->getMessage()),
                0,
                $e->getMessage(),
                $e,
            );
        }

        if ($content === '') {
            return [];
        }

        $decoded = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Core request helper: sends the API key, maps a >= 400 response (or a
     * transport failure, status 0) to a PowerDnsException, and decodes the JSON
     * body to an array (empty for 204 / DELETE).
     *
     * @param array<string, mixed>|null $body JSON request body, or null
     *
     * @return array<string, mixed>
     * @throws PowerDnsException on a >= 400 response or transport error
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $options = [
            'headers' => [
                'X-API-Key' => $this->apiKey,
            ],
        ];

        if ($this->timeout !== null) {
            $options['timeout'] = $this->timeout;
        }

        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->httpClient->request($method, $this->baseUrl . $path, $options);

            $statusCode = $response->getStatusCode();

            if ($statusCode >= 400) {
                $content = $response->getContent(false);
                $decoded = json_decode($content, true);
                $pdnsError = $decoded['error'] ?? $content;

                throw new PowerDnsException(
                    sprintf('PowerDNS API error: %s (HTTP %d)', $pdnsError, $statusCode),
                    $statusCode,
                    is_string($pdnsError) ? $pdnsError : $content,
                );
            }

            if ($statusCode === 204 || $method === 'DELETE') {
                return [];
            }

            $content = $response->getContent();
        } catch (TransportExceptionInterface $e) {
            throw new PowerDnsException(
                sprintf('PowerDNS API transport error: %s', $e->getMessage()),
                0,
                $e->getMessage(),
                $e,
            );
        }

        if ($content === '') {
            return [];
        }

        return (array) json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
    }
}
