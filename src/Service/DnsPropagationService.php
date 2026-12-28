<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\PowerDnsException;
use App\Repository\NsGroupServerRepository;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Checks whether a DNS record has propagated to every name server in a zone's
 * NS group by querying each server's PowerDNS API directly and reporting per
 * server whether the record is synced, missing, or unreachable. Powers the
 * panel's propagation-status view.
 *
 * @see NsServerService builds a per-server PowerDNS client
 * @see NsGroupServerRepository servers belonging to an NS group
 */
class DnsPropagationService
{
    public function __construct(
        private NsGroupServerRepository $nsGroupServerRepository,
        private NsServerService $nsServerService,
        private LoggerInterface $logger,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Check propagation of a specific record across all servers in the zone's NS group.
     *
     * @return list<array{server: string, hostname: string, status: string, records: list<string>, reason?: string}>
     */
    public function checkPropagation(int $nsGroupId, string $zoneName, string $recordName, string $recordType): array
    {
        $servers = $this->nsGroupServerRepository->findServersByGroupId($nsGroupId);
        $results = [];

        foreach ($servers as $server) {
            try {
                $client = $this->nsServerService->createClientForServer($server);
                $zoneData = $client->getZone($zoneName);
                $rrsets = $zoneData['rrsets'] ?? [];

                $found = [];
                foreach ($rrsets as $rrset) {
                    if ($rrset['name'] === $recordName && $rrset['type'] === $recordType) {
                        foreach ($rrset['records'] ?? [] as $record) {
                            $found[] = $record['content'];
                        }
                    }
                }

                $results[] = [
                    'server' => $server['name'] ?? $server['hostname'],
                    'hostname' => $server['hostname'],
                    'status' => $found !== [] ? 'synced' : 'missing',
                    'records' => $found,
                ];
            } catch (\Throwable $e) {
                $this->logger->warning('Propagation check failed for server {server}: {error}', [
                    'server' => $server['hostname'],
                    'error' => $e->getMessage(),
                ]);

                $results[] = [
                    'server' => $server['name'] ?? $server['hostname'],
                    'hostname' => $server['hostname'],
                    'status' => 'error',
                    'records' => [],
                    'reason' => $this->describeError($e),
                ];
            }
        }

        return $results;
    }

    /**
     * Map a failed check to a human-readable, translated reason so the panel
     * can tell apart "zone not on this server" (404) from auth/network errors
     * instead of showing a bare "Error".
     */
    private function describeError(\Throwable $e): string
    {
        if ($e instanceof PowerDnsException) {
            $code = $e->getStatusCode();

            return match (true) {
                $code === 404 => $this->translator->trans('zone.propagation.reason.not_found'),
                $code === 401, $code === 403 => $this->translator->trans('zone.propagation.reason.unauthorized'),
                $code >= 500 => $this->translator->trans('zone.propagation.reason.server_error', ['%code%' => $code]),
                $code >= 400 => $this->translator->trans('zone.propagation.reason.api_error', ['%code%' => $code]),
                default => $this->translator->trans('zone.propagation.reason.unreachable'),
            };
        }

        // Symfony HttpClient transport failures (timeout, connection refused,
        // DNS resolution) surface as TransportExceptionInterface, not a 4xx.
        return $this->translator->trans('zone.propagation.reason.unreachable');
    }
}
