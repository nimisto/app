<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\UserGroupService;
use App\Service\UserManagementService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Create a user account from the CLI. Used by the installer (install.sh /
 * INSTALL.md) to seed the initial admin non-interactively; also handy for
 * adding an admin on a running deployment. Delegates to UserManagementService,
 * so password policy and uniqueness are enforced exactly as in the panel; on a
 * validation failure it prints the field errors and exits FAILURE.
 *
 * Not scheduled – install-time / manual. `--role` is `user` or `admin`;
 * `--name` defaults to the email local-part. `--password=-` reads the password
 * from standard input, which keeps it out of the process list.
 *
 * @see UserManagementService createUser() (validation + persistence)
 */
#[AsCommand(
    name: 'app:user:create',
    description: 'Create a user account (used by install.sh to seed the initial admin)',
)]
class UserCreateCommand extends Command
{
    public function __construct(
        private UserManagementService $userManagement,
        private UserGroupService $userGroups,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Email address')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Password (min 10 chars, mixed case + digit + special); - reads it from standard input')
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'Role: admin or user', 'user')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name (defaults to local-part of email)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = (string) $input->getOption('email');
        $password = (string) $input->getOption('password');
        if ($password === '-') {
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
            $password = rtrim((string) fgets($stream ?? \STDIN), "\r\n");
        }
        $role = (string) $input->getOption('role');
        $name = (string) ($input->getOption('name') ?? '');

        if ($email === '' || $password === '') {
            $io->error('Both --email and --password are required.');

            return Command::FAILURE;
        }

        if ($name === '') {
            $name = explode('@', $email, 2)[0];
        }

        // Like a registration: the default group and its limits.
        $groupId = $role === 'user' ? ($this->userGroups->getDefault()['id'] ?? null) : null;
        $groupId = $groupId === null ? null : (int) $groupId;

        $result = $this->userManagement->createUser($name, $email, $password, $role, $groupId);

        if (is_array($result)) {
            $io->error('Validation failed:');
            foreach ($result as $field => $message) {
                $text = $message instanceof TranslatableMessage ? $message->getMessage() : (string) $message;
                $io->writeln(sprintf('  <error>%s</error>: %s', $field, $text));
            }

            return Command::FAILURE;
        }

        $io->success(sprintf('Created %s "%s" (id=%d).', $role, $email, $result));

        return Command::SUCCESS;
    }
}
