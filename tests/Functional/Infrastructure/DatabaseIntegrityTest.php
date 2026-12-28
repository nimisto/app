<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use App\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class DatabaseIntegrityTest extends FunctionalTestCase
{
    #[DataProvider('criticalTablesProvider')]
    public function testCriticalTableExists(string $table): void
    {
        $result = $this->db->executeQuery("SELECT 1 FROM {$table} LIMIT 1");

        // If no exception, table exists
        $this->addToAssertionCount(1);
    }

    public static function criticalTablesProvider(): array
    {
        return [
            'users' => ['users'],
            'user_domains' => ['user_domains'],
            'ns_groups' => ['ns_groups'],
            'ns_servers' => ['ns_servers'],
            'api_keys' => ['api_keys'],
            'password_resets' => ['password_resets'],
            'sessions' => ['sessions'],
            'audit_log' => ['audit_log'],
            'notifications' => ['notifications'],
        ];
    }

    public function testSeedDataUserGroupExists(): void
    {
        $count = (int) $this->db->fetchOne('SELECT COUNT(*) FROM user_groups');

        $this->assertGreaterThanOrEqual(1, $count, 'At least one user group must exist');
    }
}
