<?php

declare(strict_types=1);

namespace App\Tests\Unit\Support;

use App\Service\Dns\DnsResolver;

/**
 * In-test stand-in for the one class that talks to the network. It overrides
 * every method of the real resolver, so a test that forgets a stub gets an
 * empty answer rather than a live lookup.
 *
 * Canned answers go in through stubRecords()/stubHost()/stubStreamError();
 * everything asked for is recorded in $queries so a test can assert what the
 * service actually looked up.
 */
final class FakeDnsResolver extends DnsResolver
{
    /** @var array<string, list<array<string, mixed>>> keyed "host|type" */
    private array $records = [];

    /** @var array<string, string> hostname => IPv4 */
    private array $hosts = [];

    private ?string $streamError = 'Connection refused';

    /** @var list<string> every lookup this resolver was asked for, in order */
    public array $queries = [];

    /**
     * @param list<array<string, mixed>> $records raw resolver rows to answer with
     */
    public function stubRecords(string $host, int $type, array $records): void
    {
        $this->records[$host . '|' . $type] = $records;
    }

    public function stubHost(string $host, string $ip): void
    {
        $this->hosts[$host] = $ip;
    }

    public function stubStreamError(?string $error): void
    {
        $this->streamError = $error;
    }

    public function records(string $host, int $type): array
    {
        $this->queries[] = "records:{$host}:{$type}";

        return $this->records[$host . '|' . $type] ?? [];
    }

    public function hostToIp(string $host): string
    {
        $this->queries[] = "hostToIp:{$host}";

        // gethostbyname() returns the input unchanged when it cannot resolve.
        return $this->hosts[$host] ?? $host;
    }

    /**
     * Always refuses the connection: a unit test has no socket to hand back.
     *
     * @return false
     */
    public function openTlsStream(string $host, int $port, string $peerName, float $timeout, ?string &$error = null)
    {
        $this->queries[] = "openTlsStream:{$host}:{$port}:{$peerName}";
        $error = $this->streamError;

        return false;
    }
}
