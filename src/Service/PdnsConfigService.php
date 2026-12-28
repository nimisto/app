<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\NsServerRepository;
use Psr\Log\LoggerInterface;

/**
 * Keeps PowerDNS's AXFR allow-list in sync with the active slave name servers:
 * derives the set of IPs (IPv4 + IPv6) allowed to pull zone transfers and
 * writes it to the shared `axfr-ips.conf` file that the PowerDNS container
 * watches. Also reports sync status for the admin settings surface.
 *
 * @see NsServerRepository source of active name-server addresses
 */
class PdnsConfigService
{
    public function __construct(
        private NsServerRepository $nsServerRepository,
        private LoggerInterface $logger,
        private string $axfrIpsFile = '/shared/axfr-ips.conf',
    ) {
    }

    /**
     * Get AXFR allowed IPs derived from active non-master NS servers.
     *
     * @return string[]
     */
    public function getAxfrIps(): array
    {
        $servers = $this->nsServerRepository->findActive();
        $ips = [];

        foreach ($servers as $server) {
            if ((int) $server['is_master'] === 1) {
                continue;
            }

            // A dual-stack slave pulls zones over either stack, so the master
            // must allow AXFR from both its IPv4 and IPv6 addresses.
            $ip = trim((string) $server['ip_address']);

            if ($ip !== '') {
                $ips[] = $ip;
            }

            $ipv6 = trim((string) ($server['ipv6_address'] ?? ''));

            if ($ipv6 !== '') {
                $ips[] = $ipv6;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * The AXFR IPs that should be present in the shared file.
     *
     * When there are no active slave servers we still write a single
     * 127.0.0.1 entry (allow-axfr-ips is never left empty). The desired
     * state must therefore include that same sentinel, otherwise a file
     * containing "127.0.0.1" would never match an empty DB list and
     * getSyncStatus() would report 'pending' forever.
     *
     * @return string[]
     */
    private function desiredAxfrIps(): array
    {
        $ips = $this->getAxfrIps();

        return $ips !== [] ? $ips : ['127.0.0.1'];
    }

    /**
     * Read the current AXFR IPs from the shared file.
     *
     * @return string[]|null null if file doesn't exist
     */
    public function getCurrentFileIps(): ?array
    {
        if (!is_file($this->axfrIpsFile)) {
            return null;
        }

        $content = trim((string) file_get_contents($this->axfrIpsFile));

        if ($content === '') {
            return [];
        }

        return array_map('trim', explode(',', $content));
    }

    /**
     * Check if the shared volume is mounted and writable.
     */
    public function isSharedVolumeAvailable(): bool
    {
        return is_dir(\dirname($this->axfrIpsFile));
    }

    /**
     * Get sync status: 'synced', 'pending', or 'unavailable'.
     */
    public function getSyncStatus(): string
    {
        if (!$this->isSharedVolumeAvailable()) {
            return 'unavailable';
        }

        $fileIps = $this->getCurrentFileIps();

        if ($fileIps === null) {
            return 'pending';
        }

        $fileSorted = $fileIps;
        $desiredSorted = $this->desiredAxfrIps();
        sort($fileSorted);
        sort($desiredSorted);

        return $fileSorted === $desiredSorted ? 'synced' : 'pending';
    }

    /**
     * Write AXFR IPs from DB to the shared config file.
     * PowerDNS entrypoint will detect the change and restart automatically.
     */
    public function syncAxfrIps(): void
    {
        $content = implode(',', $this->desiredAxfrIps());

        $dir = \dirname($this->axfrIpsFile);

        if (!is_dir($dir)) {
            $this->logger->warning('Shared volume not available, skipping AXFR sync', [
                'path' => $this->axfrIpsFile,
            ]);

            return;
        }

        file_put_contents($this->axfrIpsFile, $content);

        $this->logger->info('AXFR IPs synced to shared file', [
            'ips' => $content,
        ]);
    }
}
