<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Service\ReverseDnsService;
use App\Service\ZoneService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class ReverseDnsServiceTest extends TestCase
{
    private ReverseDnsService $service;

    /** @var ZoneService&MockObject */
    private ZoneService $zoneService;

    protected function setUp(): void
    {
        $this->zoneService = $this->createMock(ZoneService::class);
        $this->service = new ReverseDnsService(
            $this->zoneService,
            new NullLogger(),
        );
    }

    // --- ipToArpaName ---

    public function testIpToArpaNameIpv4(): void
    {
        $this->assertSame('4.3.2.1.in-addr.arpa', $this->service->ipToArpaName('1.2.3.4'));
    }

    public function testIpToArpaNameIpv4ZeroOctets(): void
    {
        $this->assertSame('0.0.168.192.in-addr.arpa', $this->service->ipToArpaName('192.168.0.0'));
    }

    public function testIpToArpaNameIpv6(): void
    {
        $result = $this->service->ipToArpaName('2001:db8::1');

        $this->assertStringEndsWith('.ip6.arpa', $result);
        $this->assertSame(
            '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
            $result
        );
    }

    public function testIpToArpaNameThrowsForInvalidIp(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->ipToArpaName('not-an-ip');
    }

    // --- ipToReverseZone ---

    public function testIpToReverseZoneIpv4Slash24(): void
    {
        $this->assertSame('168.192.in-addr.arpa', $this->service->ipToReverseZone('192.168.1.1', 16));
    }

    public function testIpToReverseZoneIpv4Slash8(): void
    {
        $this->assertSame('10.in-addr.arpa', $this->service->ipToReverseZone('10.0.0.1', 8));
    }

    public function testIpToReverseZoneIpv4Default(): void
    {
        // prefixLength=0 → /8
        $this->assertSame('192.in-addr.arpa', $this->service->ipToReverseZone('192.168.1.1', 0));
    }

    public function testIpToReverseZoneIpv4Slash24Network(): void
    {
        $this->assertSame('1.168.192.in-addr.arpa', $this->service->ipToReverseZone('192.168.1.1', 24));
    }

    public function testIpToReverseZoneIpv6(): void
    {
        $result = $this->service->ipToReverseZone('2001:db8::1', 48);

        $this->assertStringEndsWith('.ip6.arpa', $result);
    }

    public function testIpToReverseZoneThrowsForInvalidIp(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->ipToReverseZone('invalid', 24);
    }

    public function testIpToReverseZoneDefaultsPerFamily(): void
    {
        // No second argument: the family default, not a single shared constant.
        $this->assertSame('1.168.192.in-addr.arpa', $this->service->ipToReverseZone('192.168.1.1'));
        $this->assertSame(
            '0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
            $this->service->ipToReverseZone('2001:db8::1'),
        );
    }

    // --- allowed / default prefix lengths ---

    public function testAllowedPrefixLengthsPerFamily(): void
    {
        $this->assertSame([8, 16, 24], $this->service->allowedPrefixLengths('192.168.1.1'));
        $this->assertSame(
            [32, 36, 40, 44, 48, 52, 56, 60, 64],
            $this->service->allowedPrefixLengths('2001:db8::1'),
        );
    }

    public function testAllowedPrefixLengthsThrowsForInvalidIp(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->allowedPrefixLengths('not-an-ip');
    }

    public function testDefaultPrefixLengthPerFamily(): void
    {
        $this->assertSame(24, $this->service->defaultPrefixLength('192.168.1.1'));
        $this->assertSame(48, $this->service->defaultPrefixLength('2001:db8::1'));
    }

    public function testDefaultPrefixLengthThrowsForInvalidIp(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->defaultPrefixLength('not-an-ip');
    }

    public function testAllPrefixLengthsIsTheDisjointUnion(): void
    {
        $all = $this->service->allPrefixLengths();

        $this->assertSame([8, 16, 24, 32, 36, 40, 44, 48, 52, 56, 60, 64], $all);
        // Disjoint sets are what make a single union select unambiguous.
        $this->assertSame(
            [],
            array_intersect(
                $this->service->allowedPrefixLengths('192.168.1.1'),
                $this->service->allowedPrefixLengths('2001:db8::1'),
            ),
        );
    }

    public function testPrefixLengthFamiliesCoversEveryOfferedValueExactlyOnce(): void
    {
        $families = $this->service->prefixLengthFamilies();

        // The form filters its zone-size options through this map, so a value it
        // offers with no entry would silently vanish for one of the families.
        $this->assertSame($this->service->allPrefixLengths(), array_keys($families));

        $this->assertSame(
            $this->service->allowedPrefixLengths('192.168.1.1'),
            array_keys($families, 'v4', true),
        );
        $this->assertSame(
            $this->service->allowedPrefixLengths('2001:db8::1'),
            array_keys($families, 'v6', true),
        );
    }

    // --- createReverseZone ---

    public function testCreateReverseZoneUsesSlash48ForIpv6(): void
    {
        // The headline regression: createReverseZone() hardcoded a prefix length of
        // 24, which the IPv6 branch reads as 6 nibbles – a /24 ip6.arpa zone, an
        // RIR-level allocation no customer can own. It must be 12 nibbles (/48).
        $this->zoneService->expects($this->once())
            ->method('create')
            ->with($this->anything(), '0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa', null)
            ->willReturn(42);

        $this->assertSame(
            42,
            $this->service->createReverseZone($this->createMock(User::class), '2001:db8::1', null),
        );
    }

    public function testCreateReverseZoneUsesSlash24ForIpv4(): void
    {
        // Guards the fix against over-correcting IPv4 to ipToReverseZone()'s old
        // zero-argument behaviour, which was /8.
        $this->zoneService->expects($this->once())
            ->method('create')
            ->with($this->anything(), '1.168.192.in-addr.arpa', null)
            ->willReturn(7);

        $this->service->createReverseZone($this->createMock(User::class), '192.168.1.1', null);
    }

    public function testCreateReverseZoneHonoursExplicitPrefixLength(): void
    {
        $this->zoneService->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(function (User $user, string $name): int {
                $this->assertContains($name, [
                    '168.192.in-addr.arpa',
                    '0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
                ]);

                return 1;
            });

        $user = $this->createMock(User::class);
        $this->service->createReverseZone($user, '192.168.1.1', null, 16);
        $this->service->createReverseZone($user, '2001:db8::1', null, 56);
    }

    public function testCreateReverseZoneRejectsPrefixFromOtherFamily(): void
    {
        $this->zoneService->expects($this->never())->method('create');
        $user = $this->createMock(User::class);

        foreach ([['192.168.1.1', 48], ['2001:db8::1', 24]] as [$ip, $prefix]) {
            try {
                $this->service->createReverseZone($user, $ip, null, $prefix);
                $this->fail(sprintf('Expected /%d to be rejected for %s', $prefix, $ip));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('/' . $prefix, $e->getMessage());
            }
        }
    }

    public function testCreateReverseZoneRejectsOffBoundaryPrefix(): void
    {
        $this->zoneService->expects($this->never())->method('create');
        $user = $this->createMock(User::class);

        foreach ([['192.168.1.1', 20], ['2001:db8::1', 50]] as [$ip, $prefix]) {
            try {
                $this->service->createReverseZone($user, $ip, null, $prefix);
                $this->fail(sprintf('Expected /%d to be rejected for %s', $prefix, $ip));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('/' . $prefix, $e->getMessage());
            }
        }
    }
}
