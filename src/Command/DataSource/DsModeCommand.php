<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\OperatingModeTransition;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Režim zdroje dat — `operatingMode` v `config/main.json` (#56 D11, U5,
 * tasks/ds-operating-mode.md, docs/ds-mode.md).
 *
 *   ds-mode                       show
 *   ds-mode trial [--yes]         zkušební režim
 *   ds-mode conversion [--yes]    režim převodu
 *
 * `show` vypíše režim, od kdy platí, jestli jde zdroj dat resetovat a jestli
 * z něj jde pošta ven. Přechody říká {@see OperatingMode::transitionTo()}:
 * z ostrého režimu s potvrzením, ze zkušebního do převodu rovnou, z převodu
 * do zkušebního ne (zdroj dat nemá výchozí data). Do ostrého režimu tento
 * příkaz zatím nevede (tasks/ds-go-live.md).
 *
 * Na produkčním serveru se přechod z ostrého režimu ptá v terminálu — od té
 * chvíle jdou data smazat. Bez terminálu projde jen s `--yes`.
 *
 * Přechod běží pod {@see DataSourceUpgradeLock} a nic dalšího nespouští:
 * pod zámkem se `main.json` načte znovu a zapíše se jen tehdy, když se režim
 * mezitím nezměnil.
 */
class DsModeCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('ds-mode')
             ->setDescription('Show or change the operating mode of the data source (config/main.json operatingMode): show | trial [--yes] | conversion [--yes]')
             ->addArgument('mode', InputArgument::OPTIONAL, 'show | trial | conversion', 'show')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the confirmation of leaving the live mode on a production server');
    }

    protected function getDataSourceDir(): string
    {
        return (string) getcwd();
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

    /** Stdin je terminál — dotaz nesmí zodpovědět přesměrovaný vstup (vzor `ds-class`). */
    protected function stdinIsTerminal(): bool
    {
        return \defined('STDIN') && @stream_isatty(STDIN);
    }

    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    /** Pojistka pošty serveru — nečitelný `server.json` je `drop`; přepsatelné v testech. */
    protected function serverSafety(): MailSafetyConfig
    {
        return MailSafetyConfig::forServer();
    }

    /** Zámek zdroje dat — šev pro testy (adresář běhu mimo `/opt/shipard/run`). */
    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($dsDir);
    }

    protected function lockTimeoutSeconds(): int
    {
        return DataSourceUpgradeLock::DEFAULT_TIMEOUT;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        $config = $this->loadConfig($dsDir, $output);
        if ($config === null) {
            return Command::FAILURE;
        }

        $mode = (string) $input->getArgument('mode');
        return match ($mode) {
            'show' => $this->runShow($config, $output),
            OperatingMode::Trial->value => $this->runSwitch(OperatingMode::Trial, $config, $dsDir, $input, $output),
            OperatingMode::Conversion->value => $this->runSwitch(OperatingMode::Conversion, $config, $dsDir, $input, $output),
            OperatingMode::Live->value => $this->fail($output, 'Going live is not a plain switch of the mode and this command cannot do it yet. A data source in the conversion mode ends it with: shpd-ds ds-conversion off'),
            default => $this->fail($output, "Unknown mode '{$mode}'. Use: show | trial [--yes] | conversion [--yes]"),
        };
    }

    /** `main.json` zdroje dat; `null` = chyba už je vypsaná. */
    protected function loadConfig(string $dsDir, OutputInterface $output): ?DataSourceConfig
    {
        if (!file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Error: Not a Shipard data source directory</error>');
            return null;
        }
        try {
            return new DataSourceConfig($dsDir);
        } catch (\RuntimeException $e) {
            $this->fail($output, 'config/main.json is unusable: ' . $e->getMessage());
            return null;
        }
    }

    protected function runShow(DataSourceConfig $config, OutputInterface $output): int
    {
        $mode = $config->operatingMode();
        $production = $this->getServerMode() === 'production';

        $output->writeln(sprintf('  %-22s %s', 'Operating mode:', match (true) {
            $config->hasInvalidOperatingMode() => sprintf(
                '<comment>%s</comment> (invalid value %s in main.json — counts as live)',
                $mode->value,
                json_encode($config->getOperatingModeRaw(), JSON_UNESCAPED_UNICODE),
            ),
            $mode === OperatingMode::Live => $mode->value,
            default => "<info>{$mode->value}</info>",
        }));
        $output->writeln(sprintf('  %-22s %s', 'Since:', $config->getOperatingModeChanged() ?? 'unknown'));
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
        $output->writeln(sprintf('  %-22s %s', 'Reset from the app:', $mode === OperatingMode::Conversion
            ? '<comment>possible</comment> — actions Rebuild from decisions and Start from the beginning of an import source'
            : 'not possible (only in the conversion mode)'));

        $safety = MailSafetyConfig::forDataSource($this->serverSafety(), $config);
        $output->writeln(sprintf('  %-22s %s', 'Outbound mail:', match (true) {
            $safety->mode === MailSafetyConfig::MODE_OFF => 'goes out (no mail safety)',
            $safety->source === MailSafetyConfig::SOURCE_CONVERSION => '<comment>' . $safety->summary() . '</comment> — held by the conversion mode',
            $safety->scope === MailSafetyConfig::SCOPE_DATA_SOURCE => '<comment>' . $safety->summary() . '</comment> — mail.safety of the data source (shpd-ds ds-mail-safety)',
            default => '<comment>' . $safety->summary() . '</comment> — mail safety of the server',
        }));

        if ($config->hasLegacyConversionKey()) {
            $output->writeln('<comment>  [WARN] main.json holds the conversion mode in the older key "conversion": true — the next shpd-ds ds-upgrade rewrites it to operatingMode</comment>');
        }
        if ($mode === OperatingMode::Conversion && $config->hasSkipProvisioningFlag()) {
            $output->writeln('<comment>  [WARN] main.json has both the conversion mode and skipProvisioning — the conversion mode applies, skipProvisioning has no effect</comment>');
        }
        if ($config->hasLegacyEnableResetFlag()) {
            $output->writeln('<comment>  [WARN] main.json still has "enableReset" — it is no longer read. A disposable testing data source belongs to the trial mode: shpd-ds ds-mode trial</comment>');
        }
        if ($config->hasInvalidOperatingMode()) {
            $this->fail($output, 'operatingMode in config/main.json is invalid — the data source runs as live. Set the mode with: shpd-ds ds-mode trial | conversion, or remove the key.');
            return Command::FAILURE;
        }
        return Command::SUCCESS;
    }

    /** Přechod do zkušebního režimu nebo do převodu podle tabulky přechodů. */
    protected function runSwitch(OperatingMode $target, DataSourceConfig $config, string $dsDir, InputInterface $input, OutputInterface $output): int
    {
        $from = $config->operatingMode();

        switch ($from->transitionTo($target)) {
            case OperatingModeTransition::Unchanged:
                $output->writeln("<comment>unchanged</comment> — the data source is already in the {$target->value} mode.");
                return Command::SUCCESS;

            case OperatingModeTransition::Refused:
                return $this->fail($output, 'A data source in the conversion mode cannot go to the trial mode — it has no default data of Shipard. From the conversion mode the way leads only to the live mode.');

            case OperatingModeTransition::NeedsConfirmation:
                // Od té chvíle jdou data smazat — na produkci potvrzuje člověk
                // u klávesnice, skript jen s výslovným --yes. Ptáme se před
                // zámkem, ať ho dotaz nedrží.
                if ($this->getServerMode() === 'production' && !$input->getOption('yes')) {
                    if (!$input->isInteractive() || !$this->stdinIsTerminal()) {
                        return $this->fail($output, "Leaving the live mode needs a confirmation on a production server — run the command in a terminal, or pass --yes.");
                    }
                    $question = new ConfirmationQuestion(sprintf(
                        "Data source '%s' (%s) is on a PRODUCTION server. %s Switch to the %s mode? [y/N] ",
                        $config->getName(),
                        $config->getId(),
                        $target === OperatingMode::Conversion
                            ? 'In the conversion mode its data can be deleted with ds-reset and with the actions Rebuild from decisions and Start from the beginning from the application, and nothing is sent out.'
                            : 'In the trial mode its data can be deleted with ds-reset and dataset-seed.',
                        $target->value,
                    ), false);
                    if (!$this->getHelper('question')->ask($input, $output, $question)) {
                        $output->writeln('Aborted.');
                        return Command::SUCCESS;
                    }
                }
                break;

            case OperatingModeTransition::Allowed:
                break;
        }

        $exit = $this->writeMode($target, $from, $dsDir, $output);
        if ($exit !== null) {
            return $exit;
        }

        $output->writeln("Operating mode switched to <info>{$target->value}</info>. Nothing else was run.");
        if ($target === OperatingMode::Conversion) {
            $output->writeln('  ds-upgrade now creates the schema and system things only; existing data are left as they are.');
            $output->writeln('  The data source can be reset (shpd-ds ds-reset, actions Rebuild from decisions and Start from the beginning of an import source) — also on a production server.');
            $output->writeln('  Outbound mail and sales registration messages are held until the data source gets its own mail safety (shpd-ds ds-mail-safety).');
            if ($config->hasSkipProvisioningFlag()) {
                $output->writeln('<comment>  [WARN] main.json also has skipProvisioning — it has no effect in the conversion mode</comment>');
            }
        } else {
            $output->writeln('  The data source can be reset (shpd-ds ds-reset, shpd-ds dataset-seed) — also on a production server.');
            $output->writeln('  Everything else works as in the live mode — the trial mode holds neither outbound mail nor sales registration.');
        }
        return Command::SUCCESS;
    }

    /**
     * Zápis režimu pod zámkem zdroje dat: `main.json` se pod zámkem načte
     * znovu a zapíše se jen tehdy, když zdroj dat pořád je v režimu, ze
     * kterého přechod vyšel. Vrací exit kód chyby, nebo `null` = zapsáno.
     */
    protected function writeMode(OperatingMode $target, OperatingMode $expectedFrom, string $dsDir, OutputInterface $output): ?int
    {
        try {
            $lock = $this->createUpgradeLock($dsDir);
            $acquired = $lock->acquire($this->lockTimeoutSeconds(), static function () use ($output): void {
                $output->writeln('Waiting for another upgrade or module change of this data source to finish...');
            });
        } catch (\RuntimeException $e) {
            return $this->fail($output, 'Cannot take the data source upgrade lock: ' . $e->getMessage() . ' — check the run directory (shpd-server fix-permissions).');
        }
        if (!$acquired) {
            return $this->fail($output, sprintf(
                'Another upgrade or module change of this data source is still running (lock %s) — nothing was changed. Try again when it finishes.',
                $lock->path(),
            ));
        }

        try {
            try {
                $current = (new DataSourceConfig($dsDir))->operatingMode();
            } catch (\RuntimeException $e) {
                return $this->fail($output, 'config/main.json is unusable: ' . $e->getMessage());
            }
            if ($current !== $expectedFrom) {
                return $this->fail($output, "The operating mode of the data source changed meanwhile (it is {$current->value} now) — nothing was written. Run the command again.");
            }

            $changedAt = DataSourceState::formatUtc($this->now());
            try {
                MainConfigFile::patch($dsDir, static fn (array $raw): array => MainConfigPatcher::withOperatingMode($raw, $target, $changedAt));
            } catch (\RuntimeException $e) {
                return $this->fail($output, $e->getMessage());
            }
        } finally {
            $lock->release();
        }
        return null;
    }

    protected function fail(OutputInterface $output, string $message): int
    {
        $output->writeln("<error>{$message}</error>");
        return Command::FAILURE;
    }
}
