<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\RawDatabaseNames;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Process\CapturedProcess;
use Shipard\Core\Process\SystemPath;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Command\RawLoadCommand;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawTestSourceDatabase;
use Shipard\Tests\Integration\IntegrationTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Společný základ integračních testů surové vrstvy (#185): zdroj dat třídy
 * `free` se zapnutým doplňkem, admin přístup k databázi ze `server.json`
 * a klient databáze. Každý test pracuje s vlastním zdrojem převodu
 * (`testSystem-it<náhodné>`) a po sobě uklízí surové databáze, dočasné
 * účty, evidenci i adresář `raw/<kód>/`. Všechna data jsou syntetická.
 */
abstract class RawLayerTestCase extends IntegrationTestCase
{
    protected ServerConfig $serverConfig;
    protected DatabaseManager $admin;
    protected RawRegistry $registry;
    protected RawPaths $paths;

    /** @var list<SourceCode> */
    private array $sourceCodes = [];
    private int $packageCounter = 0;
    private ?RawTestSourceDatabase $sourceDatabase = null;
    private string|false $previousErrorLog = false;

    /**
     * Evidence oblastí převodu před testem. Patří celému zdroji dat, ne
     * zdroji převodu — test začíná s prázdnou a po sobě vrátí původní.
     *
     * @var list<array<string, mixed>>|null
     */
    private ?array $areaRows = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[RawRegistry::SOURCES])) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk surové vrstvy (shpd-ds ds-module enable …).');
        }
        if (!$this->dsConfig->isFree()) {
            $this->markTestSkipped('Testy surové vrstvy zakládají a mažou databáze — jen nad zdrojem dat s třídou free.');
        }
        $this->serverConfig = new ServerConfig();
        try {
            $this->serverConfig->load();
        } catch (\RuntimeException) {
            $this->markTestSkipped('Surová vrstva potřebuje admin přístup k databázi ze server.json.');
        }
        if (!self::hasTool(['mariadb', 'mysql'])) {
            $this->markTestSkipped('Chybí klient databáze (mariadb / mysql).');
        }

        // Zdroj dat smí mít jen jeden otevřený zdroj převodu (#185 D75) —
        // vedle cizího by test vlastní nezaložil.
        $open = $this->db->fetchRow('SELECT [code] FROM %n WHERE [state] = %s ORDER BY [code] LIMIT 1', RawRegistry::SOURCES, SourceState::Open->value);
        if ($open !== null) {
            $this->markTestSkipped(
                "Zdroj dat má otevřený zdroj převodu {$open['code']} — testy surové vrstvy zakládají vlastní a víc otevřených být nesmí"
                . " (zamkni ho: shpd-ds raw-lock {$open['code']}, nebo smaž: shpd-ds raw-drop {$open['code']}).",
            );
        }

        $this->admin = new DatabaseManager($this->serverConfig);
        $this->registry = new RawRegistry($this->db);
        $this->paths = new RawPaths($this->realDsPath);

        if (isset($this->tables[AreaStore::TABLE])) {
            $this->areaRows = $this->db->fetchAll('SELECT * FROM %n ORDER BY [id]', AreaStore::TABLE);
            $this->db->deleteWhere(AreaStore::TABLE, '[id] > %i', 0);
        }

        // Záznamy logu příkazů do dočasného souboru, ne do logu serveru.
        $this->previousErrorLog = ini_set('error_log', $this->dsPath . '/php-error.log');
        ErrorLogger::setLogPath($this->dsPath . '/shipard.log');
    }

    protected function onTearDown(): void
    {
        if ($this->areaRows !== null) {
            $this->db->deleteWhere(AreaStore::TABLE, '[id] > %i', 0);
            foreach ($this->areaRows as $row) {
                $this->db->insertRow(AreaStore::TABLE, $row);
            }
        }
        $this->sourceDatabase?->drop();
        $this->sourceDatabase = null;
        foreach ($this->sourceCodes as $code) {
            $this->cleanSource($code);
        }
        @rmdir($this->paths->root());
        ErrorLogger::setLogPath(null);
        if ($this->previousErrorLog !== false) {
            ini_set('error_log', $this->previousErrorLog);
        }
        // PHPUnit drží instance testů do konce běhu — admin spojení by se
        // jinak sčítala až k limitu serveru (max_connections). Spojení Dibi
        // je v cyklu odkazů, uvolní ho až sběr cyklů.
        unset($this->admin, $this->registry);
        gc_collect_cycles();
    }

    /**
     * Konfigurace zdroje dat nad dočasným adresářem testu: kopie `main.json`,
     * stejná databáze. Příkazy, které zapisují `main.json` nebo soubory
     * zdroje dat (`raw-source`, `raw-fetch`), tak na skutečný zdroj dat
     * nesahají — jeho konfiguraci test nemění ani při pádu.
     */
    protected function sandboxConfig(): DataSourceConfig
    {
        $main = $this->dsPath . '/config/main.json';
        if (!is_file($main)) {
            mkdir(dirname($main), 0750, true);
            copy($this->realDsPath . '/config/main.json', $main);
            chmod($main, 0600);
        }
        return new DataSourceConfig($this->dsPath);
    }

    /** @return array<string, mixed> `main.json` dočasného adresáře testu */
    protected function sandboxMain(): array
    {
        return json_decode((string) file_get_contents($this->dsPath . '/config/main.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $names */
    protected static function hasTool(array $names): bool
    {
        foreach ($names as $name) {
            if (SystemPath::findTool($name) !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * Nový zdroj převodu jen pro tento test — po testu se uklidí. Druh
     * zdroje volí testy konektoru z dalšího kořene modulů.
     */
    protected function newSource(string $kind = 'testSystem'): SourceCode
    {
        $code = SourceCode::fromParts($kind, 'it' . bin2hex(random_bytes(5)));
        $this->sourceCodes[] = $code;
        return $code;
    }

    /** Syntetická zdrojová databáze (`tests/Fixtures/raw/source.sql`) — po testu se smaže. */
    protected function sourceDatabase(): RawTestSourceDatabase
    {
        return $this->sourceDatabase ??= RawTestSourceDatabase::create($this->serverConfig, $this->dsPath);
    }

    /** Balík vyrobený skutečným baličem ze syntetické zdrojové databáze. */
    protected function packReal(SourceCode $code, string $profile = RawTestSourceDatabase::PROFILE_FILE): string
    {
        if (!self::hasTool(['python3']) || !self::hasTool(['mariadb-dump', 'mysqldump'])) {
            $this->markTestSkipped('Chybí python3 nebo nástroj na dump.');
        }
        $out = $this->dsPath . '/real-pkg-' . (++$this->packageCounter);
        $result = CapturedProcess::run([
            'python3', __DIR__ . '/../../../scripts/raw-pack/raw-pack-mysql.py',
            '--defaults-file', $this->sourceDatabase()->optionFile(),
            '--database', $this->sourceDatabase()->name,
            '--source-kind', $code->kind, '--source-id', $code->id,
            '--profile', $profile,
            '--out', $out, '--synthetic',
        ], null, 60.0);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        return $out;
    }

    protected function writePackage(RawPackageBuilder $builder): string
    {
        return $builder->write($this->dsPath . '/pkg-' . (++$this->packageCounter));
    }

    protected function simplePackage(SourceCode $code): RawPackageBuilder
    {
        return RawPackageBuilder::simple($code->id);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    protected function runLoad(string $packageDir, array $options = []): array
    {
        return $this->runCommand(
            new class ($this->dsConfig, $this->db, $this->admin) extends RawLoadCommand {
                protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
                {
                }
            },
            ['package' => $packageDir] + $options,
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array{int, string}
     */
    protected function runCommand(Command $command, array $input): array
    {
        $tester = new CommandTester($command);
        $exit = $tester->execute($input);
        return [$exit, $tester->getDisplay()];
    }

    protected function rawDatabase(int $snapshotId): string
    {
        return RawDatabaseNames::nameFor($this->dsConfig->getDatabaseName(), $snapshotId);
    }

    protected function loaderUser(int $snapshotId): string
    {
        return RawDatabaseNames::loaderUser($this->dsConfig->getDatabaseUser(), $snapshotId);
    }

    /**
     * Zamkne zdroj převodu — teprve pak smí test založit další otevřený
     * (#185 D75).
     */
    protected function lockSource(SourceCode $code): void
    {
        $this->assertTrue($this->registry->lockSource((int) $this->sourceRow($code)['id'], 'tester'), "zamčení zdroje {$code}");
    }

    /**
     * Otevře zamčený zdroj zápisem do evidence. Víc otevřených zdrojů
     * dnes vzniknout nemůže (D75) — testy tak skládají stav z dřívějška,
     * se kterým přehledy (stavový řádek, převodní můstek, `raw-source
     * list`) dál počítají.
     */
    protected function reopenSource(SourceCode $code): void
    {
        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['state' => SourceState::Open->value, 'locked_at' => null, 'locked_by' => null],
            '[code] = %s',
            $code->code(),
        );
    }

    /** @return array<string, mixed>|null řádek evidence oblasti převodu */
    protected function area(string $areaId): ?array
    {
        return (new AreaStore($this->db))->row($areaId);
    }

    /** @return array<string, mixed> */
    protected function sourceRow(SourceCode $code): array
    {
        $row = $this->registry->findSource($code);
        $this->assertNotNull($row, "zdroj {$code} v evidenci");
        return $row;
    }

    /** @return array<string, mixed> */
    protected function activeSnapshot(SourceCode $code): array
    {
        $snapshot = $this->registry->activeSnapshot((int) $this->sourceRow($code)['id']);
        $this->assertNotNull($snapshot, "aktivní snímek zdroje {$code}");
        return $snapshot;
    }

    private function cleanSource(SourceCode $code): void
    {
        $source = $this->registry->findSource($code);
        if ($source !== null) {
            foreach ($this->registry->snapshotsOf((int) $source['id']) as $snapshot) {
                $id = (int) $snapshot['id'];
                $this->admin->dropDatabaseWithGrants($this->rawDatabase($id));
                $this->admin->dropUser($this->loaderUser($id));
            }
            // Mapy převodu zdroje a jejich položky (testy převodníku).
            if (isset($this->tables['imports_core_maps'])) {
                $this->db->execute(
                    'DELETE FROM [imports_core_map_entries] WHERE [map] IN (SELECT [id] FROM [imports_core_maps] WHERE [source] = %i)',
                    (int) $source['id'],
                );
                $this->db->deleteWhere('imports_core_maps', '[source] = %i', (int) $source['id']);
            }
            // Výsledky převodu po záznamech (testy oblasti záznamů).
            if (isset($this->tables[RecordStore::TABLE])) {
                $this->db->deleteWhere(RecordStore::TABLE, '[source] = %i', (int) $source['id']);
            }
            // Úlohy převodu zdroje (běhy `raw-fetch`).
            if (isset($this->tables[JobLog::TABLE])) {
                $this->db->deleteWhere(JobLog::TABLE, '[source] = %i', (int) $source['id']);
            }
            $this->db->deleteWhere(RawRegistry::SNAPSHOTS, '[source] = %i', (int) $source['id']);
            $this->db->deleteWhere(RawRegistry::SOURCES, '[id] = %i', (int) $source['id']);
        }
        $this->paths->removeSource($code);
    }
}
