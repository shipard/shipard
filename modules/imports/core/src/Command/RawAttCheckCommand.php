<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Imports\Core\Raw\AttachmentCheck;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\Package\PackageException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds raw-att-check <kód> [--json] [--show=<N>]` — úplnost příloh
 * aktivního snímku proti jeho seznamu (#185 D28, task U8). Výsledek uloží
 * do evidence snímku. Jen čte soubory, smí běžet souběžně se synchronizací
 * příloh — výsledek pak platí k okamžiku kontroly.
 *
 * Exit 0 = kompletní, 1 = nálezy, 2 = bez aktivního snímku nebo bez seznamu.
 */
class RawAttCheckCommand extends RawCommand
{
    public const EXIT_NOTHING_TO_CHECK = 2;

    protected function configure(): void
    {
        $this->setName('raw-att-check')
             ->setDescription('Check that the attachments of the active raw snapshot are complete against its list (exit 0 complete, 1 findings, 2 nothing to check)')
             ->addArgument('code', InputArgument::REQUIRED, 'Source code <kind>-<id> (see raw-list)')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON')
             ->addOption('show', null, InputOption::VALUE_REQUIRED, 'How many paths of each kind to print', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->dataSource($output);
        if ($config === null) {
            return Command::FAILURE;
        }
        $code = $this->sourceCode((string) $input->getArgument('code'), $output);
        if ($code === null) {
            return self::EXIT_NOTHING_TO_CHECK;
        }
        $show = (string) $input->getOption('show');
        if (preg_match('/^[0-9]{1,6}$/', $show) !== 1) {
            return $this->fail($output, '--show expects a whole number');
        }
        $this->configureLogging($config, 'cli: raw-att-check');

        $registry = $this->registry($config);
        $paths = $this->paths($config);
        $source = $registry->findSource($code);
        $snapshot = $source === null ? null : $registry->activeSnapshot((int) $source['id']);
        if ($snapshot === null) {
            $output->writeln("<error>Error: Source {$code} has no active snapshot — nothing to check (see shpd-ds raw-list)</error>");
            return self::EXIT_NOTHING_TO_CHECK;
        }
        $snapshotId = (int) $snapshot['id'];
        $listFile = $paths->listFile($code, $snapshotId);
        if ((string) $snapshot['att_state'] === AttState::None->value || !is_file($listFile)) {
            $output->writeln("<error>Error: Snapshot {$snapshotId} of {$code} has no attachment list — nothing to check</error>");
            return self::EXIT_NOTHING_TO_CHECK;
        }

        try {
            $result = AttachmentCheck::run($listFile, $paths->attDir($code), (int) $show);
        } catch (PackageException $e) {
            return $this->fail($output, 'The attachment list cannot be read: ' . $e->getMessage());
        }
        $registry->setAttachmentCheck($snapshotId, $result->state(), $result->missing, $result->sizeMismatch);
        ErrorLogger::info('raw attachments checked', [
            'source' => $code->code(), 'snapshot' => $snapshotId, 'state' => $result->state()->value,
            'listed' => $result->listed, 'missing' => $result->missing, 'sizeMismatch' => $result->sizeMismatch, 'extra' => $result->extra,
        ]);

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode([
                'source' => $code->code(),
                'snapshot' => $snapshotId,
                'state' => $result->state()->value,
                'attDir' => $paths->attDir($code),
                'listed' => $result->listed,
                'missing' => $result->missing,
                'sizeMismatch' => $result->sizeMismatch,
                'extra' => $result->extra,
                'missingPaths' => $result->missingPaths,
                'sizeMismatchPaths' => $result->sizeMismatchPaths,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
            return $result->isComplete() ? Command::SUCCESS : Command::FAILURE;
        }

        $output->writeln("Attachments of snapshot {$snapshotId} of {$code} in {$paths->attDir($code)}/");
        $output->writeln('  Listed:        ' . $result->listed);
        $output->writeln('  Missing:       ' . $result->missing);
        $output->writeln('  Size mismatch: ' . $result->sizeMismatch);
        $output->writeln('  Extra files:   ' . $result->extra . ' (not an error)');

        if ($result->missingPaths !== []) {
            $output->writeln('');
            $output->writeln('Missing' . self::shownOf(count($result->missingPaths), $result->missing) . ':');
            foreach ($result->missingPaths as $path) {
                $output->writeln('  ' . $path, OutputInterface::OUTPUT_RAW);
            }
        }
        if ($result->sizeMismatchPaths !== []) {
            $output->writeln('');
            $output->writeln('Size mismatch' . self::shownOf(count($result->sizeMismatchPaths), $result->sizeMismatch) . ':');
            foreach ($result->sizeMismatchPaths as $entry) {
                $output->writeln("  {$entry['path']} (listed {$entry['expected']} B, found {$entry['actual']} B)", OutputInterface::OUTPUT_RAW);
            }
        }

        $output->writeln('');
        if ($result->isComplete()) {
            $output->writeln('<info>Attachments are complete.</info>');
            return Command::SUCCESS;
        }
        $output->writeln('<comment>Attachments are incomplete — run the synchronisation again and repeat the check.</comment>');
        return Command::FAILURE;
    }

    private static function shownOf(int $shown, int $total): string
    {
        return $shown < $total ? " (first {$shown} of {$total})" : '';
    }
}
