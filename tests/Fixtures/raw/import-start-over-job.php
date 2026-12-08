<?php

declare(strict_types=1);

/**
 * Spouštěč úlohy na pozadí pro integrační test `StartOverJobTest` (#196
 * D146): místo `shpd-ds` pustí **skutečný příkaz `import-start-over`** jako
 * samostatný odpojený proces — s falešným resetem a upgradem, protože
 * skutečný reset by smazal sdílený zdroj dat testů. Zahození rozhodnutí
 * je skutečné.
 *
 *     php import-start-over-job.php <params.json> import-start-over <kód> --job=<id> --no-ansi
 *
 * `params.json`: `dsPath` (dočasný zdroj dat testu v režimu převodu),
 * `realDsPath` (skutečný zdroj dat — přístup k databázi), `marker` (soubor,
 * do kterého falešný reset zapíše, co by smazal).
 */

require __DIR__ . '/../../bootstrap.php';

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Module\Imports\Core\Areas\ConversionDiscard;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Command\ImportStartOverCommand;
use Shipard\Tests\Fixtures\Module\Imports\Core\RecordingResetConnection;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\OutputInterface;

$params = json_decode((string) file_get_contents((string) ($argv[1] ?? '')), true, 16, JSON_THROW_ON_ERROR);
$root = dirname(__DIR__, 3);
ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));

// Záznamy logu do dočasného adresáře testu, ne do logu serveru.
ini_set('error_log', $params['dsPath'] . '/php-error.log');
ErrorLogger::setLogPath($params['dsPath'] . '/shipard.log');

$sandbox = new DataSourceConfig($params['dsPath']);
$real = new DataSourceConfig($params['realDsPath']);
$db = new DataSourceConnection($real);

$marker = (string) $params['marker'];
$resetDb = RecordingResetConnection::create(
    ['docs_core_heads', 'base_persons_persons'],
    null,
    static function (string $sql) use ($marker): void {
        file_put_contents($marker, $sql . "\n", FILE_APPEND);
    },
);

$command = new class ($sandbox, $db, $resetDb, $real) extends ImportStartOverCommand {
    public function __construct(
        DataSourceConfig $config,
        DataSourceConnection $db,
        private readonly RecordingResetConnection $resetDb,
        private readonly DataSourceConfig $real,
    ) {
        parent::__construct($config, $db);
    }

    protected function createDiscard(DataSourceConfig $config): ConversionDiscard
    {
        // Plán převodu zná jen skutečný zdroj dat — dočasný adresář testu kompilát nemá.
        return new ConversionDiscard($this->connection($config), ConversionPlan::forDataSource(null, $this->real));
    }

    protected function createReset(DataSourceConfig $config): DataSourceReset
    {
        return new DataSourceReset($this->resetDb, [], $config->getDataSourceDir());
    }

    protected function runUpgrade(OutputInterface $output): int
    {
        $output->writeln('Upgrade complete (test double).');
        return Command::SUCCESS;
    }

    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($dsDir, $dsDir . '/run');
    }

    protected function configureLogging(DataSourceConfig $config, string $context): void
    {
    }
};

$application = new Application('import-start-over-job');
$application->add($command);
exit($application->run(new ArgvInput(array_merge([$argv[0]], array_slice($argv, 2)))));
