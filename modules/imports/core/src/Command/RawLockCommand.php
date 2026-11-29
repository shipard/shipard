<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\FileOwnership;
use Shipard\Core\Server\OsUser;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds raw-lock <kód>` — zamkne zdroj převodu po rozhodném dni
 * (#185 D20, task U9): další `raw-load` ho odmítne. Odemčení v této etapě
 * není. Po zamčení je potřeba zastavit naplánovanou synchronizaci příloh.
 */
class RawLockCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('raw-lock')
             ->setDescription('Lock an import source of the raw layer — it accepts no further snapshot (there is no unlock)')
             ->addArgument('code', InputArgument::REQUIRED, 'Source code <kind>-<id> (see raw-list)');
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
        $this->configureLogging($config, 'cli: raw-lock');

        $registry = $this->registry($config);
        $paths = $this->paths($config);
        $source = $registry->findSource($code);
        if ($source === null) {
            return $this->fail($output, "Source {$code} not found — see shpd-ds raw-list");
        }
        if ((string) $source['state'] === SourceState::Locked->value) {
            $output->writeln("Source {$code} is already locked. No changes made.");
            return Command::SUCCESS;
        }

        // Zamčení nesmí vběhnout doprostřed načítání téhož zdroje.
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
            $by = OsUser::current();
            if (!$registry->lockSource((int) $source['id'], $by)) {
                $output->writeln("Source {$code} is already locked. No changes made.");
                return Command::SUCCESS;
            }
        } finally {
            $lock?->release();
        }

        ErrorLogger::info('raw source locked', ['source' => $code->code(), 'by' => $by]);
        $output->writeln("<info>Source {$code} locked.</info> It accepts no further snapshot.");
        $output->writeln('Stop any scheduled synchronisation of its attachments.');
        return Command::SUCCESS;
    }
}
