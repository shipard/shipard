<?php

declare(strict_types=1);

/**
 * Spouštěč úlohy na pozadí pro integrační test `RecordsJobTest` (#185 D113,
 * D118): místo `shpd-ds` pustí **skutečný příkaz `import-convert`** nad
 * oblastí záznamů jako samostatný odpojený proces — s konektorem testu
 * a plniči nad daty testu, jinak s produkčním zapojením aplikátoru.
 *
 *     php import-records-job.php <params.json> import-convert <kód> --area=<id> --job=<id> [--dry-run] --no-ansi
 *
 * `params.json`: `realDsPath` (zdroj dat testů), `logDir` (kam jde log
 * procesu), `units` a `itemKinds` (seed soubory plničů testu).
 */

require __DIR__ . '/../../bootstrap.php';

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Api\JournalEventHandlerLoader;
use Shipard\Api\TableLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;
use Shipard\Module\Imports\Core\Areas\Records\RecordConverter;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Imports\Core\Areas\Standard\ItemKindsFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\UnitsFill;
use Shipard\Module\Imports\Core\Command\ImportConvertCommand;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;

$params = json_decode((string) file_get_contents((string) ($argv[1] ?? '')), true, 16, JSON_THROW_ON_ERROR);
$root = dirname(__DIR__, 3);
ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));

// Záznamy logu do dočasného adresáře testu, ne do logu serveru.
ini_set('error_log', $params['logDir'] . '/php-error.log');
ErrorLogger::setLogPath($params['logDir'] . '/shipard.log');

$real = new DataSourceConfig($params['realDsPath']);
$db = new DataSourceConnection($real);
$resolver = new ModulePathResolver([$root . '/modules']);
$runtime = ConfigRuntime::load($params['realDsPath'], 'cs');
$tables = TableLoader::load($real, $resolver, 'cs');
$documents = DocumentLoader::load($real, $resolver);
$plan = ConversionPlan::fromConfig($runtime);
$connectors = new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
$fills = StandardFills::default()
    ->with(StandardFills::UNITS, new UnitsFill((string) $params['units']))
    ->with(StandardFills::ITEM_KINDS, new ItemKindsFill((string) $params['itemKinds']));

$areas = new AreaConverter($db, $documents, $runtime, $real, $tables, $plan, $connectors, null, $fills);
$dibi = $db->getDibiConnection();
$context = new RecordFormatContext(
    $db,
    $runtime,
    $real,
    $documents,
    $tables,
    DocumentEventHandlerLoader::load($real, $resolver, $dibi, $runtime, JournalEventHandlerLoader::load($real, $resolver, $dibi, $runtime)),
);
$records = new RecordConverter(
    $db,
    $runtime,
    $real,
    $tables,
    $plan,
    $connectors,
    $areas,
    static fn (PlanArea $area): RecordFormat => (RecordFormats::fromConfig($runtime) ?? RecordFormats::empty())->create((string) $area->format, $context),
);

$command = new class ($real, $db, $areas, $records) extends ImportConvertCommand {
    public function __construct(
        DataSourceConfig $config,
        DataSourceConnection $db,
        private readonly AreaConverter $testConverter,
        private readonly RecordConverter $testRecords,
    ) {
        parent::__construct($config, $db);
    }

    protected function createConverter(DataSourceConfig $config, DataSourceConnection $db): AreaConverter
    {
        return $this->testConverter;
    }

    protected function createRecordConverter(DataSourceConfig $config, DataSourceConnection $db): RecordConverter
    {
        return $this->testRecords;
    }

    protected function runtime(DataSourceConfig $config): ConfigRuntime
    {
        return ConfigRuntime::load($config->getDataSourceDir(), 'cs');
    }

    protected function configureLogging(DataSourceConfig $config, string $context): void
    {
    }
};

$application = new Application('import-records-job');
$application->add($command);
exit($application->run(new ArgvInput(array_merge([$argv[0]], array_slice($argv, 2)))));
