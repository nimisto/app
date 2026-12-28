<?php

declare(strict_types=1);

namespace App\Service\Dns;

/**
 * The network seam for lookups through the system resolver. Its users take it by
 * constructor injection, so a test can replace the outside world with one double
 * and the fast test layer stays free of live lookups.
 *
 * @see \App\Service\WebhookService         the webhook SSRF guard
 * @see \App\Service\WebhookDeliveryService the same guard at delivery time
 */
class DnsResolver
{
    /**
     * Queries the system resolver for one record type.
     *
     * Failures (SERVFAIL, NXDOMAIN, an unreachable resolver) collapse to an
     * empty list rather than `false`, so callers branch on one empty shape
     * instead of two.
     *
     * @param  string $host the name to query, without a trailing dot
     * @param  int    $type one of PHP's `DNS_*` constants (`DNS_A`, `DNS_TXT`, `DNS_ALL`, ...)
     * @return list<array<string, mixed>> raw `dns_get_record()` rows: `host`, `class`, `ttl`, `type`
     *                                    plus the per-type payload keys (`ip`, `ipv6`, `target`,
     *                                    `txt`, `pri`, SOA fields, ...); empty on any failure
     */
    public function records(string $host, int $type): array
    {
        $records = @dns_get_record($host, $type);

        return $records === false ? [] : array_values($records);
    }

    /**
     * Resolves a hostname to its IPv4 address.
     *
     * @return string the address, or `$host` unchanged when it does not resolve
     *                (`gethostbyname()`'s own contract, which callers rely on to
     *                detect the failure)
     */
    public function hostToIp(string $host): string
    {
        return gethostbyname($host);
    }

    /**
     * Opens a TLS connection and captures the peer certificate and chain.
     *
     * Peer verification is deliberately off so an expired or self-signed
     * certificate can still be inspected; the caller reads the captured
     * certificate back with `stream_context_get_params()`.
     *
     * @param  string      $host     host to dial
     * @param  string      $peerName SNI / `peer_name` to present, normally the same host
     * @param  float       $timeout  connect timeout in seconds
     * @param  string|null $error    set to the transport error text when the connection fails
     * @return resource|false the connected stream, or `false` when the connection failed
     */
    public function openTlsStream(string $host, int $port, string $peerName, float $timeout, ?string &$error = null)
    {
        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'capture_peer_cert_chain' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'SNI_enabled' => true,
                'peer_name' => $peerName,
            ],
        ]);

        $errno = 0;
        $errstr = '';

        $stream = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        $error = $stream === false ? ($errstr !== '' ? $errstr : null) : null;

        return $stream;
    }
}
