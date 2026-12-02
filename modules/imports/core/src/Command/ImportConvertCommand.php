<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Api\TableLoader;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds import-convert <kód> [--area=<id>] [--dry-run] [--json]` — akce
 * **Převést** z konzole (#185 D68, D72, task U5): srovná cílové tabulky
 * oblastí s rozhodnutími položek map. Bez `--area` převede všechny oblasti
 * ve způsobu „ze zdroje“ v odemčených krocích (Převést vše), s `--area`
 * jednu. `--dry-run` jen vypíše plán převodu a nic nezapíše.
 *
 * Exit 0 = hotovo bez nálezů, 1 = nález, vrácená nebo odmítnutá oblast.
 */
class ImportConvertCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('import-convert')
             ->setDescription('Convert the areas of an import source: bring the target tables in line with the decisions of the map entries')
             ->addArgument('code', InputArgument::REQUIRED, 'Import source code (<kind>-<id>)')
             ->addOption('area', null, InputOption::VALUE_REQUIRED, 'Convert only this area of the conversion plan')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be written')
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
        $this->configureLogging($config, 'import-convert');

        $db = $this->connection($config);
        $source = $this->registry($config)->findSource($code);
        if ($source === null) {
            return $this->fail($output, "Import source {$code} is not registered in this data source");
        }
        if ((string) $source['state'] !== SourceState::Open->value) {
            return $this->fail($output, "Import source {$code} is locked — its conversion is closed");
        }
        if (JobLog::forDataSource($db, $config)->runningOf((int) $source['id']) !== null) {
            return $this->fail($output, "A job of the import source {$code} is running — wait until it ends");
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $areaId = $input->getOption('area');
        $runtime = $this->runtime($config);
        try {
            $converter = $this->createConverter($config, $db);
            $results = is_string($areaId) && $areaId !== ''
                ? [$converter->convert($source, $areaId, $dryRun)]
                : $converter->convertAll($source, $dryRun);
        } catch (AreaRuleException $e) {
            return $this->fail($output, AreaRuleTexts::of($runtime, $e->rule, (string) ($e->params['area'] ?? $areaId)));
        } catch (\LogicException $e) {
            return $this->fail($output, $e->getMessage());
        }

        $clean = true;
        foreach ($results as $result) {
            $clean = $clean && $result->isClean() && ($result->dryRun || $result->written);
        }

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(
                [
                    'source' => $code->code(),
                    'dryRun' => $dryRun,
                    'areas' => array_map(static fn (AreaConvertResult $result): array => $result->toArray(), $results),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            return $clean ? Command::SUCCESS : Command::FAILURE;
        }

        $output->writeln(sprintf('<info>%s</info>%s', $code->code(), $dryRun ? '  (dry run — nothing is written)' : ''));
        if ($results === []) {
            $output->writeln('  No area can be converted now.');
        }
        foreach ($results as $result) {
            $output->writeln('  ' . ConvertTelling::result($runtime, $result, withFindings: false));
            foreach ($result->findings as $finding) {
                $output->writeln(sprintf('    <comment>%s</comment> %s: %s', $finding->kind, $finding->sourceKey, $finding->message));
            }
            $hint = ConvertTelling::lockedHint($runtime, $result);
            if ($hint !== null) {
                $output->writeln('    ' . $hint);
            }
        }
        return $clean ? Command::SUCCESS : Command::FAILURE;
    }

    /** Produkční zapojení (přepsatelné v testech). */
    protected function createConverter(DataSourceConfig $config, DataSourceConnection $db): AreaConverter
    {
        $runtime = $this->runtime($config);
        $resolver = self::moduleRoots();
        $tables = TableLoader::load($config, $resolver, $config->getDefaultLanguage());
        $dibi = $db->getDibiConnection();

        return new AreaConverter(
            $db,
            DocumentLoader::load($config, $resolver),
            $runtime,
            $config,
            $tables,
            ConversionPlan::forDataSource($runtime, $config),
            $this->connectors($config),
            DocumentEventHandlerLoader::load($config, $resolver, $dibi, $runtime),
        );
    }

    private static function moduleRoots(): ModulePathResolver
    {
        $main = dirname(__DIR__, 4);
        try {
            $serverConfig = new ServerConfig();
            $serverConfig->load();
            return ModulePathResolver::fromServerConfig($serverConfig, $main);
        } catch (\Throwable) {
            return new ModulePathResolver([$main]);
        }
    }
}
