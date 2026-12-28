<?php

declare(strict_types=1);

namespace App\Tests\Functional\Infrastructure;

use App\Tests\Functional\FunctionalTestCase;

/**
 * Validates referential integrity and business invariants in the database.
 * These tests catch data corruption, orphaned records, and quota violations.
 */
class DataIntegrityTest extends FunctionalTestCase
{

    public function testZoneCountWithinGroupQuota(): void
    {
        $violations = $this->db->fetchAllAssociative(
            'SELECT ud.user_id, COUNT(*) AS zone_count, ug.max_domains
             FROM user_domains ud
             JOIN users u ON u.id = ud.user_id
             JOIN user_groups ug ON ug.id = u.user_group_id
             WHERE ug.max_domains IS NOT NULL
             GROUP BY ud.user_id, ug.max_domains
             HAVING zone_count > ug.max_domains'
        );

        $this->assertSame([], $violations, sprintf('Found %d user(s) exceeding their group zone quota', count($violations)));
    }
}
