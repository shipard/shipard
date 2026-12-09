<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Api\JournalEventHandlerLoader;
use Shipard\Api\TableLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;
use Shipard\Module\Imports\Core\Areas\Records\RecordConverter;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\AttachmentCheckResult;
use Shipard\Module\Imports\Core\Raw\ByteSize;
use Shipard\Module\Imports\Core\Raw\Load\DumpImporter;
use Shipard\Module\Imports\Core\Raw\Load\LoadResult;
use Shipard\Module\Imports\Core\Raw\Package\ConfigFile;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\TableColumns;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\PairingResolver;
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
    private ?ConfigRuntime $resolvedRuntime = null;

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

    /** Nahrání dumpu do surové databáze (přepsatelné v testech). */
    protected function createImporter(string $dataSourceDir): DumpImporter
    {
        return new DumpImporter($dataSourceDir, $this->fileOwnership());
    }

    protected function fileOwnership(): FileOwnership
    {
        return new FileOwnership();
    }

    /**
     * Konektory zdroje dat z kompilované konfigurace (přepsatelné v testech).
     *
     * @throws \RuntimeException kompilovaná konfigurace chybí (zdroj dat bez `ds-upgrade`)
     */
    protected function connectors(DataSourceConfig $config): ImportConnectors
    {
        return ImportConnectors::fromConfig($this->runtime($config));
    }

    /**
     * Druhy přenosu zdroje dat z kompilované konfigurace (přepsatelné v testech).
     *
     * @throws \RuntimeException
     */
    protected function transports(DataSourceConfig $config): ImportTransports
    {
        return ImportTransports::fromConfig($this->runtime($config));
    }

    protected function pairingResolver(DataSourceConfig $config): PairingResolver
    {
        return new PairingResolver($this->connectors($config), $this->transports($config));
    }

    protected function runtime(DataSourceConfig $config): ConfigRuntime
    {
        return $this->resolvedRuntime ??= ConfigRuntime::load($config->getDataSourceDir(), $config->getDefaultLanguage());
    }

    /**
     * Konvertor oblastí převodu — produkční zapojení pro `import-convert`
     * i fázi `convert` úlohy Přestavět z rozhodnutí (přepsatelné v testech).
     */
    protected function createConverter(DataSourceConfig $config, DataSourceConnection $db): AreaConverter
    {
        $runtime = $this->runtime($config);
        $resolver = self::moduleRoots();
        $tables = TableLoader::load($config, $resolver, $config->getDefaultLanguage());

        return new AreaConverter(
            $db,
            DocumentLoader::load($config, $resolver),
            $runtime,
            $config,
            $tables,
            ConversionPlan::forDataSource($runtime, $config),
            $this->connectors($config),
            DocumentEventHandlerLoader::load($config, $resolver, $db->getDibiConnection(), $runtime),
        );
    }

    /**
     * Převod záznamů oblasti `records` — produkční zapojení pro
     * `import-convert --area=<oblast záznamů>` a fázi `records` úlohy
     * Přestavět z rozhodnutí (přepsatelné v testech). Aplikátor formátu dostává události
     * dokumentů **s účtováním**: doklad uložený V pořádku se zaúčtuje
     * a vznikne mu saldokonto, jako při uložení v aplikaci.
     */
    protected function createRecordConverter(DataSourceConfig $config, DataSourceConnection $db): RecordConverter
    {
        $runtime = $this->runtime($config);
        $resolver = self::moduleRoots();
        $tables = TableLoader::load($config, $resolver, $config->getDefaultLanguage());
        $dibi = $db->getDibiConnection();
        $formats = RecordFormats::fromConfig($runtime) ?? RecordFormats::empty();
        $context = new RecordFormatContext(
            $db,
            $runtime,
            $config,
            DocumentLoader::load($config, $resolver),
            $tables,
            DocumentEventHandlerLoader::load($config, $resolver, $dibi, $runtime, JournalEventHandlerLoader::load($config, $resolver, $dibi, $runtime)),
        );

        return new RecordConverter(
            $db,
            $runtime,
            $config,
            $tables,
            ConversionPlan::forDataSource($runtime, $config),
            $this->connectors($config),
            $this->createConverter($config, $db),
            // Formáty registrují moduly zdroje dat (`importRecordFormats`, D126).
            static fn (PlanArea $area): RecordFormat => $formats->create((string) $area->format, $context),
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

    /**
     * Souhrn právě načteného snímku — společný pro `raw-load` i `raw-fetch`:
     * záznam do logu, databáze, počty, vymazaná tajemství, nahrazený snímek
     * a varování (podezřelé sloupce, nepovedený úklid).
     */
    protected function writeLoadSummary(OutputInterface $output, LoadResult $result): void
    {
        ErrorLogger::info('raw snapshot loaded', [
            'source' => $result->source->code(), 'snapshot' => $result->snapshotId, 'database' => $result->databaseName,
            'tables' => count($result->tableRows), 'rows' => $result->rowsTotal(), 'replaced' => $result->replacedSnapshotId,
            'redactedColumns' => $result->redaction->columns(), 'secretLikeColumns' => TableColumns::count($result->redaction->secretLike),
        ]);

        $output->writeln('');
        $output->writeln("<info>Snapshot {$result->snapshotId} of {$result->source} is active.</info>");
        $output->writeln('  Database:    ' . $result->databaseName);
        $output->writeln('  Tables:      ' . count($result->tableRows) . ', rows: ' . $result->rowsTotal() . ', size: ' . self::bytes($result->databaseBytes));
        $redaction = $result->redaction;
        $output->writeln('  Secrets:     ' . ($redaction->redacted === []
            ? 'no columns to redact'
            : "redacted {$redaction->columns()} columns in {$redaction->tables()} tables ({$redaction->rows()} rows held a value)"));
        if ($result->configFiles > 0 || $result->configMissing !== []) {
            $output->writeln('  Config:      ' . self::configSummary($result->configFiles, $result->configMissing), OutputInterface::OUTPUT_RAW);
        }
        if ($result->replacedSnapshotId !== null) {
            $output->writeln("  Replaced:    snapshot {$result->replacedSnapshotId} (database dropped)");
        }
        if ($redaction->secretLike !== []) {
            $suspicious = TableColumns::qualified($redaction->secretLike);
            ErrorLogger::warn('raw snapshot has columns that look like secrets', [
                'source' => $result->source->code(), 'snapshot' => $result->snapshotId, 'columns' => $suspicious,
            ]);
            $output->writeln('<comment>Warning: ' . count($suspicious) . ' columns look like secrets and are not redacted: '
                . implode(', ', $suspicious) . '</comment>');
            $output->writeln('<comment>  If they hold secrets, add them to redactColumns of the profile and load a new snapshot.</comment>');
        }
        foreach ($result->warnings as $warning) {
            ErrorLogger::warn('raw snapshot cleanup failed', ['source' => $result->source->code(), 'warning' => $warning]);
            $output->writeln('<comment>Warning: ' . $warning . '</comment>');
        }
    }

    /**
     * Konfigurační soubory zdroje ve snímku (D74): kolik jich balík nese
     * a které profil chtěl, ale balík je nemá — po důvodech (na zdroji
     * není / zdroj neposkytuje / bez důvodu u staršího balíku). Cesty jdou
     * z cizího manifestu — volající je vypisuje bez formátování.
     *
     * @param list<array{path: string, reason: ?string}> $missing
     */
    protected static function configSummary(int $stored, array $missing): string
    {
        $text = $stored . ($stored === 1 ? ' file' : ' files') . ' of the source';
        $groups = ConfigFile::missingByReason($missing);
        foreach ([
            ConfigFile::REASON_ABSENT => 'not on the source',
            ConfigFile::REASON_NOT_PROVIDED => 'not provided by the source',
            'unknown' => 'missing',
        ] as $group => $label) {
            if ($groups[$group] !== []) {
                $text .= ', ' . count($groups[$group]) . " {$label}: " . implode(', ', $groups[$group]);
            }
        }
        return $text;
    }

    /**
     * Výsledek kontroly příloh proti seznamu snímku — společný pro
     * `raw-att-check` i `raw-fetch`: počty a první chybějící cesty.
     */
    protected function writeAttachmentCheck(OutputInterface $output, SourceCode $code, int $snapshotId, string $attDir, AttachmentCheckResult $result): void
    {
        $output->writeln("Attachments of snapshot {$snapshotId} of {$code} in {$attDir}/");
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
    }

    private static function shownOf(int $shown, int $total): string
    {
        return $shown < $total ? " (first {$shown} of {$total})" : '';
    }

    /**
     * Výsledky akce Převést po oblastech: věta, nálezy a rada ke konfliktu
     * zamčené oblasti.
     *
     * @param list<AreaConvertResult> $results
     */
    protected function writeConvertResults(OutputInterface $output, ?ConfigRuntime $runtime, array $results): void
    {
        foreach ($results as $result) {
            $output->writeln('  ' . ConvertTelling::result($runtime, $result, withFindings: false));
            foreach ($result->findings as $finding) {
                $output->writeln(sprintf('    <comment>%s</comment> %s', $finding->kind, ConvertTelling::findingLine($finding)));
            }
            $hint = ConvertTelling::lockedHint($runtime, $result);
            if ($hint !== null) {
                $output->writeln('    ' . $hint);
            }
        }
    }

    protected function fail(OutputInterface $output, string $message): int
    {
        $output->writeln('<error>Error: ' . $message . '</error>');
        return Command::FAILURE;
    }

    protected static function bytes(int $bytes): string
    {
        return ByteSize::format($bytes);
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
