<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Režim převodu zdroje dat — `conversion` v `config/main.json` (#185 D65, D72,
 * tasks/import-conversion-mode.md).
 *
 *   ds-conversion            show
 *   ds-conversion on [--yes] zapne režim; na produkci s potvrzením
 *   ds-conversion off        vypne režim, nic dalšího nespouští
 *
 * V režimu převodu `ds-upgrade` zakládá jen schéma a systémové věci
 * (referenční data založí převod) a zdroj dat jde resetovat i na produkci —
 * `ds-reset` i akcí Přestavět z rozhodnutí z aplikace. Proto se `on` na produkčním
 * serveru ptá: od té chvíle jde zdroj dat smazat z aplikace. Bez terminálu
 * projde jen s `--yes`.
 *
 * `off` jen odebere klíč: výchozí data Shipardu doplní až další `ds-upgrade`
 * (provisionery jsou idempotentní a doplní jen to, co chybí). S režimem
 * končí i jeho výchozí `drop` odchozí pošty a evidence tržeb (#191 D33,
 * D34); vlastní `mail.safety` zdroje dat zůstává a příkaz ho vypíše.
 */
class DsConversionCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('ds-conversion')
             ->setDescription('Show or change the conversion mode of the data source (config/main.json conversion): show | on [--yes] | off')
             ->addArgument('action', InputArgument::OPTIONAL, 'show | on | off', 'show')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the confirmation of `on` on a production server');
    }

    protected function getDataSourceDir(): string
    {
        return getcwd();
    }

    /** Režim serveru; `development` bez server.json (produkce ho má vždy). */
    protected function getServerMode(): string
    {
        try {
            $cfg = new ServerConfig();
            $cfg->load();
            return $cfg->getMode();
        } catch (\Throwable) {
            return 'development';
        }
    }

    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    /** Stdin je terminál — dotaz nesmí zodpovědět přesměrovaný vstup (vzor `ds-class`). */
    protected function stdinIsTerminal(): bool
    {
        return \defined('STDIN') && @stream_isatty(STDIN);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if (!file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Error: Not a Shipard data source directory</error>');
            return Command::FAILURE;
        }

        try {
            $config = new DataSourceConfig($dsDir);
        } catch (\RuntimeException $e) {
            return $this->fail($output, 'config/main.json is unusable: ' . $e->getMessage());
        }

        $action = (string) $input->getArgument('action');
        return match ($action) {
            'show' => $this->runShow($config, $output),
            'on' => $this->runOn($config, $dsDir, $input, $output),
            'off' => $this->runOff($config, $dsDir, $output),
            default => $this->fail($output, "Unknown action '{$action}'. Use: show | on [--yes] | off"),
        };
    }

    private function runShow(DataSourceConfig $config, OutputInterface $output): int
    {
        $conversion = $config->isConversion();
        $production = $this->getServerMode() === 'production';

        $output->writeln(sprintf('  %-22s %s', 'Conversion mode:', $conversion ? '<info>on</info>' : 'off'));
        $output->writeln(sprintf('  %-22s %s', 'ds-upgrade:', match ($config->provisioningMode()) {
            ProvisioningMode::Conversion => 'schema and system things only — reference data come from the conversion',
            ProvisioningMode::LegacyImport => 'provisioning off (skipProvisioning — 1:1 import)',
            ProvisioningMode::Standard => 'standard provisioning',
        }));

        $reason = $config->productionResetReason();
        $output->writeln(sprintf('  %-22s %s', 'ds-reset:', match (true) {
            !$production => 'allowed (development server)',
            $reason !== null => "<comment>allowed on this production server ({$reason})</comment>",
            default => 'refused (production server)',
        }));
        $output->writeln(sprintf('  %-22s %s', 'Reset from the app:', $conversion
            ? '<comment>possible</comment> — action Rebuild from decisions of an import source'
            : 'not possible (the conversion mode is off)'));

        if ($conversion && $config->hasSkipProvisioningFlag()) {
            $output->writeln('<comment>  [WARN] main.json has both conversion and skipProvisioning — the conversion mode applies, skipProvisioning has no effect</comment>');
        }
        return Command::SUCCESS;
    }

    private function runOn(DataSourceConfig $config, string $dsDir, InputInterface $input, OutputInterface $output): int
    {
        if ($config->isConversion()) {
            $output->writeln('<comment>unchanged</comment> — the conversion mode is already on.');
            return Command::SUCCESS;
        }

        // Na produkci od té chvíle jde zdroj dat smazat z aplikace — potvrzuje
        // člověk u klávesnice, skript jen s výslovným --yes.
        if ($this->getServerMode() === 'production' && !$input->getOption('yes')) {
            if (!$input->isInteractive() || !$this->stdinIsTerminal()) {
                return $this->fail($output, 'Switching the conversion mode on needs a confirmation on a production server — run the command in a terminal, or pass --yes.');
            }
            $question = new ConfirmationQuestion(sprintf(
                "Data source '%s' (%s) is on a PRODUCTION server. In the conversion mode its data can be deleted with ds-reset and with the action Rebuild from decisions from the application. Switch the conversion mode on? [y/N] ",
                $config->getName(),
                $config->getId(),
            ), false);
            if (!$this->getHelper('question')->ask($input, $output, $question)) {
                $output->writeln('Aborted.');
                return Command::SUCCESS;
            }
        }

        try {
            $changedAt = DataSourceState::formatUtc($this->now());
            MainConfigFile::patch($dsDir, static fn (array $raw): array => MainConfigPatcher::withOperatingMode($raw, OperatingMode::Conversion, $changedAt));
        } catch (\RuntimeException $e) {
            return $this->fail($output, $e->getMessage());
        }

        $output->writeln('Conversion mode switched <info>on</info>.');
        $output->writeln('  ds-upgrade now creates the schema and system things only; existing data are left as they are.');
        $output->writeln('  The data source can be reset (shpd-ds ds-reset, action Rebuild from decisions of an import source) — also on a production server.');
        if ($config->hasSkipProvisioningFlag()) {
            $output->writeln('<comment>  [WARN] main.json also has skipProvisioning — it has no effect in the conversion mode</comment>');
        }
        return Command::SUCCESS;
    }

    private function runOff(DataSourceConfig $config, string $dsDir, OutputInterface $output): int
    {
        if (!$config->isConversion()) {
            $output->writeln('<comment>unchanged</comment> — the conversion mode is already off.');
            return Command::SUCCESS;
        }

        try {
            $changedAt = DataSourceState::formatUtc($this->now());
            MainConfigFile::patch($dsDir, static fn (array $raw): array => MainConfigPatcher::withOperatingMode($raw, OperatingMode::Live, $changedAt));
        } catch (\RuntimeException $e) {
            return $this->fail($output, $e->getMessage());
        }

        $output->writeln('Conversion mode switched <info>off</info>. Nothing else was run.');
        // S režimem převodu končí i jeho pojistky ven (#191 D33, D34).
        $output->writeln('  The default hold (drop) of outbound mail and of sales registration messages ends with the conversion mode.');
        $ownSafety = (new DataSourceConfig($dsDir))->getMailSafetySection();
        if ($ownSafety !== null) {
            $output->writeln(sprintf(
                '  The data source keeps its own mail safety: <comment>%s</comment>%s (shpd-ds ds-mail-safety).',
                $ownSafety->summary(),
                $ownSafety->source === MailSafetyConfig::SOURCE_INVALID ? ' (invalid)' : '',
            ));
        }
        if ($config->hasSkipProvisioningFlag()) {
            $output->writeln('<comment>  main.json still has skipProvisioning — ds-upgrade keeps provisioning off (1:1 import).</comment>');
        } else {
            $output->writeln('  The next shpd-ds ds-upgrade adds the default data of Shipard — provisioners are idempotent and add only what is missing.');
        }
        return Command::SUCCESS;
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln("<error>{$message}</error>");
        return Command::FAILURE;
    }
}
