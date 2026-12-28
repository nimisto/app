<?php

declare(strict_types=1);

namespace App\Dev\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\RecordService;
use App\Service\ZoneService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Seed a demo customer account with presentable DNS zones and records so the
 * customer-facing panel can be screenshotted for marketing / schema.org
 * (SoftwareApplication.screenshot). Dev-only (src/Dev is excluded from prod).
 *
 * Uses invented names under the reserved `.example` (RFC 2606) and
 * RFC 5737 / RFC 3849 documentation IP ranges so nothing resembles real data.
 *
 *   php bin/console app:dev:seed-demo --email=demo@northwind.example
 */
#[AsCommand(
    name: 'app:dev:seed-demo',
    description: '[DEV] Seed a demo customer account with zones + records for panel screenshots',
)]
class SeedDemoCommand extends Command
{
    private const TTL = 3600;

    public function __construct(
        private ZoneService $zoneService,
        private RecordService $recordService,
        private UserRepository $userRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('email', null, InputOption::VALUE_REQUIRED, 'Email of the demo user to populate', 'demo@northwind.example');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = (string) $input->getOption('email');

        $data = $this->userRepository->findByEmail($email);
        if ($data === null) {
            $io->error(sprintf('User %s not found. Create it first with app:user:create.', $email));

            return Command::FAILURE;
        }
        $user = User::fromArray($data);

        foreach ($this->zones() as $domain => $records) {
            try {
                $this->zoneService->create($user, $domain, null);
                $io->writeln(sprintf('  <info>+</info> zone %s', $domain));
            } catch (\Throwable $e) {
                $io->writeln(sprintf('  <comment>~</comment> zone %s skipped (%s)', $domain, $e->getMessage()));
                continue;
            }

            $pdns = $domain . '.';
            foreach ($records as [$type, $name, $fields]) {
                $errors = $this->recordService->validateRecord($type, $name, self::TTL, $fields, $pdns);
                if ($errors !== []) {
                    $io->writeln(sprintf('    <error>x</error> %s %s: %s', $type, $name, implode(',', array_keys($errors))));
                    continue;
                }
                try {
                    $this->recordService->createRecord($pdns, $type, $name, self::TTL, $this->recordService->buildContent($type, $fields), $user->getId());
                } catch (\Throwable $e) {
                    $io->writeln(sprintf('    <error>x</error> %s %s: %s', $type, $name, $e->getMessage()));
                }
            }
        }

        $io->success('Demo data seeded for ' . $email);

        return Command::SUCCESS;
    }

    /**
     * @return array<string, list<array{0: string, 1: string, 2: array<string, mixed>}>>
     */
    private function zones(): array
    {
        return [
            'aurora-coffee.example' => [
                ['A', '@', ['address' => '192.0.2.10']],
                ['A', 'www', ['address' => '192.0.2.10']],
                ['A', 'api', ['address' => '198.51.100.20']],
                ['A', 'cdn', ['address' => '203.0.113.30']],
                ['AAAA', '@', ['address' => '2001:db8::10']],
                ['AAAA', 'www', ['address' => '2001:db8::10']],
                ['CNAME', 'blog', ['hostname' => 'hosting.example.net']],
                ['CNAME', 'shop', ['hostname' => 'stores.delta-cycles.example']],
                ['MX', '@', ['priority' => 10, 'host' => 'mail.aurora-coffee.example']],
                ['MX', '@', ['priority' => 20, 'host' => 'mail2.aurora-coffee.example']],
                ['TXT', '@', ['value' => 'v=spf1 include:_spf.aurora-coffee.example -all']],
                ['TXT', '_dmarc', ['value' => 'v=DMARC1; p=reject; rua=mailto:dmarc@aurora-coffee.example']],
                ['CAA', '@', ['flags' => 0, 'tag' => 'issue', 'value' => 'letsencrypt.org']],
                ['SRV', '_sip._tcp', ['priority' => 10, 'weight' => 5, 'port' => 5060, 'target' => 'sip.aurora-coffee.example']],
            ],
            'northlight.example' => [
                ['A', '@', ['address' => '192.0.2.21']],
                ['A', 'www', ['address' => '192.0.2.21']],
                ['AAAA', '@', ['address' => '2001:db8::21']],
                ['MX', '@', ['priority' => 10, 'host' => 'mail.northlight.example']],
                ['TXT', '@', ['value' => 'v=spf1 mx -all']],
            ],
            'pixelforge.example' => [
                ['A', '@', ['address' => '198.51.100.40']],
                ['A', 'www', ['address' => '198.51.100.40']],
                ['CNAME', 'docs', ['hostname' => 'pages.example.net']],
                ['TXT', '@', ['value' => 'v=spf1 -all']],
            ],
            'delta-cycles.example' => [
                ['A', '@', ['address' => '203.0.113.50']],
                ['A', 'www', ['address' => '203.0.113.50']],
                ['AAAA', '@', ['address' => '2001:db8::50']],
                ['MX', '@', ['priority' => 10, 'host' => 'mail.delta-cycles.example']],
                ['CAA', '@', ['flags' => 0, 'tag' => 'issue', 'value' => 'letsencrypt.org']],
            ],
            'harbor-books.example' => [
                ['A', '@', ['address' => '192.0.2.60']],
                ['A', 'www', ['address' => '192.0.2.60']],
                ['AAAA', 'www', ['address' => '2001:db8::60']],
                ['TXT', '@', ['value' => 'v=spf1 include:mail.harbor-books.example -all']],
            ],
            'brightleaf.example' => [
                ['A', '@', ['address' => '198.51.100.70']],
                ['A', 'www', ['address' => '198.51.100.70']],
                ['MX', '@', ['priority' => 5, 'host' => 'inbound.brightleaf.example']],
                ['TXT', '@', ['value' => 'v=spf1 mx -all']],
            ],
            'cedar-hotel.example' => [
                ['A', '@', ['address' => '203.0.113.80']],
                ['A', 'www', ['address' => '203.0.113.80']],
                ['AAAA', '@', ['address' => '2001:db8::80']],
                ['CNAME', 'shop', ['hostname' => 'stores.example.net']],
            ],
            'summit-clinic.example' => [
                ['A', '@', ['address' => '192.0.2.90']],
                ['A', 'api', ['address' => '198.51.100.90']],
                ['AAAA', '@', ['address' => '2001:db8::90']],
                ['TXT', '@', ['value' => 'v=spf1 -all']],
            ],
        ];
    }
}
