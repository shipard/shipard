<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Cli\TailOutput;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Jobs\JobRun;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobRunRefused;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\Load\RawLoader;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\CallbackFetchProgress;
use Shipard\Module\Imports\Core\Transport\FetchResult;
use Shipard\Module\Imports\Core\Transport\RawFetcher;
use Shipard\Module\Imports\Core\Transport\RawFetchFailed;
use Shipard\Module\Imports\Core\Transport\RawFetchRefused;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds raw-fetch <kód> [--att] [--dry-run] [--no-maps-refresh] [--job=<id>]`
 * — stáhne a načte snímek spárovaného zdroje převodu jedním příkazem (#185
 * D49, task U7): nechá zdroj vyrobit balík, stáhne ho, načte jako
 * `raw-load`, stáhne přílohy, zkontroluje je proti seznamu a obnoví mapy
 * (D62). Kroky řídí {@see RawFetcher}.
 *
 * `--att` jen stáhne a zkontroluje přílohy aktivního snímku, `--dry-run`
 * jen ověří párování a spojení se zdrojem a nic nezapíše,
 * `--no-maps-refresh` nechá mapy být.
 *
 * **Běh se zapisuje do evidence úloh** (D58, {@see JobRun}): akce
 * v detailu zdroje založí řádek a pustí tento příkaz s `--job=<id>`, běh
 * z konzole si řádek založí sám. Úloha, kterou převzít nejde, nic nestahuje.
 * `--dry-run` se neeviduje.
 *
 * Exit 0 = hotovo a přílohy kompletní, 1 = chyba nebo neúplné přílohy.
 */
class RawFetchCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('raw-fetch')
             ->setDescription('Fetch a snapshot of a paired import source into the raw layer: package, load, attachments, their check and the refresh of maps (exit 0 done and complete, 1 otherwise)')
             ->addArgument('code', InputArgument::REQUIRED, 'Source code <kind>-<id> (see raw-source list)')
             ->addOption('att', null, InputOption::VALUE_NONE, 'Only download and check the attachments of the active snapshot')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only check the pairing and the connection to the source; write nothing')
             ->addOption('no-maps-refresh', null, InputOption::VALUE_NONE, 'Do not refresh the maps after the new snapshot')
             ->addOption('job', null, InputOption::VALUE_REQUIRED, 'Take over the job record created by the application (id of a running job)');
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
        $attachmentsOnly = (bool) $input->getOption('att');
        $dryRun = (bool) $input->getOption('dry-run');
        $refreshMaps = !(bool) $input->getOption('no-maps-refresh');

        $jobId = null;
        $jobOption = $input->getOption('job');
        if ($jobOption !== null) {
            if (!is_string($jobOption) || preg_match('/^[1-9]\d{0,9}\z/', $jobOption) !== 1) {
                return $this->fail($output, '--job expects the id of a running job (a positive number).');
            }
            if ($dryRun) {
                return $this->fail($output, '--job cannot be combined with --dry-run — a dry run is not recorded.');
            }
            $jobId = (int) $jobOption;
        }
        $this->configureLogging($config, 'cli: raw-fetch');

        try {
            $run = $dryRun ? null : $this->beginJob($config, $code, $attachmentsOnly, $jobId);
        } catch (JobRunRefused $e) {
            ErrorLogger::warn('raw fetch refused', ['source' => $code->code(), 'job' => $jobId, 'reason' => $e->getMessage()]);
            $output->writeln('<error>Error: ' . OutputFormatter::escape($e->getMessage()) . '</error>');
            return Command::FAILURE;
        }

        try {
            [$exit, $result, $error] = $this->fetch($config, $code, $attachmentsOnly, $dryRun, $refreshMaps, $run, $output);
        } catch (\Throwable $e) {
            $run?->failed('Unexpected error: ' . $e->getMessage(), $output->tail());
            throw $e;
        }
        if ($run !== null) {
            $this->endJob($run, $result, $error, $output);
        }
        return $exit;
    }

    /**
     * Evidence úloh převodu (přepsatelné v testech).
     */
    protected function jobLog(DataSourceConfig $config): JobLog
    {
        return JobLog::forDataSource($this->connection($config), $config);
    }

    /**
     * Obnova map po novém snímku (přepsatelné v testech) — konektory jdou
     * stejným švem jako párování.
     */
    protected function createMapRefresher(DataSourceConfig $config): MapRefresher
    {
        $db = $this->connection($config);
        return new MapRefresher(
            $db,
            $config,
            $this->connectors($config),
            TargetTables::forDataSource($db, $config),
            // Plán ze zkompilované konfigurace — nese i kroky modulů (D125).
            ConversionPlan::forDataSource($this->runtime($config), $config),
        );
    }

    /**
     * Řádek evidence pro tento běh: `--job` převezme úlohu z aplikace, jinak
     * si běh založí vlastní. Bez tabulky evidence nebo bez řádku zdroje
     * (první ruční pokus o zdroj, který není v evidenci) běží konzole bez
     * záznamu — převzetí úlohy z aplikace ale selže.
     *
     * @throws JobRunRefused
     */
    private function beginJob(DataSourceConfig $config, SourceCode $code, bool $attachmentsOnly, ?int $jobId): ?JobRun
    {
        $log = $this->jobLog($config);
        if (!$log->available()) {
            if ($jobId !== null) {
                throw new JobRunRefused("Cannot take over job {$jobId}: the job history is unavailable (table " . JobLog::TABLE . ' is missing or the database cannot be reached).');
            }
            return null;
        }
        $source = $this->registry($config)->findSource($code);
        if ($source === null) {
            if ($jobId !== null) {
                throw new JobRunRefused("Cannot take over job {$jobId}: import source {$code} is not registered in this data source.");
            }
            return null;
        }
        return JobRun::begin(
            $log,
            Job::KIND_FETCH,
            (int) $source['id'],
            $code,
            $attachmentsOnly ? Job::MODE_ATTACHMENTS : Job::MODE_SNAPSHOT,
            $jobId,
            $this->paths($config),
            FileOwnership::dataSourceReference($config->getDataSourceDir()),
            $this->fileOwnership(),
        );
    }

    /** Výsledek běhu do evidence úloh. */
    private function endJob(JobRun $run, ?FetchResult $result, ?string $error, TailOutput $output): void
    {
        if ($result === null) {
            $run->failed($error, $output->tail());
            return;
        }
        $attState = $result->snapshotId === null ? null : ($result->attachments?->state()->value ?? AttState::None->value);
        if ($result->attachmentsError !== null) {
            // Nový snímek už platí, ale přílohy se nestáhly — spustit znovu má smysl.
            $run->failed($result->attachmentsError, $output->tail(), $result->snapshotId, $attState);
            return;
        }

        $notes = $result->warnings;
        if ($result->mapsNote !== null) {
            $notes[] = $result->mapsNote;
        }
        if ($result->attachments !== null && !$result->attachments->isComplete()) {
            $notes[] = "Attachments are incomplete: missing {$result->attachments->missing}, size mismatch {$result->attachments->sizeMismatch}.";
        }
        $run->done($result->snapshotId, $attState, $notes === [] ? null : implode("\n", $notes));
    }

    /**
     * Vlastní běh. Vrací exit kód, výsledek (když běh doběhl) a hlášku
     * chyby (když ne) — evidenci úloh uzavírá volající.
     *
     * @return array{int, ?FetchResult, ?string}
     */
    private function fetch(
        DataSourceConfig $config,
        SourceCode $code,
        bool $attachmentsOnly,
        bool $dryRun,
        bool $refreshMaps,
        ?JobRun $run,
        OutputInterface $output,
    ): array {
        try {
            $resolver = $this->pairingResolver($config);
        } catch (\RuntimeException | \LogicException $e) {
            return [$this->fail($output, $e->getMessage()), null, $e->getMessage()];
        }

        // Načtení potřebuje admin přístup k databázi — ověřit dřív, než se
        // na zdroji začne balit.
        $admin = null;
        if (!$attachmentsOnly && !$dryRun) {
            try {
                $admin = $this->createDatabaseManager();
            } catch (\Throwable $e) {
                $message = 'Cannot connect to the database server as admin: ' . $e->getMessage();
                return [$this->fail($output, $message), null, $message];
            }
        }

        $registry = $this->registry($config);
        $paths = $this->paths($config);
        $fetcher = new RawFetcher(
            $config,
            $registry,
            $paths,
            $resolver,
            function () use ($config, $registry, $paths, $admin): RawLoader {
                if ($admin === null) {
                    throw new \LogicException('raw-fetch has no admin connection for the load');
                }
                return new RawLoader($config, $registry, $paths, $admin, $this->createImporter($config->getDataSourceDir()), $this->fileOwnership());
            },
            $this->fileOwnership(),
            mapRefresher: fn (): MapRefresher => $this->createMapRefresher($config),
        );

        $started = microtime(true);
        $progress = new CallbackFetchProgress(
            // Řádky průběhu nesou i text ze zdrojového serveru — nevykládají se jako formátování.
            static function (string $message) use ($output): void {
                $output->writeln('[' . date('H:i:s') . '] ' . $message, OutputInterface::OUTPUT_RAW);
            },
            $run === null ? null : $run->phase(...),
            $run === null ? null : $run->bytes(...),
        );

        try {
            $result = $fetcher->fetch($code, $attachmentsOnly, $dryRun, $progress, $refreshMaps);
        } catch (RawFetchRefused $e) {
            ErrorLogger::warn('raw fetch refused', ['source' => $code->code(), 'reason' => $e->getMessage(), 'problems' => $e->problems]);
            $output->writeln('<error>Error: ' . OutputFormatter::escape($e->getMessage()) . '</error>');
            foreach ($e->problems as $problem) {
                $output->writeln('  - ' . $problem, OutputInterface::OUTPUT_RAW);
            }
            return [Command::FAILURE, null, self::withProblems($e->getMessage(), $e->problems)];
        } catch (RawFetchFailed $e) {
            $output->writeln('<error>Error: ' . OutputFormatter::escape($e->getMessage()) . '</error>');
            foreach ($e->problems as $problem) {
                $output->writeln('  - ' . $problem, OutputInterface::OUTPUT_RAW);
            }
            $output->writeln('The downloaded package was removed from this server.');
            return [Command::FAILURE, null, self::withProblems($e->getMessage(), $e->problems)];
        }

        if ($result->dryRun) {
            $output->writeln("<comment>Dry run — the pairing and the connection of source {$code} are fine, nothing fetched.</comment>");
            return [Command::SUCCESS, $result, null];
        }

        if ($result->load !== null) {
            $this->writeLoadSummary($output, $result->load);
        }
        foreach ($result->warnings as $warning) {
            ErrorLogger::warn('raw fetch warning', ['source' => $code->code(), 'warning' => $warning]);
            $output->writeln('Warning: ' . $warning, OutputInterface::OUTPUT_RAW);
        }

        $output->writeln('');
        $this->writeAttachments($output, $result, $paths->attDir($code));

        if ($result->maps !== null) {
            $output->writeln('');
            $output->writeln(sprintf(
                'Maps refreshed: %d (entries new %d, updated %d, missing in the snapshot %d).',
                count($result->maps->maps),
                $result->maps->created(),
                $result->maps->updated(),
                $result->maps->vanished(),
            ));
            foreach ([...$result->maps->skippedLines(null), ...$result->maps->revertedLines(null)] as $line) {
                $output->writeln($line, OutputInterface::OUTPUT_RAW);
            }
        } elseif ($result->mapsNote !== null) {
            $output->writeln('');
            $output->writeln($result->mapsNote, OutputInterface::OUTPUT_RAW);
        }

        $output->writeln('');
        $output->writeln('Steps: ' . implode(', ', array_map(
            static fn (array $step): string => $step['step'] . ' ' . self::duration($step['seconds']),
            $result->steps,
        )) . ' — ' . self::duration(microtime(true) - $started) . ' in total.');

        ErrorLogger::info('raw fetch finished', [
            'source' => $code->code(), 'snapshot' => $result->snapshotId, 'attachmentsOnly' => $attachmentsOnly,
            'attachments' => $result->attachments?->state()->value ?? AttState::None->value,
            'maps' => $result->maps === null ? null : count($result->maps->maps),
            'job' => $run?->job()->id,
            'ok' => $result->ok(), 'seconds' => round(microtime(true) - $started, 2),
        ]);
        return [$result->ok() ? Command::SUCCESS : Command::FAILURE, $result, null];
    }

    /** @param list<string> $problems */
    private static function withProblems(string $message, array $problems): string
    {
        return $problems === [] ? $message : $message . "\n" . implode("\n", array_map(static fn (string $problem): string => '- ' . $problem, $problems));
    }

    private function writeAttachments(OutputInterface $output, FetchResult $result, string $attDir): void
    {
        if ($result->attachmentsError !== null) {
            $output->writeln('<error>Error: ' . OutputFormatter::escape($result->attachmentsError) . '</error>');
        }
        if ($result->attachments === null) {
            if ($result->attachmentsError === null) {
                $output->writeln('The snapshot carries no attachment list — there are no attachments to download.');
            }
            return;
        }
        $this->writeAttachmentCheck($output, $result->source, (int) $result->snapshotId, $attDir, $result->attachments);
        $output->writeln('');
        if ($result->ok()) {
            $output->writeln('<info>Attachments are complete.</info>');
        } else {
            $output->writeln("<comment>Attachments are incomplete — run shpd-ds raw-fetch {$result->source} --att again.</comment>");
        }
    }

    private static function duration(float $seconds): string
    {
        return $seconds < 60
            ? number_format($seconds, 1, '.', '') . ' s'
            : sprintf('%d min %02d s', intdiv((int) round($seconds), 60), (int) round($seconds) % 60);
    }
}
