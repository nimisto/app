<?php

declare(strict_types=1);

namespace App\Dev\Command;

use App\Dev\Clock\SimulatedClock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Control the simulated clock (dev environment only).
 *
 * Usage:
 *   app:dev:clock                       show current real + simulated time
 *   app:dev:clock set 2026-07-01        freeze clock at a date (midnight UTC)
 *   app:dev:clock set "2026-07-01 09:30:00"
 *   app:dev:clock advance "+14 days"    move the simulated clock forward
 *   app:dev:clock reset                 return to real time
 *
 * This command is registered only in dev (src/Dev is excluded from the
 * production service container), so it cannot be executed in production.
 */
#[AsCommand(
    name: 'app:dev:clock',
    description: '[DEV] Show, set, advance or reset the simulated system clock',
)]
class DevClockCommand extends Command
{
    public function __construct(
        private SimulatedClock $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::OPTIONAL, 'status | set | advance | reset', 'status')
            ->addArgument('value', InputArgument::OPTIONAL, 'Datetime for "set" (Y-m-d [H:i:s]) or modifier for "advance" (e.g. "+14 days")');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $action = (string) $input->getArgument('action');
        $value = $input->getArgument('value');

        switch ($action) {
            case 'status':
                break;

            case 'set':
                if (!is_string($value) || trim($value) === '') {
                    $io->error('Usage: app:dev:clock set "2026-07-01 09:30:00" (time part optional)');

                    return Command::FAILURE;
                }

                try {
                    $time = new \DateTimeImmutable(trim($value), new \DateTimeZone('UTC'));
                } catch (\Exception) {
                    $io->error(sprintf('Cannot parse datetime "%s".', $value));

                    return Command::FAILURE;
                }

                $this->clock->setSimulatedTime($time);
                break;

            case 'advance':
                if (!is_string($value) || trim($value) === '') {
                    $io->error('Usage: app:dev:clock advance "+14 days"');

                    return Command::FAILURE;
                }

                $base = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));

                try {
                    $advanced = $base->modify(trim($value));
                } catch (\Exception) {
                    $advanced = false;
                }

                if ($advanced === false) {
                    $io->error(sprintf('Cannot apply modifier "%s".', $value));

                    return Command::FAILURE;
                }

                $this->clock->setSimulatedTime($advanced);
                break;

            case 'reset':
                $this->clock->reset();
                break;

            default:
                $io->error(sprintf('Unknown action "%s". Use: status | set | advance | reset', $action));

                return Command::FAILURE;
        }

        $realNow = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $simulated = $this->clock->isSimulated();

        $io->table(['', 'UTC'], [
            ['Real time', $realNow->format('Y-m-d H:i:s')],
            ['Clock mode', $simulated ? '<comment>SIMULATED</comment>' : 'real'],
            ['Effective now()', $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
            ['Clock file', $simulated ? $this->clock->getClockFilePath() : '–'],
        ]);

        if ($simulated) {
            $io->note('All date logic (cron commands, web UI in dev) now sees the simulated time. Run "app:dev:clock reset" to return to real time.');
        }

        return Command::SUCCESS;
    }
}
