<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\MapRefreshResult;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds import-maps-refresh <kód> [--map=<id>] [--json]` — obnova map
 * zdroje převodu (#185 task U5): z aktivního snímku a konektoru založí mapy
 * a položky, přepočítá statistiku v převáděném období a návrhy položek bez
 * rozhodnutí. Rozhodnutí člověka nemění. Běží synchronně.
 */
class ImportMapsRefreshCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('import-maps-refresh')
             ->setDescription('Refresh the maps of an import source from its active snapshot: entries, usage statistics and proposals')
             ->addArgument('code', InputArgument::REQUIRED, 'Import source code (<kind>-<id>)')
             ->addOption('map', null, InputOption::VALUE_REQUIRED, 'Refresh only this map of the connector')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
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
        $this->configureLogging($config, 'import-maps-refresh');

        $map = $input->getOption('map');
        try {
            $result = $this->createRefresher($config, $this->connection($config))
                ->refresh($code, is_string($map) && $map !== '' ? $map : null);
        } catch (RawSnapshotUnavailable | ConnectorMissing | \InvalidArgumentException | \LogicException $e) {
            return $this->fail($output, $e->getMessage());
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(
                $result->toArray(),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            return Command::SUCCESS;
        }

        $data = $result->toArray();
        $output->writeln(sprintf(
            '<info>%s</info>  snapshot %d, period %s – %s',
            $data['source'],
            $data['snapshot'],
            $data['period']['from'] ?? 'whole history',
            $data['period']['to'],
        ));
        foreach ($result->maps as $mapResult) {
            $output->writeln($this->mapLine($mapResult));
            foreach (['byState' => 'state', 'byAction' => 'action'] as $key => $label) {
                $parts = [];
                foreach ($mapResult->toArray()[$key] as $value => $count) {
                    $parts[] = $value . ' ' . $count;
                }
                $output->writeln('    ' . $label . ': ' . ($parts === [] ? '–' : implode(', ', $parts)));
            }
        }
        // Mapy pro oblast mimo plán zdroje dat (D125) a schválená „stejný kód“
        // vrácená k rozhodnutí (#195 D153) — konzole mluví anglicky.
        foreach ([...$result->skippedLines(null), ...$result->revertedLines(null)] as $line) {
            $output->writeln('  ' . $line, OutputInterface::OUTPUT_RAW);
        }
        if ($result->areaModeProposals !== null) {
            $output->writeln(sprintf('  area modes proposed by the source: %d', $result->areaModeProposals));
        }
        $output->writeln(sprintf('Done in %.2f s.', $data['seconds']));

        return Command::SUCCESS;
    }

    /** Produkční zapojení (přepsatelné v testech). */
    protected function createRefresher(DataSourceConfig $config, DataSourceConnection $db): MapRefresher
    {
        $runtime = ConfigRuntime::load($config->getDataSourceDir(), $config->getDefaultLanguage());
        return MapRefresher::forDataSource($db, $config, $runtime);
    }

    private function mapLine(MapRefreshResult $map): string
    {
        return sprintf(
            '  <comment>%s</comment> → %s [%s]: %d entries (new %d, updated %d, vanished %d)',
            $map->mapId,
            $map->targetTable,
            $map->policy,
            $map->total(),
            $map->created,
            $map->updated,
            $map->vanished,
        );
    }
}
