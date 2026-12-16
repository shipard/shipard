<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Command;

use Shipard\Api\DocumentLoader;
use Shipard\Api\TableLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Hosting\Legacy\Import\ImportGateway;
use Shipard\Module\Hosting\Legacy\Import\ImportPlan;
use Shipard\Module\Hosting\Legacy\Import\LegacyImport;
use Shipard\Module\Hosting\Legacy\LegacyKeys;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds hosting-legacy-import <soubor> [--dry-run] [--json]` — import
 * starých zdrojů dat (#191 D22; `docs/hosting.md` §5.3c → Import). Logika
 * je v {@see LegacyImport}, příkaz čte soubor a vypisuje.
 *
 * Výpis nese jen `sourceId`, sloupce a nálezy — jména a e-maily správců ze
 * souboru nevypisuje. Exit 0 = bez chyby, 1 = chyba (nic se nezapsalo).
 */
class HostingLegacyImportCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('hosting-legacy-import')
             ->setDescription('Import legacy data sources (old Shipard) into the hosting registry')
             ->addArgument('file', InputArgument::REQUIRED, 'Import file (format ' . LegacyImport::FORMAT . ')')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate and print the plan, write nothing')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Print the result as JSON');
    }

    protected function getDataSourceDir(): string
    {
        return (string) getcwd();
    }

    protected function buildResolver(): ModulePathResolver
    {
        try {
            $sc = new ServerConfig();
            $sc->load();
            return ModulePathResolver::fromServerConfig($sc, dirname(__DIR__, 5) . '/modules');
        } catch (\Throwable) {
            return new ModulePathResolver([dirname(__DIR__, 5) . '/modules']);
        }
    }

    /**
     * Import, gateway tabulky a spojení — testy podstrčí vlastní.
     *
     * @return array{LegacyImport, TableGateway, \Dibi\Connection}|string služby, nebo chyba
     */
    protected function services(): array|string
    {
        $dsDir = $this->getDataSourceDir();
        if ($this->dsConfig === null && !file_exists($dsDir . '/config/main.json')) {
            return 'Not a Shipard data source directory';
        }
        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $connection = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        if (!in_array(LegacyKeys::TABLE, $connection->getAllTableNames(), true)) {
            return 'hosting.legacy is not active — table ' . LegacyKeys::TABLE . ' does not exist (enable the addon and run ds-upgrade).';
        }

        $language = $dsConfig->getDefaultLanguage();
        $config = ConfigRuntime::load($dsDir, $language);
        $resolver = $this->buildResolver();
        $tables = TableLoader::load($dsConfig, $resolver, $language);
        $definition = $tables[LegacyKeys::TABLE] ?? null;
        if ($definition === null) {
            return 'Table definition ' . LegacyKeys::TABLE . ' not found.';
        }
        $db = $connection->getDibiConnection();
        $gateway = new ImportGateway(
            LegacyKeys::TABLE,
            $db,
            DocumentLoader::load($dsConfig, $resolver),
            $definition->childTables,
            $config,
            $dsConfig,
            null,
            $definition->docStates,
            $definition,
        );

        return [LegacyImport::fromDb($connection, LegacySystems::fromConfig($config)), $gateway, $db];
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool) $input->getOption('json');
        $dryRun = (bool) $input->getOption('dry-run');

        $file = (string) $input->getArgument('file');
        $raw = is_file($file) ? @file_get_contents($file) : false;
        if ($raw === false) {
            return $this->fail($output, $json, "Cannot read file {$file}.");
        }
        try {
            $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->fail($output, $json, 'The file is not valid JSON: ' . $e->getMessage());
        }

        $services = $this->services();
        if (is_string($services)) {
            return $this->fail($output, $json, $services);
        }
        [$import, $gateway, $db] = $services;

        $plan = $import->plan($payload);
        $written = false;
        if (!$plan->hasErrors() && !$dryRun) {
            $plan = $import->apply($plan, $gateway, $db);
            $written = !$plan->hasErrors();
        }

        $this->report($output, $plan, $dryRun, $written, $json);
        return $plan->hasErrors() ? Command::FAILURE : Command::SUCCESS;
    }

    private function report(OutputInterface $output, ImportPlan $plan, bool $dryRun, bool $written, bool $json): void
    {
        $data = $plan->toArray($dryRun, $written);
        if ($json) {
            $output->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return;
        }

        $output->writeln(sprintf('System: %s%s', $data['system'], $dryRun ? ' (dry run — nothing written)' : ''));
        $counts = $data['counts'];
        $output->writeln(sprintf(
            'Created: %d, updated: %d, unchanged: %d, in trash skipped: %d, missing in file: %d',
            $counts['created'], $counts['updated'], $counts['unchanged'], $counts['trashSkipped'], $counts['missing'],
        ));
        $this->list($output, 'Created', $data['created']);
        $this->list($output, 'Updated', array_map(
            static fn (array $u): string => $u['sourceId'] . ' (' . implode(', ', $u['columns']) . ')',
            $data['updated'],
        ));
        $this->list($output, 'In trash, skipped', $data['trashSkipped']);
        $this->list($output, 'Missing in file', $data['missing']);
        foreach ($data['warnings'] as $w) {
            $output->writeln("<comment>Warning {$w['path']}: {$w['message']}</comment>");
        }
        foreach ($data['errors'] as $e) {
            $output->writeln("<error>{$e['path']}: {$e['message']}</error>");
        }
        if ($data['errors'] !== []) {
            $output->writeln('<error>Nothing was written.</error>');
        }
    }

    /** @param list<string> $values */
    private function list(OutputInterface $output, string $label, array $values): void
    {
        if ($values !== []) {
            $output->writeln("{$label}: " . implode(', ', $values));
        }
    }

    private function fail(OutputInterface $output, bool $json, string $message): int
    {
        if ($json) {
            $output->writeln((string) json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $output->writeln("<error>Error: {$message}</error>");
        }
        return Command::FAILURE;
    }
}
