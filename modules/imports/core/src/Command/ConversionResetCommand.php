<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Cli\TailOutput;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\DataSource\ResetPlan;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobRun;
use Shipard\Module\Imports\Core\Jobs\JobRunRefused;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Společný základ příkazů, které v režimu převodu **smažou data zdroje dat
 * a založí schéma znovu** (#185 D72, #196 D146): Přestavět z rozhodnutí
 * ({@see ImportRebuildCommand}) a Začít od začátku
 * ({@see ImportStartOverCommand}). Co je společné, je tu jednou — podtřída
 * říká jen, co vypíše, na co se zeptá a co udělá kolem resetu:
 *
 * - kontroly: režim převodu (`conversion` v `main.json` — jediné, co mazání
 *   dat povoluje, proto i na produkčním serveru), evidence úloh, zdroj
 *   v evidenci a odemčený;
 * - potvrzení jako u `ds-reset` — jen z konzole; úlohu z aplikace potvrdil
 *   dialog akce a příkaz ji s `--job=<id>` převezme ({@see JobRun});
 * - fáze `reset` + `upgrade` pod zámkem upgradu zdroje dat
 *   ({@see resetAndUpgrade()}): cron rozpracovaný zdroj dat přeskočí
 *   a nepotká se s ním změna modulů. Režim převodu se pod zámkem ověřuje
 *   znovu (#56 D11, U8) — zdroj dat, který mezitím přešel do ostrého
 *   provozu, se nemaže. Háček {@see beforeReset()} běží už pod
 *   zámkem, ale před mazáním — co v něm selže, nechá data netknutá;
 * - švy pro testy: evidence úloh, reset, upgrade, zámek a jeho lhůta.
 *
 * Selhání při mazání nebo při upgradu nechá zdroj dat neúplný: úloha končí
 * `failed` a hláška říká, co dál ({@see incompleteHint()}).
 */
abstract class ConversionResetCommand extends RawCommand
{
    /** Druh úlohy v evidenci ({@see Job::KINDS}). */
    abstract protected function kind(): string;

    /** Název akce v hláškách — jako popisek akce v aplikaci. */
    abstract protected function actionName(): string;

    /**
     * Výpis plánu pod hlavičkou zdroje dat — co se smaže a co se stane pak.
     * Řádky plánu resetu píše {@see writeResetPlan()}.
     */
    abstract protected function reportPlan(DataSourceConfig $config, SourceCode $code, ResetPlan $plan, InputInterface $input, OutputInterface $output): void;

    /** Dotaz z konzole — bez `[y/N]`, to doplní základ. */
    abstract protected function confirmQuestion(ResetPlan $plan): string;

    /**
     * Vlastní běh úlohy — typicky {@see resetAndUpgrade()} a co po něm;
     * výsledek úlohy zapisuje podtřída (`$run->done()`), selhání přes
     * {@see failJob()}. Neočekávaná výjimka úlohu uzavře jako selhanou.
     */
    abstract protected function runJob(
        DataSourceConfig $config,
        SourceCode $code,
        int $sourceId,
        DataSourceReset $reset,
        ResetPlan $plan,
        JobRun $run,
        InputInterface $input,
        TailOutput $output,
    ): int;

    /** Argument a volby společné oběma příkazům; podtřída přidá své v `configure()`. */
    protected function configureResetCommand(string $name, string $description): void
    {
        $this->setName($name)
             ->setDescription($description)
             ->addArgument('code', InputArgument::REQUIRED, 'Source code: <kind>-<id>')
             ->addOption('job', null, InputOption::VALUE_REQUIRED, 'Take over the job record created by the application (id of a running job)')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the confirmation prompt');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output = new TailOutput($output);
        $config = $this->dataSource($output);
        if ($config === null) {
            return Command::FAILURE;
        }
        $code = $this->sourceCode((string) $input->getArgument('code'), $output);
        if ($code === null) {
            return Command::FAILURE;
        }

        $jobId = null;
        $jobOption = $input->getOption('job');
        if ($jobOption !== null) {
            if (!is_string($jobOption) || preg_match('/^[1-9]\d{0,9}\z/', $jobOption) !== 1) {
                return $this->fail($output, '--job expects the id of a running job (a positive number).');
            }
            $jobId = (int) $jobOption;
        }
        $this->configureLogging($config, 'cli: ' . (string) $this->getName());

        // Režim převodu je jediné, co mazání dat povoluje — dřív, než se
        // sáhne na evidenci úloh.
        if (!$config->isConversion()) {
            return $this->fail($output, $this->actionName() . ' is possible only in the conversion mode of the data source (shpd-ds ds-mode conversion).');
        }

        $log = $this->jobLog($config);
        if (!$log->available()) {
            return $this->fail($output, 'The job history is unavailable (table ' . JobLog::TABLE . ' is missing or the database cannot be reached) — run shpd-ds ds-upgrade.');
        }
        $source = $this->registry($config)->findSource($code);
        if ($source === null) {
            return $this->fail($output, "Import source {$code} is not registered in this data source.");
        }
        if ((string) ($source['state'] ?? '') === SourceState::Locked->value) {
            return $this->fail($output, "Import source {$code} is locked — its conversion is closed.");
        }
        $sourceId = (int) $source['id'];

        $exit = $this->prepare($config, $code, $sourceId, $output);
        if ($exit !== null) {
            return $exit;
        }

        $reset = $this->createReset($config);
        foreach ($reset->moduleErrors as $error) {
            $output->writeln('<error>' . OutputFormatter::escape($error) . '</error>');
        }
        $plan = $reset->plan();
        $output->writeln('<info>Data source: ' . OutputFormatter::escape($config->getName()) . ' (' . $config->getId() . ')</info>');
        $output->writeln($config->isFree()
            ? 'Data class: free'
            : '<comment>Data class: realCopy — ' . OutputFormatter::escape($config->getPurpose() ?? 'no purpose set') . '</comment>');
        $this->reportPlan($config, $code, $plan, $input, $output);

        // Úlohu z aplikace potvrdil dialog akce; z konzole se ptáme tady,
        // ještě před založením úlohy.
        if ($jobId === null && !$input->getOption('yes')) {
            $question = new ConfirmationQuestion(
                ($config->isFree() ? '' : 'This data source is a REAL COPY (purpose: ' . ($config->getPurpose() ?? 'none') . '). ')
                . $this->confirmQuestion($plan) . ' [y/N] ',
                false,
            );
            if (!$this->getHelper('question')->ask($input, $output, $question)) {
                $output->writeln('Aborted.');
                return Command::SUCCESS;
            }
        }

        try {
            $run = JobRun::begin(
                $log,
                $this->kind(),
                $sourceId,
                $code,
                Job::MODE_ALL,
                $jobId,
                $this->paths($config),
                FileOwnership::dataSourceReference($config->getDataSourceDir()),
                $this->fileOwnership(),
            );
        } catch (JobRunRefused $e) {
            ErrorLogger::warn($this->logEvent('refused'), ['source' => $code->code(), 'job' => $jobId, 'reason' => $e->getMessage()]);
            return $this->fail($output, OutputFormatter::escape($e->getMessage()));
        }

        try {
            return $this->runJob($config, $code, $sourceId, $reset, $plan, $run, $input, $output);
        } catch (\Throwable $e) {
            $run->failed('Unexpected error: ' . $e->getMessage() . ' ' . $this->incompleteHint(), $output->tail());
            throw $e;
        }
    }

    // ── Háčky podtřídy ─────────────────────────────────────────────────────

    /**
     * Před výpisem plánu — co podtřída potřebuje zjistit, než se zeptá
     * (a nad čím může skončit chybou dřív, než vznikne úloha). Vrací exit
     * kód, nebo `null` = pokračovat.
     */
    protected function prepare(DataSourceConfig $config, SourceCode $code, int $sourceId, OutputInterface $output): ?int
    {
        return null;
    }

    /**
     * Pod zámkem upgradu, před mazáním dat — co se tu nepovede, nechá data
     * netknutá. Vrací exit kód po {@see failJob()}, nebo `null` = pokračovat.
     */
    protected function beforeReset(JobRun $run, DataSourceConfig $config, SourceCode $code, int $sourceId, TailOutput $output): ?int
    {
        return null;
    }

    // ── Švy pro testy ──────────────────────────────────────────────────────

    /** Evidence úloh převodu. */
    protected function jobLog(DataSourceConfig $config): JobLog
    {
        return JobLog::forDataSource($this->connection($config), $config);
    }

    /** Plán a provedení resetu — testy nesmí sdílený zdroj dat smazat. */
    protected function createReset(DataSourceConfig $config): DataSourceReset
    {
        return DataSourceReset::forDataSource($config, $this->connection($config));
    }

    /** `ds-upgrade` ve stejném procesu (vzor `ds-reset`). */
    protected function runUpgrade(OutputInterface $output): int
    {
        $app = $this->getApplication();
        if ($app === null) {
            $output->writeln('<error>Cannot run ds-upgrade: no application context</error>');
            return Command::FAILURE;
        }
        return $app->find('ds-upgrade')->run(new ArrayInput([]), $output);
    }

    /** Zámek upgradu zdroje dat — po dobu mazání a zakládání schématu. */
    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($dsDir);
    }

    protected function lockTimeoutSeconds(): int
    {
        return DataSourceUpgradeLock::DEFAULT_TIMEOUT;
    }

    /**
     * `main.json` zdroje dat načtený znovu — pod zámkem upgradu, těsně před
     * mazáním (#56 D11, U8). Konfigurace z {@see dataSource()} je z doby
     * před čekáním na zámek.
     */
    protected function reloadConfig(DataSourceConfig $config): DataSourceConfig
    {
        return new DataSourceConfig($config->getDataSourceDir());
    }

    // ── Společný běh ───────────────────────────────────────────────────────

    /**
     * Fáze `reset` a `upgrade` pod zámkem upgradu zdroje dat; před nimi
     * {@see beforeReset()}. Mapy zdroje se po resetu označí jako neaktuální
     * — cíle rozhodnutých položek zanikly (u Začít od začátku už žádné
     * nejsou). Vrací exit kód selhání, nebo `null` = obojí doběhlo.
     */
    protected function resetAndUpgrade(
        JobRun $run,
        DataSourceConfig $config,
        SourceCode $code,
        int $sourceId,
        DataSourceReset $reset,
        ResetPlan $plan,
        TailOutput $output,
    ): ?int {
        $lock = $this->createUpgradeLock($config->getDataSourceDir());
        try {
            $acquired = $lock->acquire($this->lockTimeoutSeconds(), static function () use ($output): void {
                $output->writeln('Waiting for another upgrade or module change of this data source to finish...');
            });
        } catch (\RuntimeException $e) {
            return $this->failJob($run, $output, 'Cannot take the data source upgrade lock: ' . $e->getMessage() . ' Nothing was deleted.');
        }
        if (!$acquired) {
            return $this->failJob($run, $output, 'Another upgrade or module change of this data source is still running. Nothing was deleted — try again when it finishes.');
        }

        try {
            // Režim se ověřuje znovu až pod zámkem (U8): zdroj dat, který
            // mezi kontrolou a zámkem přešel do ostrého provozu, se nemaže
            // — ani jeho rozhodnutí převodu (beforeReset).
            try {
                $stillConversion = $this->reloadConfig($config)->isConversion();
            } catch (\RuntimeException $e) {
                return $this->failJob($run, $output, 'config/main.json is unusable: ' . $e->getMessage() . ' Nothing was deleted.');
            }
            if (!$stillConversion) {
                ErrorLogger::warn($this->logEvent('refused'), ['source' => $code->code(), 'reason' => 'the data source left the conversion mode']);
                return $this->failJob($run, $output, 'The data source is no longer in the conversion mode — ' . $this->actionName() . ' is possible only there. Nothing was deleted.');
            }

            $exit = $this->beforeReset($run, $config, $code, $sourceId, $output);
            if ($exit !== null) {
                return $exit;
            }

            $run->phase(Job::PHASE_RESET);
            $output->writeln('Dropping ' . count($plan->drop) . ' table(s)...');
            try {
                $reset->execute($plan);
                // Cíle rozhodnutých položek zanikly — mapy jsou neaktuální,
                // dokud neprojdou obnovou (i když ta selže).
                (new MapStore($this->connection($config)))->markStale();
            } catch (\Throwable $e) {
                ErrorLogger::error($this->logEvent('failed'), ['source' => $code->code(), 'step' => Job::PHASE_RESET, 'reason' => $e->getMessage()]);
                return $this->failJob($run, $output, 'Deleting the data failed: ' . $e->getMessage() . ' ' . $this->incompleteHint());
            }

            $run->phase(Job::PHASE_UPGRADE);
            $output->writeln('Running ds-upgrade to recreate the schema...');
            if ($this->runUpgrade($output) !== Command::SUCCESS) {
                ErrorLogger::error($this->logEvent('failed'), ['source' => $code->code(), 'step' => Job::PHASE_UPGRADE]);
                return $this->failJob($run, $output, 'ds-upgrade failed after the data were deleted. ' . $this->incompleteHint());
            }
        } finally {
            $lock->release();
        }
        return null;
    }

    /**
     * Řádky plánu resetu ve výpisu: co zůstane, co se smaže, která
     * nastavení a soubory příloh.
     *
     * @param string $keeps co drží tabulky z `keepOnReset` — věta za pomlčkou
     */
    protected static function writeResetPlan(ResetPlan $plan, string $keeps, OutputInterface $output): void
    {
        $output->writeln('  keeps ' . count($plan->keep) . ' table(s) — ' . $keeps);
        $output->writeln('  drops ' . count($plan->drop) . ' table(s) — all data of the data source');
        if ($plan->clearSettings !== []) {
            $output->writeln('  clears ' . count($plan->clearSettings) . ' setting(s) holding ids of rows in dropped tables');
        }
        if ($plan->cleansAttachments) {
            $output->writeln('  clears att/ and cache/thumbnails/');
        }
    }

    /** Hláška k úloze, která zdroj dat nechala neúplný. */
    protected function incompleteHint(): string
    {
        return 'The data source may be incomplete — run ' . $this->actionName() . ' again, or shpd-ds ds-upgrade.';
    }

    /** Klíč záznamu v logu: `import <druh úlohy> <co>`. */
    protected function logEvent(string $what): string
    {
        return 'import ' . $this->kind() . ' ' . $what;
    }

    protected function failJob(JobRun $run, TailOutput $output, string $message): int
    {
        $output->writeln('<error>Error: ' . OutputFormatter::escape($message) . '</error>');
        $run->failed($message, $output->tail());
        return Command::FAILURE;
    }
}
