<?php

declare(strict_types=1);

/**
 * Spouštěč úlohy na pozadí pro integrační test `FetchJobTest` (#185 D58):
 * místo `shpd-ds` pustí **skutečný příkaz `raw-fetch`** jako samostatný
 * odpojený proces — s tím, co holé `shpd-ds` v testu mít nemůže: konektor
 * z fixtur a přenos `sshGateway` s obalem místo `ssh`.
 *
 *     php raw-fetch-job.php <params.json> raw-fetch <kód> --job=<id> [--att] --no-ansi
 *
 * `params.json`: `dsPath` (dočasný zdroj dat testu), `realDsPath` (skutečný
 * zdroj dat — přístup k databázi), `identityDir`, `wrapper` a nepovinně
 * `hangAt` + `pidFile` (proces se v daném kroku zastaví, aby ho test mohl
 * zabít).
 */

require __DIR__ . '/../../bootstrap.php';

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Command\RawFetchCommand;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Transport\FetchContext;
use Shipard\Module\Imports\Core\Transport\FetchedPackage;
use Shipard\Module\Imports\Core\Transport\FetchProgress;
use Shipard\Module\Imports\Core\Transport\ImportTransport;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\Ssh\SshGatewayTransport;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;
use Shipard\Module\Imports\Core\Transport\TransportCheck;
use Shipard\Module\Test\ImportConnector\GatewaySourceConnector;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;

$params = json_decode((string) file_get_contents((string) ($argv[1] ?? '')), true, 16, JSON_THROW_ON_ERROR);
$root = dirname(__DIR__, 3);
ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));

// Záznamy logu do dočasného adresáře testu, ne do logu serveru.
ini_set('error_log', $params['dsPath'] . '/php-error.log');
ErrorLogger::setLogPath($params['dsPath'] . '/shipard.log');

$sandbox = new DataSourceConfig($params['dsPath']);
$real = new DataSourceConfig($params['realDsPath']);
$db = new DataSourceConnection($real);
$serverConfig = new ServerConfig();
$serverConfig->load();

$transport = new SshGatewayTransport(new SshIdentity($params['identityDir']), [$params['wrapper']]);
if (isset($params['hangAt'])) {
    // Proces se v daném kroku zastaví a čeká, až ho test zabije.
    $transport = new class ($transport, (string) $params['hangAt'], (string) $params['pidFile']) implements ImportTransport {
        public function __construct(
            private readonly ImportTransport $inner,
            private readonly string $hangAt,
            private readonly string $pidFile,
        ) {
        }

        private function hang(string $step): void
        {
            if ($step === $this->hangAt) {
                file_put_contents($this->pidFile, (string) getmypid());
                sleep(600);
            }
        }

        public function checkOffer(array $params): array
        {
            return $this->inner->checkOffer($params);
        }

        public function checkSettings(array $settings): array
        {
            return $this->inner->checkSettings($settings);
        }

        public function check(FetchContext $context): TransportCheck
        {
            return $this->inner->check($context);
        }

        public function fetchPackage(FetchContext $context, string $targetDir, FetchProgress $progress): FetchedPackage
        {
            $this->hang('package');
            return $this->inner->fetchPackage($context, $targetDir, $progress);
        }

        public function cleanupPackage(FetchContext $context, FetchedPackage $package): void
        {
            $this->inner->cleanupPackage($context, $package);
        }

        public function syncAttachments(FetchContext $context, string $attDir, FetchProgress $progress): void
        {
            $this->hang('attachments');
            $this->inner->syncAttachments($context, $attDir, $progress);
        }
    };
}

$refresher = new MapRefresher(
    $db,
    // Čtení surové vrstvy potřebuje přístup k databázi — ten má jen skutečný zdroj dat.
    $real,
    new ImportConnectors([TestSystemConnector::KIND => new GatewaySourceConnector()]),
    TargetTables::forDataSource($db, $real),
    ConversionPlan::forDataSource(null, $real),
);

$command = new class ($sandbox, $db, new DatabaseManager($serverConfig), $transport, $refresher) extends RawFetchCommand {
    public function __construct(
        DataSourceConfig $config,
        DataSourceConnection $db,
        DatabaseManager $admin,
        private readonly ImportTransport $testTransport,
        private readonly MapRefresher $testRefresher,
    ) {
        parent::__construct($config, $db, $admin);
    }

    protected function connectors(DataSourceConfig $config): ImportConnectors
    {
        return new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
    }

    protected function transports(DataSourceConfig $config): ImportTransports
    {
        return new ImportTransports([SshGatewayTransport::TYPE => $this->testTransport]);
    }

    protected function createMapRefresher(DataSourceConfig $config): MapRefresher
    {
        return $this->testRefresher;
    }

    protected function configureLogging(DataSourceConfig $config, string $context): void
    {
    }
};

$application = new Application('raw-fetch-job');
$application->add($command);
exit($application->run(new ArgvInput(array_merge([$argv[0]], array_slice($argv, 2)))));
