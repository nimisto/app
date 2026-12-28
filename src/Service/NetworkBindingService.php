<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Read-only view of which host IP addresses the DNS server and the panel/web are
 * published on. The values come from the NET_DNS_BIND / NET_PANEL_BIND env vars
 * (comma-separated host addresses, empty = all interfaces), which
 * deploy/configure-network.sh writes into .env to mirror the
 * compose.override.yml it generates. Dual-stack aware: each service may
 * carry one IPv4 and one IPv6. The panel only displays this; rebinding is a host
 * operation (the panel cannot restart containers).
 *
 * @see \App\Controller\Admin\SystemSettingsController renders the binding card
 */
class NetworkBindingService
{
    public function __construct(
        private string $dnsBind,
        private string $panelBind,
    ) {
    }

    /**
     * Current host binding for the DNS server and the panel/web.
     *
     * @return array{
     *     dns: array{addresses: list<string>, all_interfaces: bool},
     *     panel: array{addresses: list<string>, all_interfaces: bool},
     *     separated: bool,
     *     shared: bool
     * } `addresses` is the list of pinned host IPs (empty when on all
     *   interfaces). `separated` is true only when both services are pinned to
     *   disjoint address sets; `shared` is true when they overlap or either is
     *   on all interfaces (so both can answer on the same address).
     */
    public function getBindings(): array
    {
        $dns = $this->parse($this->dnsBind);
        $panel = $this->parse($this->panelBind);

        if ($dns['all_interfaces'] || $panel['all_interfaces']) {
            // All-interfaces covers every address, so the two necessarily overlap.
            $separated = false;
            $shared = true;
        } else {
            $overlap = array_intersect($dns['addresses'], $panel['addresses']);
            $separated = $overlap === [];
            $shared = !$separated;
        }

        return [
            'dns' => $dns,
            'panel' => $panel,
            'separated' => $separated,
            'shared' => $shared,
        ];
    }

    /**
     * Split a comma-separated bind value into a normalised address list.
     *
     * @return array{addresses: list<string>, all_interfaces: bool}
     */
    private function parse(string $value): array
    {
        $addresses = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $a): bool => $a !== ''));

        return [
            'addresses' => $addresses,
            'all_interfaces' => $addresses === [],
        ];
    }
}
