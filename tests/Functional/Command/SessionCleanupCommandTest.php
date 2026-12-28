<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Tests\Functional\FunctionalTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** `sessions.lifetime` holds the moment of expiry; the cleanup once read it as a duration and deleted nothing. */
final class SessionCleanupCommandTest extends FunctionalTestCase
{
    public function testOnlyExpiredSessionsGo(): void
    {
        $expired = 'expired-' . self::testToken();
        $live = 'live-' . self::testToken();
        foreach ([$expired => time() - 10, $live => time() + 3600] as $id => $expiresAt) {
            $this->db->insert('sessions', ['id' => $id, 'payload' => '', 'last_activity' => time() - 3600, 'lifetime' => $expiresAt]);
        }

        (new CommandTester((new Application(self::$kernel))->find('app:session:cleanup')))->execute([]);

        $left = $this->db->fetchFirstColumn('SELECT id FROM sessions WHERE id IN (?, ?)', [$expired, $live]);
        $this->db->delete('sessions', ['id' => $live]);
        self::assertSame([$live], $left);
    }
}
