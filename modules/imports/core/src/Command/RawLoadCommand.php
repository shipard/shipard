<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\Load\DumpImporter;
use Shipard\Module\Imports\Core\Raw\Load\LoadPreflight;
use Shipard\Module\Imports\Core\Raw\Load\RawLoadFailed;
use Shipard\Module\Imports\Core\Raw\Load\RawLoadRefused;
use Shipard\Module\Imports\Core\Raw\Load\RawLoader;
use Shipard\Module\Imports\Core\Raw\Package\PackageException;
use Shipard\Module\Imports\Core\Raw\Package\PackageValidator;
use Shipard\Module\Imports\Core\Raw\TableColumns;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds raw-load <balík> [--dry-run]` — načte snímek cizího systému do
 * surové vrstvy (#185 D17–D22, task U5): ověří balík, nahraje dump do
 * samostatné databáze jen ke čtení, vymaže sloupce s tajemstvím (D39),
 * změří řádky, uloží seznam příloh a atomicky přepne aktivní snímek zdroje. `--dry-run` jen ověří balík,
 * třídu dat a stav zdroje — nic nezapíše.
 */
class RawLoadCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('raw-load')
             ->setDescription('Load a snapshot package of another system into the raw layer (read-only database next to the data source)')
             ->addArgument('package', InputArgument::REQUIRED, 'Package directory (manifest.json, database dump, attachment list)')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only check the package, the data class and the source; write nothing');
    }

    /** Šev pro testy. */
    protected function createImporter(string $dataSourceDir): DumpImporter
    {
        return new DumpImporter($dataSourceDir, $this->fileOwnership());
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->dataSource($output);
        if ($config === null) {
            return Command::FAILURE;
        }
        $this->configureLogging($config, 'cli: raw-load');

        $dir = (string) $input->getArgument('package');
        $dryRun = (bool) $input->getOption('dry-run');
        $validator = new PackageValidator();
        $registry = $this->registry($config);
        $preflight = new LoadPreflight($config, $registry);

        try {
            // Třída dat se rozhoduje z manifestu — dřív než čtení celého dumpu.
            $manifest = $validator->manifest($dir);
            $preflight->checkDataClass($manifest);

            $output->writeln("Checking the package of source <comment>{$manifest->source}</comment> (snapshot taken {$manifest->snapshotAt->format('Y-m-d H:i P')})…");
            $package = $validator->validate($dir);
            $state = $preflight->inspectSource($manifest->source);
        } catch (PackageException $e) {
            $output->writeln('<error>Error: The package cannot be loaded:</error>');
            foreach ($e->problems as $problem) {
                $output->writeln('  - ' . $problem);
            }
            ErrorLogger::warn('raw snapshot refused', ['reason' => 'invalid package', 'problems' => $e->problems]);
            return Command::FAILURE;
        } catch (RawLoadRefused $e) {
            ErrorLogger::warn('raw snapshot refused', ['reason' => $e->getMessage()]);
            return $this->fail($output, $e->getMessage());
        }

        $output->writeln('  Tables:      ' . count($manifest->tables) . ' (' . count($manifest->excludedTables) . ' left out by profile "' . $manifest->profile . '")');
        $output->writeln('  Dump:        ' . self::bytes($manifest->databaseBytes));
        $output->writeln('  Attachments: ' . ($manifest->hasAttachments()
            ? $manifest->attachmentsFiles . ' files, ' . self::bytes($manifest->attachmentsBytes) . ' (list only)'
            : 'no list'));
        $output->writeln('  Secrets:     ' . ($manifest->redactColumns === []
            ? 'no columns to redact'
            : TableColumns::count($manifest->redactColumns) . ' columns in ' . count($manifest->redactColumns) . ' tables to redact'));
        $output->writeln('  Source:      ' . ($state['source'] === null ? 'new' : 'known')
            . ($state['active'] === null ? ', no active snapshot' : ', active snapshot ' . $state['active']['id'] . ' will be replaced'));
        if ($manifest->nonTransactionalTables !== []) {
            $output->writeln('  <comment>Not InnoDB (may be inconsistent with the rest): ' . implode(', ', $manifest->nonTransactionalTables) . '</comment>');
        }

        if ($manifest->secretLikeColumns !== []) {
            // Předběžná informace baliče — rozhoduje kontrola načtené databáze.
            $output->writeln('  <comment>Look like secrets and are not redacted (according to the packer): '
                . implode(', ', TableColumns::qualified($manifest->secretLikeColumns)) . '</comment>');
        }

        if ($dryRun) {
            $output->writeln('<comment>Dry run — the package is valid, nothing loaded.</comment>');
            return Command::SUCCESS;
        }

        try {
            $admin = $this->createDatabaseManager();
        } catch (\Throwable $e) {
            return $this->fail($output, 'Cannot connect to the database server as admin: ' . $e->getMessage());
        }

        $paths = $this->paths($config);
        $loader = new RawLoader($config, $registry, $paths, $admin, $this->createImporter($config->getDataSourceDir()), $this->fileOwnership());
        try {
            $result = $loader->load($package, static function (string $message) use ($output): void {
                $output->writeln($message);
            });
        } catch (RawLoadRefused $e) {
            ErrorLogger::warn('raw snapshot refused', ['source' => $manifest->source->code(), 'reason' => $e->getMessage()]);
            return $this->fail($output, $e->getMessage());
        } catch (RawLoadFailed $e) {
            ErrorLogger::error('raw snapshot load failed', [
                'source' => $manifest->source->code(), 'snapshot' => $e->snapshotId, 'reason' => $e->getMessage(),
            ]);
            $output->writeln("<error>Error: Loading snapshot {$e->snapshotId} failed: {$e->getMessage()}</error>");
            $output->writeln('The new database was removed; the previous active snapshot is unchanged.');
            return Command::FAILURE;
        }

        ErrorLogger::info('raw snapshot loaded', [
            'source' => $result->source->code(), 'snapshot' => $result->snapshotId, 'database' => $result->databaseName,
            'tables' => count($result->tableRows), 'rows' => $result->rowsTotal(), 'replaced' => $result->replacedSnapshotId,
            'redactedColumns' => $result->redaction->columns(), 'secretLikeColumns' => TableColumns::count($result->redaction->secretLike),
        ]);

        $output->writeln('');
        $output->writeln("<info>Snapshot {$result->snapshotId} of {$result->source} is active.</info>");
        $output->writeln('  Database:    ' . $result->databaseName);
        $output->writeln('  Tables:      ' . count($result->tableRows) . ', rows: ' . $result->rowsTotal() . ', size: ' . self::bytes($result->databaseBytes));
        $redaction = $result->redaction;
        $output->writeln('  Secrets:     ' . ($redaction->redacted === []
            ? 'no columns to redact'
            : "redacted {$redaction->columns()} columns in {$redaction->tables()} tables ({$redaction->rows()} rows held a value)"));
        if ($result->replacedSnapshotId !== null) {
            $output->writeln("  Replaced:    snapshot {$result->replacedSnapshotId} (database dropped)");
        }
        if ($redaction->secretLike !== []) {
            $suspicious = TableColumns::qualified($redaction->secretLike);
            ErrorLogger::warn('raw snapshot has columns that look like secrets', [
                'source' => $result->source->code(), 'snapshot' => $result->snapshotId, 'columns' => $suspicious,
            ]);
            $output->writeln('<comment>Warning: ' . count($suspicious) . ' columns look like secrets and are not redacted: '
                . implode(', ', $suspicious) . '</comment>');
            $output->writeln('<comment>  If they hold secrets, add them to redactColumns of the profile and load a new snapshot.</comment>');
        }
        foreach ($result->warnings as $warning) {
            ErrorLogger::warn('raw snapshot cleanup failed', ['source' => $result->source->code(), 'warning' => $warning]);
            $output->writeln('<comment>Warning: ' . $warning . '</comment>');
        }

        $output->writeln('');
        if ($result->attState === AttState::None) {
            $output->writeln('The package carries no attachment list.');
        } else {
            $output->writeln("Attachments: {$result->attFiles} files, " . self::bytes($result->attBytes) . ' listed — not checked yet.');
            $output->writeln('  Synchronise them into: ' . $paths->attDir($result->source) . '/');
            $output->writeln("  Then run:              shpd-ds raw-att-check {$result->source}");
        }
        return Command::SUCCESS;
    }
}
