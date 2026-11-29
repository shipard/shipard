<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Raw\RawDropper;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * `shpd-ds raw-drop <kód> [--yes] [--force]` — smaže surovou vrstvu zdroje
 * převodu (#185 D11, task U10): všechny jeho surové databáze i adresář
 * `raw/<kód>/` s přílohami. Snímky přejdou do stavu `dropped`, záznamy
 * evidence zůstávají jako historie. Zamčený zdroj jen s `--force`;
 * neinteraktivně bez `--yes` nic nemaže.
 */
class RawDropCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('raw-drop')
             ->setDescription('Drop the raw layer of an import source: its raw databases and the directory raw/<code>/ with attachments')
             ->addArgument('code', InputArgument::REQUIRED, 'Source code <kind>-<id> (see raw-list)')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation')
             ->addOption('force', null, InputOption::VALUE_NONE, 'Drop even a locked source');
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
        $this->configureLogging($config, 'cli: raw-drop');

        $registry = $this->registry($config);
        $paths = $this->paths($config);
        $source = $registry->findSource($code);
        if ($source === null) {
            return $this->fail($output, "Source {$code} not found — see shpd-ds raw-list");
        }
        $locked = (string) $source['state'] === SourceState::Locked->value;
        if ($locked && !(bool) $input->getOption('force')) {
            return $this->fail($output, "Source {$code} is locked — after the cut-over day its raw layer may be the only copy. Use --force to drop it anyway.");
        }

        try {
            $admin = $this->createDatabaseManager();
        } catch (\Throwable $e) {
            return $this->fail($output, 'Cannot connect to the database server as admin: ' . $e->getMessage());
        }
        $dropper = new RawDropper($config, $registry, $paths, $admin);

        try {
            $plan = $dropper->plan($source, $code);
        } catch (\Throwable $e) {
            return $this->fail($output, 'Cannot inspect the database server: ' . $e->getMessage());
        }
        $output->writeln("About to drop the raw layer of source <comment>{$code}</comment>" . ($locked ? ' (locked)' : '') . ':');
        $output->writeln('  Databases: ' . ($plan['databases'] === [] ? 'none' : implode(', ', $plan['databases'])));
        $output->writeln('  Directory: ' . $plan['directory'] . '/' . ($plan['directoryExists'] ? ' (with all synchronised attachments)' : ' (already gone)'));
        $output->writeln('');
        $output->writeln('Attachments already taken over into the data source keep their own data.');
        $output->writeln('Stop any scheduled synchronisation of attachments first — it would create the directory again.');

        if (!(bool) $input->getOption('yes')) {
            if (!$input->isInteractive()) {
                return $this->fail($output, 'Nothing dropped — pass --yes to confirm in a non-interactive run.');
            }
            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            if (!$helper->ask($input, $output, new ConfirmationQuestion('Proceed? [y/N]: ', false))) {
                $output->writeln('Aborted. Nothing dropped.');
                return Command::SUCCESS;
            }
        }

        // Stejný zámek jako načtení — mazání nesmí vběhnout do běžícího raw-load.
        $lock = null;
        if (is_dir($paths->sourceDir($code))) {
            $lock = new RawSourceLock(
                $paths->lockFile($code),
                FileOwnership::dataSourceReference($config->getDataSourceDir()),
                $this->fileOwnership(),
            );
            if (!$lock->tryAcquire()) {
                return $this->fail($output, "Source {$code} is being loaded or dropped by another process — try again when it finishes.");
            }
        }
        try {
            $result = $dropper->drop($source, $code);
        } catch (\Throwable $e) {
            ErrorLogger::error('raw layer drop failed', ['source' => $code->code(), 'reason' => $e->getMessage()]);
            return $this->fail($output, 'Dropping failed: ' . $e->getMessage() . ' — the command can be run again.');
        } finally {
            $lock?->release();
        }

        ErrorLogger::info('raw layer dropped', ['source' => $code->code(), 'databases' => $result['databases'], 'forced' => $locked]);
        $output->writeln("<info>Raw layer of source {$code} dropped.</info> The register keeps its history.");
        return Command::SUCCESS;
    }
}
