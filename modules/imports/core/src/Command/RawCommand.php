<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Společný základ příkazů `raw-*` (#185): zdroj dat z aktuálního adresáře,
 * evidence, cesty surové vrstvy a — jen kde je potřeba — admin spojení
 * k databázi. V testech se závislosti vkládají konstruktorem.
 */
abstract class RawCommand extends Command
{
    private ?DataSourceConfig $resolvedConfig = null;
    private ?DataSourceConnection $resolvedConnection = null;

    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
        private readonly ?DatabaseManager $databaseManager = null,
    ) {
        parent::__construct();
    }

    // ── Seamy pro testy ────────────────────────────────────────────────────

    protected function getDataSourceDir(): string
    {
        return (string) getcwd();
    }

    /** Admin spojení — zakládání a mazání surových databází a práv. */
    protected function createDatabaseManager(): DatabaseManager
    {
        if ($this->databaseManager !== null) {
            return $this->databaseManager;
        }
        $serverConfig = new ServerConfig();
        $serverConfig->load();
        return new DatabaseManager($serverConfig);
    }

    protected function fileOwnership(): FileOwnership
    {
        return new FileOwnership();
    }

    protected function configureLogging(DataSourceConfig $config, string $context): void
    {
        try {
            $cfg = new ServerConfig();
            $cfg->load();
            ErrorLogger::setLogLevel($cfg->getLogLevel());
            ErrorLogger::setLogPath($cfg->getLogFile());
        } catch (\Throwable) {
            // Bez server.json zůstává výchozí cesta logu.
        }
        ErrorLogger::setRequestContext($context);
        ErrorLogger::setDsId($config->getId());
    }

    // ── Společné ───────────────────────────────────────────────────────────

    /** Konfigurace zdroje dat, nebo null s chybou na výstupu. */
    protected function dataSource(OutputInterface $output): ?DataSourceConfig
    {
        if ($this->resolvedConfig !== null) {
            return $this->resolvedConfig;
        }
        if ($this->dsConfig !== null) {
            return $this->resolvedConfig = $this->dsConfig;
        }
        $dsDir = $this->getDataSourceDir();
        if (!file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Error: Not a Shipard data source directory</error>');
            return null;
        }
        return $this->resolvedConfig = new DataSourceConfig($dsDir);
    }

    protected function connection(DataSourceConfig $config): DataSourceConnection
    {
        return $this->resolvedConnection ??= $this->dsConnection ?? new DataSourceConnection($config);
    }

    protected function registry(DataSourceConfig $config): RawRegistry
    {
        return new RawRegistry($this->connection($config));
    }

    protected function paths(DataSourceConfig $config): RawPaths
    {
        return new RawPaths($config->getDataSourceDir(), $this->fileOwnership());
    }

    /** Kód zdroje z argumentu, nebo null s chybou na výstupu. */
    protected function sourceCode(string $argument, OutputInterface $output): ?SourceCode
    {
        try {
            return SourceCode::parse($argument);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>Error: ' . $e->getMessage() . '</error>');
            return null;
        }
    }

    protected function fail(OutputInterface $output, string $message): int
    {
        $output->writeln('<error>Error: ' . $message . '</error>');
        return Command::FAILURE;
    }

    protected static function bytes(int $bytes): string
    {
        $units = ['B', 'kB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }
        return $unit === 0 ? $bytes . ' B' : number_format($value, 1, '.', '') . ' ' . $units[$unit];
    }

    /** Hodnota data z databáze jako `Y-m-d H:i`. */
    protected static function dateTime(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i');
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        // Půlnoc vrací spojení jen jako datum.
        return strlen($value) === 10 ? $value . ' 00:00' : substr(str_replace('T', ' ', $value), 0, 16);
    }
}
