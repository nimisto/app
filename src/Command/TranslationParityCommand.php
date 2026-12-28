<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks that translation keys are present in every locale file for each domain.
 * Reports per-domain missing keys. Non-zero exit on any gap – suitable for CI.
 */
#[AsCommand(
    name: 'app:translations:check',
    description: 'Verify translation-key parity across all locale files per domain',
)]
class TranslationParityCommand extends Command
{
    /** Translation domains checked by default. */
    private const DOMAINS = ['messages', 'emails', 'validators'];

    public function __construct(
        #[Autowire('%kernel.project_dir%/translations')]
        private readonly string $translationsDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('domain', 'd', InputOption::VALUE_REQUIRED, 'Check only one domain (e.g. messages)')
            ->addOption('reference', 'r', InputOption::VALUE_REQUIRED, 'Reference locale (default: en)', 'en')
            ->addOption('exclude', 'x', InputOption::VALUE_REQUIRED, 'Comma-separated locales to skip (e.g. "tr,cs")')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Fail on orphan keys (present in a non-reference locale but missing in reference)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $reference = (string) $input->getOption('reference');
        $strict = (bool) $input->getOption('strict');
        $onlyDomain = $input->getOption('domain');
        $domains = $onlyDomain ? [(string) $onlyDomain] : self::DOMAINS;
        $excludeRaw = (string) ($input->getOption('exclude') ?? '');
        $excluded = array_filter(array_map('trim', explode(',', $excludeRaw)));

        $errors = 0;

        foreach ($domains as $domain) {
            $files = glob($this->translationsDir . "/{$domain}.*.yaml") ?: [];
            if ($files === []) {
                $io->warning("No files for domain: {$domain}");
                continue;
            }

            $perLocale = [];
            foreach ($files as $file) {
                if (!preg_match('/' . preg_quote($domain, '/') . '\.([a-z]{2})\.yaml$/', $file, $m)) {
                    continue;
                }
                $locale = $m[1];
                $raw = Yaml::parseFile($file);
                $perLocale[$locale] = is_array($raw) ? $this->flatten($raw) : [];
            }

            if (!isset($perLocale[$reference])) {
                $io->error("Reference locale '{$reference}' not found for domain '{$domain}'");
                $errors++;
                continue;
            }

            $referenceKeys = array_keys($perLocale[$reference]);
            sort($referenceKeys);

            $io->section("Domain: {$domain} (reference: {$reference}, " . count($referenceKeys) . ' keys)');

            $domainOk = true;
            foreach ($perLocale as $locale => $keys) {
                if ($locale === $reference) {
                    continue;
                }
                if (in_array($locale, $excluded, true)) {
                    $io->writeln("  <comment>–</comment> {$locale} (excluded)");
                    continue;
                }
                $localeKeys = array_keys($keys);
                $missing = array_values(array_diff($referenceKeys, $localeKeys));
                $orphans = array_values(array_diff($localeKeys, $referenceKeys));

                $problems = [];
                if ($missing !== []) {
                    $problems[] = sprintf('missing %d', count($missing));
                }
                if ($orphans !== [] && $strict) {
                    $problems[] = sprintf('orphan %d', count($orphans));
                } elseif ($orphans !== []) {
                    $problems[] = sprintf('orphan %d [not counted]', count($orphans));
                }

                if ($problems === []) {
                    $io->writeln("  <info>✓</info> {$locale}");
                    continue;
                }

                $domainOk = false;
                $errors += count($missing);
                if ($strict) {
                    $errors += count($orphans);
                }
                $io->writeln("  <error>✗</error> {$locale} – " . implode(', ', $problems));

                if ($missing !== []) {
                    $preview = array_slice($missing, 0, 10);
                    foreach ($preview as $k) {
                        $io->writeln("      missing: <comment>{$k}</comment>");
                    }
                    if (count($missing) > 10) {
                        $io->writeln('      … and ' . (count($missing) - 10) . ' more');
                    }
                }
                if ($strict && $orphans !== []) {
                    $preview = array_slice($orphans, 0, 10);
                    foreach ($preview as $k) {
                        $io->writeln("      orphan:  <comment>{$k}</comment>");
                    }
                    if (count($orphans) > 10) {
                        $io->writeln('      … and ' . (count($orphans) - 10) . ' more');
                    }
                }
            }

            if ($domainOk) {
                $io->writeln("  <info>All locales in sync.</info>");
            }
        }

        if ($errors > 0) {
            $io->error("Found {$errors} translation gap(s). See details above.");
            return Command::FAILURE;
        }

        $io->success('All translation domains are in parity.');
        return Command::SUCCESS;
    }

    /**
     * Flatten a nested yaml array into dot-notation keys.
     *
     * @param array<mixed> $input
     * @return array<string,string>
     */
    private function flatten(array $input, string $prefix = ''): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $out += $this->flatten($value, $path);
            } else {
                $out[$path] = (string) $value;
            }
        }
        return $out;
    }
}
