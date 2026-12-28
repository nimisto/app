<?php

declare(strict_types=1);

namespace App\Dev\Command;

use App\Service\NsGroupService;
use App\Service\NsServerService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Seed a minimal, working NS group + master NS server for local development.
 *
 * A fresh stack has no NS groups, so zone creation fails: ZoneService::create()
 * needs an active group to attach the zone to. This registers a single master
 * NS server pointing at the Docker PowerDNS (a master with blank API fields
 * inherits the panel's PDNS_API_URL / PDNS_API_KEY) and one active group,
 * available to every user group. Runs the same NsServerService / NsGroupService
 * paths the admin panel uses, so the result is identical to configuring it by
 * hand. Idempotent: a no-op once the `local` group exists. Dev-only (src/Dev is
 * excluded from the prod container).
 *
 *   php bin/console app:dev:seed-ns
 *
 * @see NsServerService creates the `ns_servers` row (master inherits panel PDNS creds)
 * @see NsGroupService  creates the `ns_groups` row and its server / user-group links
 */
#[AsCommand(
    name: 'app:dev:seed-ns',
    description: '[DEV] Seed a local NS group + master server pointing at the Docker PowerDNS',
)]
class SeedNsCommand extends Command
{
    private const GROUP_SLUG = 'local';
    private const SERVER_HOSTNAME = 'ns1.nimisto.local';
    private const LOCAL_IP = '127.0.0.12';

    public function __construct(
        private NsGroupService $nsGroupService,
        private NsServerService $nsServerService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->nsGroupService->getGroupBySlug(self::GROUP_SLUG) !== null) {
            $io->success(sprintf('NS group "%s" already exists – nothing to do.', self::GROUP_SLUG));

            return Command::SUCCESS;
        }

        // Reuse the master server if a previous partial run already created it
        // (its hostname is UNIQUE, so re-creating would fail validation).
        $serverId = null;
        foreach ($this->nsServerService->getAllServers() as $server) {
            if (($server['hostname'] ?? null) === self::SERVER_HOSTNAME) {
                $serverId = (int) $server['id'];
                break;
            }
        }

        if ($serverId === null) {
            $result = $this->nsServerService->createServer(
                'Local PowerDNS',
                self::SERVER_HOSTNAME,
                self::LOCAL_IP,
                null,
                '', // blank api_url -> master inherits PDNS_API_URL
                '', // blank api_key -> master inherits PDNS_API_KEY
                'Local dev',
                true, // isActive
                true, // isMaster
            );

            if (\is_array($result)) {
                return $this->reportErrors($io, 'NS server', $result);
            }

            $serverId = $result;
            $io->writeln(sprintf('  <info>+</info> NS server %s (id=%d) -> Docker PowerDNS', self::SERVER_HOSTNAME, $serverId));
        } else {
            $io->writeln(sprintf('  <comment>~</comment> reusing existing NS server %s (id=%d)', self::SERVER_HOSTNAME, $serverId));
        }

        $result = $this->nsGroupService->createGroup(
            'Local',
            self::GROUP_SLUG,
            'Local dev NS group backed by the Docker PowerDNS.',
            'hostmaster@nimisto.local',
            self::LOCAL_IP, // master_server_ip (AXFR source)
            null,
            3600, // default_ttl
            true, // isActive
            0,    // sortOrder
            [$serverId], // member servers
            [],   // user groups: [] = available to all
        );

        if (\is_array($result)) {
            return $this->reportErrors($io, 'NS group', $result);
        }

        $io->success(sprintf(
            'Seeded NS group "%s" (id=%d) with server %s. Zones can now be created.',
            self::GROUP_SLUG,
            $result,
            self::SERVER_HOSTNAME,
        ));

        return Command::SUCCESS;
    }

    /**
     * Render a service validation-error map and return FAILURE.
     *
     * @param array<string, string|TranslatableMessage> $errors field => error key/message
     */
    private function reportErrors(SymfonyStyle $io, string $what, array $errors): int
    {
        $io->error(sprintf('%s validation failed:', $what));
        foreach ($errors as $field => $message) {
            $text = $message instanceof TranslatableMessage ? $message->getMessage() : (string) $message;
            $io->writeln(sprintf('  <error>%s</error>: %s', $field, $text));
        }

        return Command::FAILURE;
    }
}
