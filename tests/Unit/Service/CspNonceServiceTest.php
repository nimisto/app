<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\CspNonceService;
use PHPUnit\Framework\TestCase;

class CspNonceServiceTest extends TestCase
{
    public function testGetNonceReturnsNonEmptyString(): void
    {
        $service = new CspNonceService();

        $nonce = $service->getNonce();

        $this->assertNotEmpty($nonce);
    }

    public function testGetNonceIsStableWithinInstance(): void
    {
        $service = new CspNonceService();

        $nonce1 = $service->getNonce();
        $nonce2 = $service->getNonce();

        $this->assertSame($nonce1, $nonce2);
    }

    public function testGetNonceDiffersBetweenInstances(): void
    {
        $service1 = new CspNonceService();
        $service2 = new CspNonceService();

        $this->assertNotSame($service1->getNonce(), $service2->getNonce());
    }

    public function testGetNonceIsBase64Encoded(): void
    {
        $service = new CspNonceService();
        $nonce = $service->getNonce();

        $decoded = base64_decode($nonce, true);

        $this->assertNotFalse($decoded);
        $this->assertSame(16, strlen($decoded));
    }
}
