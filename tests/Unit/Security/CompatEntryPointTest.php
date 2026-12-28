<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\CompatEntryPoint;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class CompatEntryPointTest extends TestCase
{
    private CompatEntryPoint $entryPoint;

    protected function setUp(): void
    {
        $this->entryPoint = new CompatEntryPoint();
    }

    public function testDefaultResponseIsXml(): void
    {
        $request = Request::create('/dnsmgr');

        $response = $this->entryPoint->start($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('application/xml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('<error', $response->getContent());
        $this->assertStringContainsString('type="auth"', $response->getContent());
    }

    public function testJsonResponseWhenRequested(): void
    {
        $request = Request::create('/dnsmgr?out=json');

        $response = $this->entryPoint->start($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));

        $json = json_decode($response->getContent(), true);
        $this->assertSame(1, $json['doc']['error']['code']);
        $this->assertSame('auth', $json['doc']['error']['type']);
    }

    public function testXmlResponseWhenExplicitlyRequested(): void
    {
        $request = Request::create('/dnsmgr?out=xml');

        $response = $this->entryPoint->start($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('application/xml', $response->headers->get('Content-Type'));
    }
}
