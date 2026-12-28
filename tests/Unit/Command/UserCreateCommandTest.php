<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\UserCreateCommand;
use App\Service\UserManagementService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `--password=-` is how install.sh keeps the administrator's password out of the process list.
 */
class UserCreateCommandTest extends TestCase
{
    public function testDashReadsThePasswordFromStandardInput(): void
    {
        $users = $this->createMock(UserManagementService::class);
        $users->expects($this->once())
            ->method('createUser')
            ->with('admin', 'admin@example.com', 'Sp ace$1 "q"', 'admin')
            ->willReturn(7);

        $tester = new CommandTester(new UserCreateCommand($users, $this->createMock(\App\Service\UserGroupService::class)));
        $tester->setInputs(['Sp ace$1 "q"']);

        $code = $tester->execute(['--email' => 'admin@example.com', '--password' => '-', '--role' => 'admin']);

        $this->assertSame(Command::SUCCESS, $code);
    }

    public function testEmptyStandardInputIsAMissingPassword(): void
    {
        $users = $this->createMock(UserManagementService::class);
        $users->expects($this->never())->method('createUser');

        $tester = new CommandTester(new UserCreateCommand($users, $this->createMock(\App\Service\UserGroupService::class)));
        $tester->setInputs(['']);

        $this->assertSame(
            Command::FAILURE,
            $tester->execute(['--email' => 'admin@example.com', '--password' => '-']),
        );
    }
}
