<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\Load\RawLoader;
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
 * `shpd-ds raw-fetch <kód> [--att] [--dry-run]` — stáhne a načte snímek
 * spárovaného zdroje převodu jedním příkazem (#185 D49, task U7): nechá
 * zdroj vyrobit balík, stáhne ho, načte jako `raw-load`, stáhne přílohy
 * a zkontroluje je proti seznamu. Kroky řídí {@see RawFetcher}.
 *
 * `--att` jen stáhne a zkontroluje přílohy aktivního snímku, `--dry-run`
 * jen ověří párování a spojení se zdrojem a nic nezapíše.
 *
 * Exit 0 = hotovo a přílohy kompletní, 1 = chyba nebo neúplné přílohy.
 */
class RawFetchCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('raw-fetch')
             ->setDescription('Fetch a snapshot of a paired import source into the raw layer: package, load, attachments and their check (exit 0 done and complete, 1 otherwise)')
             ->addArgument('code', InputArgument::REQUIRED, 'Source code <kind>-<id> (see raw-source list)')
             ->addOption('att', null, InputOption::VALUE_NONE, 'Only download and check the attachments of the active snapshot')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only check the pairing and the connection to the source; write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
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
        $this->configureLogging($config, 'cli: raw-fetch');

        try {
            $resolver = $this->pairingResolver($config);
        } catch (\RuntimeException | \LogicException $e) {
            return $this->fail($output, $e->getMessage());
        }

        // Načtení potřebuje admin přístup k databázi — ověřit dřív, než se
        // na zdroji začne balit.
        $admin = null;
        if (!$attachmentsOnly && !$dryRun) {
            try {
                $admin = $this->createDatabaseManager();
            } catch (\Throwable $e) {
                return $this->fail($output, 'Cannot connect to the database server as admin: ' . $e->getMessage());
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
        );

        $started = microtime(true);
        // Řádky průběhu nesou i text ze zdrojového serveru — nevykládají se jako formátování.
        $progress = static function (string $message) use ($output): void {
            $output->writeln('[' . date('H:i:s') . '] ' . $message, OutputInterface::OUTPUT_RAW);
        };

        try {
            $result = $fetcher->fetch($code, $attachmentsOnly, $dryRun, $progress);
        } catch (RawFetchRefused $e) {
            ErrorLogger::warn('raw fetch refused', ['source' => $code->code(), 'reason' => $e->getMessage(), 'problems' => $e->problems]);
            $output->writeln('<error>Error: ' . OutputFormatter::escape($e->getMessage()) . '</error>');
            foreach ($e->problems as $problem) {
                $output->writeln('  - ' . $problem, OutputInterface::OUTPUT_RAW);
            }
            return Command::FAILURE;
        } catch (RawFetchFailed $e) {
            $output->writeln('<error>Error: ' . OutputFormatter::escape($e->getMessage()) . '</error>');
            foreach ($e->problems as $problem) {
                $output->writeln('  - ' . $problem, OutputInterface::OUTPUT_RAW);
            }
            $output->writeln('The downloaded package was removed from this server.');
            return Command::FAILURE;
        }

        if ($result->dryRun) {
            $output->writeln("<comment>Dry run — the pairing and the connection of source {$code} are fine, nothing fetched.</comment>");
            return Command::SUCCESS;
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

        $output->writeln('');
        $output->writeln('Steps: ' . implode(', ', array_map(
            static fn (array $step): string => $step['step'] . ' ' . self::duration($step['seconds']),
            $result->steps,
        )) . ' — ' . self::duration(microtime(true) - $started) . ' in total.');

        ErrorLogger::info('raw fetch finished', [
            'source' => $code->code(), 'snapshot' => $result->snapshotId, 'attachmentsOnly' => $attachmentsOnly,
            'attachments' => $result->attachments?->state()->value ?? AttState::None->value,
            'ok' => $result->ok(), 'seconds' => round(microtime(true) - $started, 2),
        ]);
        return $result->ok() ? Command::SUCCESS : Command::FAILURE;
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
