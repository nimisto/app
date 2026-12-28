<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\ApiEntryPoint;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class ApiEntryPointTest extends TestCase
{
    private ApiEntryPoint $entryPoint;

    protected function setUp(): void
    {
        $this->entryPoint = new ApiEntryPoint();
    }

    public function testReturns401JsonResponse(): void
    {
        $request = Request::create('/api/v1/zones');

        $response = $this->entryPoint->start($request);

        $this->assertSame(401, $response->getStatusCode());

        $json = json_decode($response->getContent(), true);
        $this->assertSame('error', $json['status']);
        $this->assertSame('unauthorized', $json['error']['code']);
    }

    public function testResponseContainsAuthInstructions(): void
    {
        $request = Request::create('/api/v1/zones');

        $response = $this->entryPoint->start($request);
        $json = json_decode($response->getContent(), true);

        $this->assertStringContainsString('Bearer nim_', $json['error']['message']);
    }
}
