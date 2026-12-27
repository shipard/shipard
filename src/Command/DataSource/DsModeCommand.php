<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\OperatingModeTransition;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\DataSource\GoLive;
use Shipard\Core\DataSource\GoLiveData;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLivePlan;
use Shipard\Core\DataSource\GoLiveRefusal;
use Shipard\Core\DataSource\GoLiveResult;
use Shipard\Core\DataSource\GoLiveRuntime;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;

/**
 * Režim zdroje dat — `operatingMode` v `config/main.json` (#56 D11, U5,
 * tasks/ds-operating-mode.md, docs/ds-mode.md).
 *
 *   ds-mode                       show
 *   ds-mode trial [--yes]         zkušební režim
 *   ds-mode conversion [--yes]    režim převodu
 *   ds-mode live [--keep-data | --empty] [--dry-run] [--yes]
 *                                 ostrý provoz (#56 D13, tasks/ds-go-live.md)
 *
 * `show` vypíše režim, od kdy platí, jestli jde zdroj dat resetovat a jestli
 * z něj jde pošta ven. Přechody do zkušebního režimu a do převodu říká
 * {@see OperatingMode::transitionTo()}: z ostrého režimu s potvrzením, ze
 * zkušebního do převodu rovnou, z převodu do zkušebního ne (zdroj dat nemá
 * výchozí data). Na produkčním serveru se přechod z ostrého režimu ptá
 * v terminálu — od té chvíle jdou data smazat. Bez terminálu projde jen
 * s `--yes`. Tyhle přechody běží pod {@see DataSourceUpgradeLock} a nic
 * dalšího nespouštějí.
 *
 * **`live`** není přepnutí klíče: celý postup dělá služba {@see GoLive}
 * (plán, údržba, uzavření front starého režimu, případný reset, `main.json`,
 * `ds-upgrade`, cron). Příkaz jen vypíše plán, zeptá se a řekne, jak to
 * dopadlo. `--dry-run` skončí u plánu. Bez `--empty` se ptá `[y/N]`,
 * s `--empty` chce na produkci opsat ID; `--yes` přeskočí dotaz, kontroly
 * ne. Zpět z ostrého provozu vede jen `ds-mode trial` (U19).
 */
class DsModeCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('ds-mode')
             ->setDescription('Show or change the operating mode of the data source (config/main.json operatingMode): show | trial [--yes] | conversion [--yes] | live [--keep-data | --empty] [--dry-run] [--yes] — live takes a trial or conversion data source into live operation in one go (queues of the conversion are settled under its mail safety, ds-upgrade, periodic jobs on); the way back from live is only ds-mode trial')
             ->addArgument('mode', InputArgument::OPTIONAL, 'show | trial | conversion | live', 'show')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the confirmation (leaving the live mode on a production server; going live) — checks are never skipped')
             ->addOption('keep-data', null, InputOption::VALUE_NONE, 'live: the data stay (not allowed with a sample dataset)')
             ->addOption('empty', null, InputOption::VALUE_NONE, 'live: start empty — all records and the company settings are deleted, users and the setup of the application stay (not allowed from the conversion mode)')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'live: show what would happen and change nothing');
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
            OperatingMode::Live->value => $this->runLive($config, $dsDir, $input, $output),
            default => $this->fail($output, "Unknown mode '{$mode}'. Use: show | trial [--yes] | conversion [--yes] | live [--keep-data | --empty] [--dry-run] [--yes]"),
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


    // ── live (#56 D13) ──────────────────────────────────────────────────────

    /** Služba přechodu do ostrého provozu — šev pro testy. */
    protected function createGoLive(string $dsDir): GoLive
    {
        return new GoLive($dsDir, GoLiveRuntime::forDataSource($dsDir));
    }

    /** `ds-upgrade` ve stejném procesu (pod zámkem, který služba drží) — šev pro testy. */
    protected function runUpgrade(OutputInterface $output): int
    {
        $app = $this->getApplication();
        if ($app === null) {
            $output->writeln('<error>Cannot run ds-upgrade: no application context</error>');
            return Command::FAILURE;
        }
        return $app->find('ds-upgrade')->run(new ArrayInput([]), $output);
    }

    /**
     * Přechod do ostrého provozu: plán ({@see GoLive::plan()}), potvrzení
     * a provedení ({@see GoLive::execute()}). Příkaz jen vypisuje a ptá se.
     */
    protected function runLive(DataSourceConfig $config, string $dsDir, InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('keep-data') && $input->getOption('empty')) {
            return $this->fail($output, 'Use either --keep-data or --empty, not both.');
        }
        $data = match (true) {
            (bool) $input->getOption('keep-data') => GoLiveData::Keep,
            (bool) $input->getOption('empty') => GoLiveData::Empty,
            default => null,
        };
        $dryRun = (bool) $input->getOption('dry-run');
        $yes = (bool) $input->getOption('yes');
        $terminal = $input->isInteractive() && $this->stdinIsTerminal();
        $goLive = $this->createGoLive($dsDir);

        try {
            $plan = $goLive->plan($data);

            // Zkušební zdroj dat bez ukázkové sady: co s daty, říká uživatel.
            if ($plan->needsDataChoice && !$dryRun) {
                if (!$terminal) {
                    return $this->fail($output, 'Say what happens to the data of this trial data source: --keep-data (the data stay) or --empty (all records and the company settings are deleted).');
                }
                $answer = $this->getHelper('question')->ask($input, $output, new ChoiceQuestion(
                    'What happens to the data of this trial data source?',
                    ['keep' => 'the data stay', 'empty' => 'start empty — all records and the company settings are deleted'],
                ));
                $plan = $goLive->plan($answer === 'empty' ? GoLiveData::Empty : GoLiveData::Keep);
            }
        } catch (GoLiveRefusal $e) {
            return $this->fail($output, $e->getMessage());
        } catch (\RuntimeException $e) {
            return $this->fail($output, 'The plan could not be computed: ' . $e->getMessage());
        }

        if ($plan->action === GoLivePlan::NOTHING) {
            return $this->reportNothing($plan, $output);
        }

        $this->printPlan($plan, $config, $output);

        if ($dryRun) {
            $output->writeln('<comment>Dry run — nothing was changed.</comment>');
            return $plan->hasBlock() ? Command::FAILURE : Command::SUCCESS;
        }
        if ($plan->hasBlock()) {
            return $this->fail($output, 'The data source cannot go live — see the blocking findings above. Nothing was changed.');
        }

        // Dokončení přerušeného přechodu se neptá: potvrzený už byl a nic nemaže.
        if ($plan->action === GoLivePlan::TRANSITION && !$yes) {
            if (!$terminal) {
                return $this->fail($output, 'Going live needs a confirmation — run the command in a terminal, or pass --yes.');
            }
            $helper = $this->getHelper('question');
            if ($plan->data === GoLiveData::Empty && $plan->production) {
                // Mazání dat na produkci potvrzuje opsané ID, ne y.
                $answer = $helper->ask($input, $output, new Question(
                    "Type the data source ID ({$config->getId()}) to confirm that ALL ITS DATA are deleted: ",
                ));
                if (trim((string) $answer) !== $config->getId()) {
                    $output->writeln('<comment>Aborted — the ID does not match, nothing was changed.</comment>');
                    return Command::FAILURE;
                }
            } elseif (!$helper->ask($input, $output, new ConfirmationQuestion(
                $plan->data === GoLiveData::Empty
                    ? 'Delete all the data and take the data source into live operation? [y/N] '
                    : 'Take the data source into live operation? [y/N] ',
                false,
            ))) {
                $output->writeln('Aborted.');
                return Command::SUCCESS;
            }
        }

        $from = $plan->from;
        $result = $goLive->execute(
            $plan,
            fn (): int => $this->runUpgrade($output),
            static function (string $step) use ($output, $from): void {
                $label = match ($step) {
                    GoLive::STEP_MAINTENANCE => 'Maintenance on — the data source is closed',
                    GoLive::STEP_FINISH => "Closing what belongs to the {$from->value} mode",
                    GoLive::STEP_RESET => 'Deleting the data and the company settings',
                    GoLive::STEP_CONFIG => 'Writing the live mode to config/main.json',
                    GoLive::STEP_UPGRADE => 'Running ds-upgrade',
                    GoLive::STEP_STATE => 'Periodic jobs on, maintenance off',
                    default => null,
                };
                if ($label !== null) {
                    $output->writeln("<info>→ {$label}</info>");
                }
            },
            $this->lockTimeoutSeconds(),
            static function () use ($output): void {
                $output->writeln('Waiting for another upgrade or module change of this data source to finish...');
            },
        );

        return $this->reportResult($result, $plan, $output);
    }

    /** Ostrý zdroj dat, kde není co dělat — U17: vypnutý cron jen ohlásit, zapnout ho musí správce. */
    private function reportNothing(GoLivePlan $plan, OutputInterface $output): int
    {
        $output->writeln('<comment>unchanged</comment> — the data source is already live.');
        $state = $plan->state;
        if ($state->isCorrupted()) {
            $output->writeln('<comment>  [WARN] config/state.json is damaged — the data source is closed (shpd-ds ds-state).</comment>');
        } elseif ($state->isMaintenanceActive()) {
            $output->writeln(sprintf(
                '<comment>  [WARN] The data source is in maintenance (%s) that this command did not switch on — shpd-ds ds-state maintenance --off ends it.</comment>',
                (string) $state->getMaintenanceReason(),
            ));
        } elseif (!$state->isCronEnabled()) {
            $output->writeln('<comment>  [WARN] Periodic jobs are off — no mail goes out and no documents are issued. If nobody switched them off on purpose: shpd-ds ds-state cron --on</comment>');
        }
        return Command::SUCCESS;
    }

    /** Výpis plánu před potvrzením (U11). */
    private function printPlan(GoLivePlan $plan, DataSourceConfig $config, OutputInterface $output): void
    {
        $row = static fn (string $label, string $text): string => sprintf('  %-16s %s', $label, $text);

        $output->writeln(sprintf(
            '<info>Data source: %s (%s)</info>%s',
            $config->getName(),
            $config->getId(),
            $plan->production ? ' — <comment>PRODUCTION server</comment>' : '',
        ));

        if ($plan->action === GoLivePlan::RESUME) {
            $output->writeln($row('Mode:', 'live — an interrupted transition is finished'));
            $output->writeln($row('', 'the data source is in maintenance from ds-mode; this run repeats ds-upgrade and opens it'));
        } else {
            $output->writeln($row('Mode:', "{$plan->from->value} → <info>live</info>"));
            $output->writeln($row('Data:', match ($plan->data) {
                GoLiveData::Keep => 'stay as they are',
                GoLiveData::Empty => $plan->reset !== null
                    ? sprintf(
                        '<comment>deleted</comment> — %d tables%s and %d company settings; users, sign-in, API keys, AI, mail senders, print texts and the look stay',
                        count($plan->reset->drop),
                        $plan->resetRows !== null ? " (about {$plan->resetRows} rows)" : '',
                        count($plan->reset->companySettings),
                    )
                    : '<comment>deleted</comment>',
                null => '<comment>not decided</comment> — choose --keep-data or --empty',
            }));
            if ($plan->heldDataset !== null) {
                $output->writeln($row('', "sample dataset '{$plan->heldDataset}'"));
            }
        }

        $output->writeln($row('ds-upgrade:', match ($plan->provisioningAfter) {
            ProvisioningMode::LegacyImport => 'provisioning stays off (skipProvisioning — 1:1 import)',
            default => $plan->from === OperatingMode::Conversion
                ? 'adds the default data of Shipard that the conversion did not create'
                : 'standard provisioning',
        }));
        $output->writeln($row('Periodic jobs:', $plan->turnsCronOn() ? '<info>switched on</info>' : 'stay on'));

        $safety = $plan->mailSafetyAfter;
        $output->writeln($row('Outbound mail:', match (true) {
            !$safety->isActive() => 'goes out to real recipients (no mail safety)',
            $plan->dataSourceHoldsMailAfter() => '<comment>' . $safety->summary() . '</comment> — mail.safety of the data source stays',
            default => '<comment>' . $safety->summary() . '</comment> — mail safety of the server',
        }));

        foreach ($plan->findings as $finding) {
            $output->writeln($this->findingLine($finding));
        }
        if ($plan->dataSourceHoldsMailAfter()) {
            $this->warnOwnMailSafety($plan, $output);
        }
        $output->writeln('');
    }

    private function findingLine(GoLiveFinding $finding): string
    {
        $module = $finding->module !== null ? "{$finding->module}: " : '';
        return match ($finding->severity) {
            GoLiveFinding::BLOCK => "<error>  [BLOCK] {$module}{$finding->message}</error>",
            GoLiveFinding::WARNING => "<comment>  [WARN]  {$module}{$finding->message}</comment>",
            default => "  [INFO]  {$module}{$finding->message}",
        };
    }

    /** Vlastní sekce pojistky zdroje dat přechod přežije — ostrý zdroj dat by dál neposílal ven (U11). */
    private function warnOwnMailSafety(GoLivePlan $plan, OutputInterface $output): void
    {
        $output->writeln(sprintf(
            '<comment>  [WARN]  The data source has its own mail safety (%s) and it stays: after going live mail still does NOT reach real recipients. Remove it with: shpd-ds ds-mail-safety unset</comment>',
            $plan->mailSafetyAfter->summary(),
        ));
    }

    /** Jak přechod dopadl a co s tím (U16, U17). */
    private function reportResult(GoLiveResult $result, GoLivePlan $plan, OutputInterface $output): int
    {
        $from = $plan->from->value;
        switch ($result->status) {
            case GoLiveResult::DONE:
                $output->writeln('');
                $output->writeln('The data source is <info>live</info>: periodic jobs are on and the maintenance is over.');
                if ($result->dataDeleted) {
                    $output->writeln('  It starts empty — the setup guide asks for the company settings again.');
                }
                if ($plan->dataSourceHoldsMailAfter()) {
                    $this->warnOwnMailSafety($plan, $output);
                }
                $output->writeln('  The way back leads only through: shpd-ds ds-mode trial');
                return Command::SUCCESS;

            case GoLiveResult::NOTHING:
                return $this->reportNothing($plan, $output);

            case GoLiveResult::BUSY:
                return $this->fail($output, sprintf(
                    'Another upgrade or module change of this data source is still running (lock %s) — nothing was changed. Try again when it finishes.',
                    (string) $result->error,
                ));

            case GoLiveResult::CHANGED:
                return $this->fail($output, 'The data source changed since the plan was shown'
                    . ($result->error !== null ? " ({$result->error})" : '')
                    . ' — nothing was changed. Run the command again.');

            case GoLiveResult::BLOCKED:
                foreach ($result->findings as $finding) {
                    $output->writeln($this->findingLine($finding));
                }
                if ($result->step === GoLive::STEP_FINISH) {
                    $output->writeln("<error>Something of the {$from} mode could not be closed — the mode was NOT changed.</error>");
                    $this->sayMaintenance($result, $output);
                    return Command::FAILURE;
                }
                return $this->fail($output, 'The data source cannot go live — see the blocking findings above. Nothing was changed.');

            default:
                if ($result->step === GoLive::STEP_LOCK) {
                    return $this->fail($output, 'Cannot take the data source upgrade lock: ' . $result->error . ' — check the run directory (shpd-server fix-permissions). Nothing was changed.');
                }
                if ($result->modeChanged) {
                    // U17: ostrý, ale nedokončený — zůstává zavřený.
                    $output->writeln("<error>The step '{$result->step}' failed: {$result->error}</error>");
                    $output->writeln('<comment>The data source is already live but NOT finished: it stays in maintenance, so it is closed and sends nothing.</comment>');
                    $output->writeln('Fix the cause and finish the transition with: shpd-ds ds-mode live');
                    return Command::FAILURE;
                }
                // U16: režim se nezměnil.
                $output->writeln("<error>The step '{$result->step}' failed: {$result->error}</error>");
                $output->writeln("The mode was NOT changed — the data source stays in the {$from} mode.");
                if ($result->dataDeleted) {
                    $output->writeln('<comment>The reset already ran: the data source is EMPTY and may have no tables. Run shpd-ds ds-upgrade to create them again, then repeat: shpd-ds ds-mode live --empty</comment>');
                }
                $this->sayMaintenance($result, $output);
                return Command::FAILURE;
        }
    }

    private function sayMaintenance(GoLiveResult $result, OutputInterface $output): void
    {
        $output->writeln($result->maintenanceOn
            ? '<comment>The maintenance could not be switched off — the data source is closed. Open it with: shpd-ds ds-state maintenance --off</comment>'
            : 'The maintenance is off again.');
    }

    protected function fail(OutputInterface $output, string $message): int
    {
        $output->writeln("<error>{$message}</error>");
        return Command::FAILURE;
    }
}
