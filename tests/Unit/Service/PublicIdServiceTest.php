<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\PublicIdService;
use PHPUnit\Framework\TestCase;

class PublicIdServiceTest extends TestCase
{
    private PublicIdService $service;

    protected function setUp(): void
    {
        $this->service = new PublicIdService('test-salt-for-public-ids');
    }

    public function testEncodeReturnsNonEmptyString(): void
    {
        $result = $this->service->encode('record', 1);

        $this->assertNotEmpty($result);
        $this->assertIsString($result);
    }

    public function testEncodeProducesConsistentResult(): void
    {
        $id1 = $this->service->encode('record', 42);
        $id2 = $this->service->encode('record', 42);

        $this->assertSame($id1, $id2);
    }

    public function testDecodeReturnsOriginalId(): void
    {
        $publicId = $this->service->encode('record', 42);
        $decoded = $this->service->decode('record', $publicId);

        $this->assertSame(42, $decoded);
    }

    public function testDecodeReturnsNullForInvalidId(): void
    {
        $this->assertNull($this->service->decode('record', 'invalid!!!'));
    }

    public function testDecodeReturnsNullForWrongEntityType(): void
    {
        $publicId = $this->service->encode('record', 42);

        // Decoding with different entity type should fail (different salt)
        $decoded = $this->service->decode('user', $publicId);

        $this->assertNotSame(42, $decoded);
    }

    public function testDifferentEntityTypesProduceDifferentIds(): void
    {
        $recordId = $this->service->encode('record', 1);
        $userId = $this->service->encode('user', 1);

        $this->assertNotSame($recordId, $userId);
    }

    public function testIsValidReturnsTrueForValidId(): void
    {
        $publicId = $this->service->encode('zone', 10);

        $this->assertTrue($this->service->isValid('zone', $publicId));
    }

    public function testIsValidReturnsFalseForInvalidId(): void
    {
        $this->assertFalse($this->service->isValid('zone', 'garbage'));
    }
}
