<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Exception\PowerDnsException;
use App\Service\PowerDnsClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class PowerDnsClientTest extends TestCase
{
    private const BASE = 'http://pdns.test:8081';
    private const KEY = 'secret-key';

    /**
     * @param callable|list<MockResponse> $responses
     */
    private function client(callable|array $responses, ?float $timeout = null): PowerDnsClient
    {
        return new PowerDnsClient(self::BASE, self::KEY, new MockHttpClient($responses), $timeout);
    }

    public function testGetServerInfoReturnsDecodedBody(): void
    {
        $client = $this->client([new MockResponse(json_encode(['version' => '4.9.0']))]);

        $this->assertSame(['version' => '4.9.0'], $client->getServerInfo());
    }

    public function testRequestSendsApiKeyHeaderAndHitsBaseUrl(): void
    {
        $captured = [];
        $client = $this->client(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = ['method' => $method, 'url' => $url, 'headers' => $options['headers'] ?? []];

            return new MockResponse(json_encode(['version' => '4.9.0']));
        });

        $client->getServerInfo();

        $this->assertSame('GET', $captured['method']);
        $this->assertSame(self::BASE . '/api/v1/servers/localhost', $captured['url']);
        $this->assertContains('X-API-Key: ' . self::KEY, $captured['headers']);
    }

    public function testAPinReplacesTheCertificateAuthorities(): void
    {
        $captured = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = $options;

            return new MockResponse('{}');
        });

        (new PowerDnsClient(self::BASE, self::KEY, $http))->getServerInfo();
        $this->assertTrue($captured['verify_peer'] ?? true);
        $this->assertEmpty($captured['peer_fingerprint'] ?? []);

        (new PowerDnsClient(self::BASE, self::KEY, $http, tlsPin: 'the-pin'))->getServerInfo();
        $this->assertSame(['pin-sha256' => ['the-pin']], $captured['peer_fingerprint']);
        $this->assertFalse($captured['verify_peer']);
    }

    public function testTimeoutOptionPassedWhenConfigured(): void
    {
        $captured = null;
        $client = $this->client(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = $options['timeout'] ?? null;

            return new MockResponse(json_encode([]));
        }, 7.5);

        $client->getServerInfo();

        $this->assertSame(7.5, $captured);
    }

    public function testCreateZoneSendsJsonBody(): void
    {
        $captured = null;
        $client = $this->client(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = $options['body'] ?? null;

            return new MockResponse(json_encode(['id' => 'example.com.']), ['http_code' => 201]);
        });

        $result = $client->createZone(['name' => 'example.com.', 'kind' => 'Master']);

        $this->assertSame(['id' => 'example.com.'], $result);
        $this->assertIsString($captured);
        $this->assertStringContainsString('example.com.', (string) $captured);
    }

    public function testErrorResponseWithJsonErrorThrowsWithStatusAndMessage(): void
    {
        $client = $this->client([
            new MockResponse(json_encode(['error' => 'Conflict, zone exists']), ['http_code' => 409]),
        ]);

        try {
            $client->createZone(['name' => 'dup.com.']);
            $this->fail('Expected PowerDnsException');
        } catch (PowerDnsException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('Conflict, zone exists', $e->getPdnsError());
            $this->assertStringContainsString('Conflict, zone exists', $e->getMessage());
            $this->assertStringContainsString('HTTP 409', $e->getMessage());
        }
    }

    public function testErrorResponseWithNonJsonBodyKeepsRawError(): void
    {
        $client = $this->client([
            new MockResponse('Internal Server Error', ['http_code' => 500]),
        ]);

        try {
            $client->getServerInfo();
            $this->fail('Expected PowerDnsException');
        } catch (PowerDnsException $e) {
            $this->assertSame(500, $e->getStatusCode());
            $this->assertSame('Internal Server Error', $e->getPdnsError());
        }
    }

    public function testTransportErrorIsWrappedWithZeroStatusAndPrevious(): void
    {
        $client = $this->client(function (): MockResponse {
            throw new TransportException('connection refused');
        });

        try {
            $client->getServerInfo();
            $this->fail('Expected PowerDnsException');
        } catch (PowerDnsException $e) {
            $this->assertSame(0, $e->getStatusCode());
            $this->assertStringContainsString('transport error', $e->getMessage());
            $this->assertInstanceOf(TransportException::class, $e->getPrevious());
        }
    }

    public function testZoneExistsReturnsTrueOn200(): void
    {
        $client = $this->client([new MockResponse(json_encode(['id' => 'example.com.']))]);

        $this->assertTrue($client->zoneExists('example.com.'));
    }

    public function testZoneExistsReturnsFalseOn404(): void
    {
        $client = $this->client([new MockResponse('{"error":"Not Found"}', ['http_code' => 404])]);

        $this->assertFalse($client->zoneExists('missing.com.'));
    }

    public function testZoneExistsRethrowsNon404Errors(): void
    {
        $client = $this->client([new MockResponse('{"error":"boom"}', ['http_code' => 500])]);

        $this->expectException(PowerDnsException::class);
        $client->zoneExists('example.com.');
    }

    public function testDeleteZoneTreatsEmptyBodyAsSuccess(): void
    {
        $client = $this->client([new MockResponse('', ['http_code' => 204])]);

        $client->deleteZone('example.com.');

        // No exception means success; assert explicitly for clarity.
        $this->expectNotToPerformAssertions();
    }

    public function testUpdateRecordsSendsPatchWithRrsets(): void
    {
        $captured = [];
        $client = $this->client(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = ['method' => $method, 'body' => $options['body'] ?? ''];

            return new MockResponse('', ['http_code' => 204]);
        });

        $client->updateRecords('example.com.', [['name' => 'www.example.com.', 'type' => 'A']]);

        $this->assertSame('PATCH', $captured['method']);
        $this->assertStringContainsString('rrsets', (string) $captured['body']);
    }

    public function testExportZoneReturnsRawBody(): void
    {
        $zone = "example.com.\t3600\tIN\tSOA\tns1. hostmaster. 1 ...";
        $client = $this->client([new MockResponse($zone)]);

        $this->assertSame($zone, $client->exportZone('example.com.'));
    }

    public function testExportZoneAsksForPlainText(): void
    {
        // PowerDNS 5.1 answers the default Accept: */* with a JSON envelope
        // instead of the zone file; text/plain gets the file on 4.9 and 5.1.
        $captured = [];
        $client = $this->client(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = ['url' => $url, 'headers' => $options['headers'] ?? []];

            return new MockResponse('example.com. 3600 IN SOA ns1. hostmaster. 1 10800 3600 604800 3600');
        });

        $client->exportZone('example.com.');

        $this->assertSame(self::BASE . '/api/v1/servers/localhost/zones/example.com./export', $captured['url']);
        $this->assertContains('Accept: text/plain', $captured['headers']);
        $this->assertContains('X-API-Key: ' . self::KEY, $captured['headers']);
    }

    public function testExportZoneThrowsOnError(): void
    {
        $client = $this->client([new MockResponse('nope', ['http_code' => 422])]);

        try {
            $client->exportZone('example.com.');
            $this->fail('Expected PowerDnsException');
        } catch (PowerDnsException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function testGetCryptokeysReturnsList(): void
    {
        $keys = [['id' => 1, 'active' => true], ['id' => 2, 'active' => false]];
        $client = $this->client([new MockResponse(json_encode($keys))]);

        $this->assertSame($keys, $client->getCryptokeys('example.com.'));
    }

    public function testGetCryptokeysReturnsEmptyArrayForEmptyBody(): void
    {
        $client = $this->client([new MockResponse('')]);

        $this->assertSame([], $client->getCryptokeys('example.com.'));
    }

    public function testGetCryptokeysWrapsTransportError(): void
    {
        $client = $this->client(function (): MockResponse {
            throw new TransportException('timeout');
        });

        $this->expectException(PowerDnsException::class);
        $client->getCryptokeys('example.com.');
    }

    public function testGetServerStatsDecodesBody(): void
    {
        $stats = [['name' => 'uptime', 'value' => '100']];
        $client = $this->client([new MockResponse(json_encode($stats))]);

        $this->assertSame($stats, $client->getServerStats());
    }
}
