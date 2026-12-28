<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Service\CspNonceService;
use App\Twig\CspExtension;
use PHPUnit\Framework\TestCase;

class CspExtensionTest extends TestCase
{
    public function testGetCspNonceReturnsNonce(): void
    {
        $nonceService = $this->createMock(CspNonceService::class);
        $nonceService->method('getNonce')->willReturn('test-nonce-abc');

        $extension = new CspExtension($nonceService);

        $this->assertSame('test-nonce-abc', $extension->getCspNonce());
    }

    public function testGetFunctionsReturnsArray(): void
    {
        $extension = new CspExtension($this->createMock(CspNonceService::class));

        $functions = $extension->getFunctions();

        $this->assertNotEmpty($functions);

        $names = array_map(fn($f) => $f->getName(), $functions);
        $this->assertContains('csp_nonce', $names);
    }
}
