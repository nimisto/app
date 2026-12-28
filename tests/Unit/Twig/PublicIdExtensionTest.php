<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Service\PublicIdService;
use App\Twig\PublicIdExtension;
use PHPUnit\Framework\TestCase;

class PublicIdExtensionTest extends TestCase
{
    public function testPublicIdDelegatesToService(): void
    {
        $service = $this->createMock(PublicIdService::class);
        $service->expects($this->once())->method('encode')->with('record', 42)->willReturn('abc123');

        $extension = new PublicIdExtension($service);

        $this->assertSame('abc123', $extension->publicId('record', 42));
    }

    public function testGetFunctionsRegistersPublicIdFunction(): void
    {
        $extension = new PublicIdExtension($this->createMock(PublicIdService::class));

        $functions = $extension->getFunctions();
        $names = array_map(fn($f) => $f->getName(), $functions);

        $this->assertContains('public_id', $names);
    }
}
