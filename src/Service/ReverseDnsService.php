<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Exception\DomainBlacklistedException;
use App\Exception\DomainConflictException;
use App\Exception\NsGroupUnavailableException;
use App\Exception\QuotaExceededException;
use App\Exception\ZoneAlreadyExistsException;
use App\Exception\ZoneExistsOnServerException;
use Psr\Log\LoggerInterface;

/**
 * Reverse-DNS (PTR) helpers: turn an IP into its `.arpa` name or its reverse
 * zone name, and create a reverse zone by delegating to ZoneService. Supports
 * IPv4 (in-addr.arpa) and IPv6 (ip6.arpa).
 *
 * The zone width is a prefix length in bits, optional everywhere: omitting it
 * means the family default (IPv4 `/24`, IPv6 `/48`), and an explicit value must
 * come from the family's allowed set – the two sets are disjoint, so a value
 * from the wrong family is always detectable. This class is the authoritative
 * validator; a form may only offer what `allowedPrefixLengths()` returns.
 *
 * @see ZoneService the zone creation it delegates to
 */
class ReverseDnsService
{
    /**
     * Prefix lengths that yield an IPv4 reverse zone. IPv4 reverse delegation
     * exists only on octet boundaries; `/8` is kept for split-horizon internal
     * reverse (`10.in-addr.arpa`). RFC 2317 classless delegation (`/25`-`/31`)
     * is deliberately unsupported – an off-boundary value is rejected rather
     * than silently widened.
     */
    public const IPV4_PREFIX_LENGTHS = [8, 16, 24];

    /**
     * Prefix lengths that yield an IPv6 reverse zone. `ip6.arpa` delegation is
     * nibble-aligned, so only multiples of 4 exist; the range runs from `/32`
     * (the widest allocation an ISP holds) to `/64` (a single subnet – anything
     * narrower is per-address PTR territory, which is `ipToArpaName()`'s job).
     */
    public const IPV6_PREFIX_LENGTHS = [32, 36, 40, 44, 48, 52, 56, 60, 64];

    private const IPV4_DEFAULT_PREFIX = 24;
    private const IPV6_DEFAULT_PREFIX = 48;

    public function __construct(
        private ZoneService $zoneService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The prefix lengths that yield a valid reverse zone for this address's
     * family.
     *
     * @return list<int> IPV4_PREFIX_LENGTHS or IPV6_PREFIX_LENGTHS
     * @throws \InvalidArgumentException if the IP is neither valid IPv4 nor IPv6
     */
    public function allowedPrefixLengths(string $ip): array
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
            return self::IPV4_PREFIX_LENGTHS;
        }

        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return self::IPV6_PREFIX_LENGTHS;
        }

        throw new \InvalidArgumentException('Invalid IP address: ' . $ip);
    }

    /**
     * The zone width used when the caller does not choose one: the widest zone a
     * customer normally owns in that family.
     *
     * @return int 24 for IPv4, 48 for IPv6
     * @throws \InvalidArgumentException if the IP is neither valid IPv4 nor IPv6
     */
    public function defaultPrefixLength(string $ip): int
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
            return self::IPV4_DEFAULT_PREFIX;
        }

        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return self::IPV6_DEFAULT_PREFIX;
        }

        throw new \InvalidArgumentException('Invalid IP address: ' . $ip);
    }

    /**
     * Both families' prefix lengths, for building a form control before an IP
     * address is known. The two sets are disjoint, so one union list is
     * unambiguous: every offered value determines the family it is valid for.
     *
     * @return list<int> IPv4 values first, then IPv6, each ascending
     */
    public function allPrefixLengths(): array
    {
        return array_merge(self::IPV4_PREFIX_LENGTHS, self::IPV6_PREFIX_LENGTHS);
    }

    /**
     * The family each offered prefix length belongs to, so a form built before an
     * IP is known can narrow its options once one is typed. This is the same
     * disjointness `allPrefixLengths()` relies on, expressed as a lookup: no value
     * appears in both families, so the map is total and unambiguous.
     *
     * It drives presentation only – `createReverseZone()` re-checks against
     * `allowedPrefixLengths()` whatever is actually submitted.
     *
     * @return array<int, string> prefix length => `v4` or `v6`, IPv4 values first
     */
    public function prefixLengthFamilies(): array
    {
        $families = [];

        foreach (self::IPV4_PREFIX_LENGTHS as $bits) {
            $families[$bits] = 'v4';
        }

        foreach (self::IPV6_PREFIX_LENGTHS as $bits) {
            $families[$bits] = 'v6';
        }

        return $families;
    }

    /**
     * Convert an IP address to its full `.arpa` PTR record name (per-address
     * nibble/octet reversal).
     *
     * @throws \InvalidArgumentException if the IP is neither valid IPv4 nor IPv6
     */
    public function ipToArpaName(string $ip): string
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
            $octets = array_reverse(explode('.', $ip));

            return implode('.', $octets) . '.in-addr.arpa';
        }

        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            $expanded = $this->expandIpv6($ip);
            $hex = str_replace(':', '', $expanded);
            $nibbles = str_split($hex);
            $reversed = array_reverse($nibbles);

            return implode('.', $reversed) . '.ip6.arpa';
        }

        throw new \InvalidArgumentException('Invalid IP address: ' . $ip);
    }

    /**
     * Reverse zone name covering an IP at the given prefix length in bits.
     *
     * The IPv4 branch snaps to the `/8` / `/16` / `/24` boundaries – a value
     * between them rounds **down** in zone width, so `20` yields a `/24` zone –
     * and the IPv6 branch takes `prefixLength / 4` nibbles. That rounding is why
     * createReverseZone() rejects off-boundary values instead of passing them
     * through: the caller would silently get a zone it did not ask for.
     *
     * @param int|null $prefixLength zone width in bits, or null for the family
     *                               default (IPv4 24, IPv6 48)
     * @throws \InvalidArgumentException if the IP is neither valid IPv4 nor IPv6
     */
    public function ipToReverseZone(string $ip, ?int $prefixLength = null): string
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
            $octets = explode('.', $ip);
            $bits = $prefixLength ?? self::IPV4_DEFAULT_PREFIX;

            if ($bits <= 8) {
                return $octets[0] . '.in-addr.arpa';
            }
            if ($bits <= 16) {
                return $octets[1] . '.' . $octets[0] . '.in-addr.arpa';
            }

            return $octets[2] . '.' . $octets[1] . '.' . $octets[0] . '.in-addr.arpa';
        }

        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            $expanded = $this->expandIpv6($ip);
            $hex = str_replace(':', '', $expanded);
            $nibbles = str_split($hex);
            // /48 = 12 nibbles, /32 = 8 nibbles; 0 and null both mean the default.
            $bits = $prefixLength ?? self::IPV6_DEFAULT_PREFIX;
            $count = $bits > 0 ? intdiv($bits, 4) : intdiv(self::IPV6_DEFAULT_PREFIX, 4);
            $zoneNibbles = array_reverse(array_slice($nibbles, 0, $count));

            return implode('.', $zoneNibbles) . '.ip6.arpa';
        }

        throw new \InvalidArgumentException('Invalid IP address: ' . $ip);
    }

    /**
     * Create a reverse (PTR) zone for the IP's network, delegating to
     * ZoneService::create() with the computed in-addr.arpa / ip6.arpa name. The
     * zone is an ordinary master zone; only its name is special.
     *
     * @param int|null $prefixLength zone width in bits, or null for the family
     *                               default (IPv4 24, IPv6 48); an explicit value
     *                               must be one of allowedPrefixLengths()
     * @return int the new zone id
     * @throws \InvalidArgumentException   if the IP is invalid, or the prefix length is not one the IP's family allows
     * @throws DomainBlacklistedException
     * @throws ZoneAlreadyExistsException
     * @throws QuotaExceededException
     * @throws ZoneExistsOnServerException
     * @throws DomainConflictException     if the name overlaps another user's zone
     * @throws NsGroupUnavailableException if $nsGroupId is not available to the user
     * @throws \RuntimeException           if no NS group is available
     */
    public function createReverseZone(User $user, string $ip, ?int $nsGroupId, ?int $prefixLength = null): int
    {
        // The authoritative check: the form offers exactly this set, and the
        // service re-checks it so an API or CLI caller cannot bypass it.
        if ($prefixLength !== null && !in_array($prefixLength, $this->allowedPrefixLengths($ip), true)) {
            throw new \InvalidArgumentException(sprintf(
                'Prefix length /%d does not yield a reverse zone for %s.',
                $prefixLength,
                $ip,
            ));
        }

        $zoneName = $this->ipToReverseZone($ip, $prefixLength);

        $this->logger->info('Creating reverse zone {zone} for IP {ip}', [
            'zone' => $zoneName,
            'ip' => $ip,
            'prefix_length' => $prefixLength,
        ]);

        return $this->zoneService->create($user, $zoneName, $nsGroupId);
    }

    private function expandIpv6(string $ip): string
    {
        $packed = inet_pton($ip);

        if ($packed === false) {
            throw new \InvalidArgumentException('Invalid IPv6 address: ' . $ip);
        }

        return implode(':', str_split(bin2hex($packed), 4));
    }
}
