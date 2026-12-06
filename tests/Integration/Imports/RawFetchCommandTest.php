<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Process\CapturedProcess;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Command\RawFetchCommand;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\TransportOffer;
use Shipard\Module\Imports\Core\Connector\TransportOffering;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\Load\DumpImporter;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\CallbackFetchProgress;
use Shipard\Module\Imports\Core\Transport\FetchContext;
use Shipard\Module\Imports\Core\Transport\FetchedPackage;
use Shipard\Module\Imports\Core\Transport\FetchProgress;
use Shipard\Module\Imports\Core\Transport\ImportSourceSettings;
use Shipard\Module\Imports\Core\Transport\ImportTransport;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\Ssh\SshGatewayTransport;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;
use Shipard\Module\Imports\Core\Transport\TransportCheck;
use Shipard\Module\Imports\Core\Transport\TransportFailed;
use Shipard\Module\Test\ImportConnector\GatewaySourceConnector;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * `shpd-ds raw-fetch` celou cestou bez sshd (#185 D49, task U7, U11):
 * přenos `sshGateway` pouští místo `ssh` obal, který zahodí volby a alias
 * a spustí **skutečnou bránu** `scripts/raw-pack/shpd-raw-export.py` se
 * `SSH_ORIGINAL_COMMAND` — tak, jak ji pouští sshd. Brána má dočasný
 * registr se syntetickou zdrojovou databází a skutečný balič; stažení jde
 * přes `rsync` a `rrsync`.
 *
 * Zdroj dat je kopie konfigurace v dočasném adresáři testu (stejná
 * databáze) — `main.json`, `raw/` i `tmp/` skutečného zdroje dat zůstávají
 * nedotčené.
 */
class RawFetchCommandTest extends RawGatewayTestCase
{
    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function runFetch(
        array $options = [],
        ?ImportTransport $transport = null,
        ?DumpImporter $importer = null,
        ?\Throwable $loaderFailure = null,
        ?ImportConnector $connector = null,
        ?ImportConnector $offering = null,
    ): array {
        $refresher = new MapRefresher(
            $this->db,
            // Čtení surové vrstvy potřebuje přístup k databázi — ten má jen skutečný zdroj dat.
            $this->dsConfig,
            new ImportConnectors([TestSystemConnector::KIND => $connector ?? new GatewaySourceConnector()]),
            new TargetTables($this->db, $this->tables),
            ConversionPlan::forDataSource(null, $this->dsConfig),
        );
        $command = new class ($this->sandbox, $this->db, $this->admin, $transport ?? $this->transport(), $importer, $loaderFailure, $refresher, $offering ?? new TestSystemConnector()) extends RawFetchCommand {
            public function __construct(
                DataSourceConfig $config,
                DataSourceConnection $db,
                DatabaseManager $admin,
                private readonly ImportTransport $testTransport,
                private readonly ?DumpImporter $testImporter,
                private readonly ?\Throwable $testLoaderFailure,
                private readonly MapRefresher $testRefresher,
                private readonly ImportConnector $testOffering,
            ) {
                parent::__construct($config, $db, $admin);
            }

            protected function connectors(DataSourceConfig $config): ImportConnectors
            {
                return new ImportConnectors([TestSystemConnector::KIND => $this->testOffering]);
            }

            protected function createMapRefresher(DataSourceConfig $config): MapRefresher
            {
                return $this->testRefresher;
            }

            protected function transports(DataSourceConfig $config): ImportTransports
            {
                return new ImportTransports([SshGatewayTransport::TYPE => $this->testTransport]);
            }

            protected function createImporter(string $dataSourceDir): DumpImporter
            {
                if ($this->testLoaderFailure !== null) {
                    throw $this->testLoaderFailure;
                }
                return $this->testImporter ?? parent::createImporter($dataSourceDir);
            }

            protected function configureLogging(DataSourceConfig $config, string $context): void
            {
            }
        };
        return $this->runCommand($command, ['code' => $this->code->code()] + $options);
    }

    // ── Testy ──────────────────────────────────────────────────────────────

    public function testFetchLoadsTheSnapshotAndDownloadsAttachments(): void
    {
        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);

        // Kroky v závazném pořadí (D28): balík → načtení → přílohy → kontrola.
        $positions = array_map(static fn (string $needle): int|false => strpos($display, $needle), [
            "Checking the transport 'sshGateway'",
            "Asking the gateway on 'test-remote' to pack source {$this->code}",
            'Downloading package ',
            'Loading the dump (3 tables)',
            "of {$this->code} is active",
            "Downloading attachments of source {$this->code}",
            'Checking the attachments against the list',
            'Attachments are complete.',
        ]);
        $this->assertNotContains(false, $positions, $display);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, $display);
        $this->assertStringContainsString("Gateway on 'test-remote': version " . SshGatewayTransport::SHIPPED_GATEWAY . ", this server is its client 'shpd-test'", $display);
        $this->assertStringContainsString('Steps: check ', $display);
        $this->assertMatchesRegularExpression('/package [0-9.]+ s, load [0-9.]+ s, attachments [0-9.]+ s, attachmentsCheck [0-9.]+ s/', $display);

        // Snímek je načtený jako z `raw-load`: tabulky podle profilu konektoru.
        $snapshot = $this->activeSnapshot($this->code);
        $this->assertSame(3, (int) $snapshot['tables_count']);
        $this->assertSame(
            ['bank_accounts' => 3, 'items' => 3, 'legacy_notes' => 2],
            json_decode((string) $snapshot['table_rows'], true),
        );
        $this->assertSame('Synthetic shop', $this->sourceRow($this->code)['name']);
        $this->assertSame(3, $this->admin->countRows($this->rawDatabase((int) $snapshot['id']), 'items'));

        // Přílohy jsou stažené a kontrola proti seznamu je v evidenci.
        $this->assertSame(['2026/01/invoice.pdf', '2026/01/scan s mezerou.jpg', 'note.txt'], $this->localAttachments());
        $this->assertSame(str_repeat('x', 1500), file_get_contents($this->paths->attDir($this->code) . '/2026/01/invoice.pdf'));
        $this->assertSame('complete', $snapshot['att_state']);
        $this->assertSame(3, (int) $snapshot['att_files']);
        $this->assertSame(0, (int) $snapshot['att_missing']);
        $this->assertNotNull($snapshot['att_checked_at']);

        // Balík nezůstal ani tady, ani na zdroji.
        $this->assertNoLocalPackage();
        $this->assertSame([], $this->remotePackages());
    }

    /** Konektor, který bráně nabízí daný profil baliče — jinak jako {@see GatewaySourceConnector}. */
    private function connectorWithProfile(string $profile): ImportConnector
    {
        return new class ($profile) implements ImportConnector, TransportOffering {
            public function __construct(private readonly string $profile)
            {
            }

            public function transports(): array
            {
                return [new TransportOffer(SshGatewayTransport::TYPE, ['profile' => $this->profile])];
            }

            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return (new GatewaySourceConnector())->maps();
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return (new GatewaySourceConnector())->sourceValues($mapId, $raw, $period);
            }
        };
    }

    /**
     * Brána je bezpečnostní hranice (D74): o tom, co smí ze zdroje ven,
     * rozhoduje její registr — ne profil, který posílá klient.
     */
    public function testConfigFileTheRegistryDoesNotAllowNeverLeavesTheSource(): void
    {
        $root = $this->work . '/source-root';
        mkdir($root . '/config', 0755, true);
        file_put_contents($root . '/config/appOptions.core.json', '{"firstFiscalYearMonth": 1}');
        file_put_contents($root . '/config/config.json', '{"dbPassword": "TOP-SECRET-MARK"}');
        // Registr povoluje jen první soubor, profil klienta chce oba.
        $this->registerSource(true, $root, ['config/appOptions.core.json']);
        $profile = $this->work . '/profile-config.json';
        file_put_contents($profile, json_encode([
            'name' => 'test-config',
            'excludeTables' => ['cache_data'],
            'excludeTablePatterns' => ['%\\_log'],
            'configFiles' => ['config/appOptions.core.json', 'config/config.json'],
        ], JSON_THROW_ON_ERROR));

        [$exit, $display] = $this->runFetch(offering: $this->connectorWithProfile($profile));
        $this->assertSame(0, $exit, $display);
        // Kontrola spojení to řekne předem, načtení pak uvede důvod.
        $this->assertStringContainsString(
            "will not provide these config files of the profile: config/config.json — they will be recorded as missing",
            $display,
        );
        $this->assertStringContainsString('1 file of the source, 1 not provided by the source: config/config.json', $display);

        $snapshot = $this->activeSnapshot($this->code);
        $manifestJson = (string) $snapshot['manifest'];
        $manifest = json_decode($manifestJson, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['config/appOptions.core.json', 'config/config.json'], array_column($manifest['configFiles'], 'path'));
        $this->assertArrayNotHasKey('missing', $manifest['configFiles'][0]);
        $this->assertSame(
            ['path' => 'config/config.json', 'missing' => true, 'reason' => 'notProvided'],
            $manifest['configFiles'][1],
        );

        $snapshotId = (int) $snapshot['id'];
        $this->assertSame(
            '{"firstFiscalYearMonth": 1}',
            file_get_contents($this->paths->configFile($this->code, $snapshotId, 'config/appOptions.core.json')),
        );
        $this->assertFileDoesNotExist($this->paths->configFile($this->code, $snapshotId, 'config/config.json'));

        // Obsah nepovoleného souboru není ve výstupu, v evidenci ani nikde
        // ve zdroji dat (surová vrstva, stažený balík, spool brány).
        $this->assertStringNotContainsString('TOP-SECRET-MARK', $display . $manifestJson);
        $holders = [];
        foreach ([$this->dsPath . '/raw', $this->dsPath . '/tmp', $this->spool] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), 'TOP-SECRET-MARK')) {
                    $holders[] = $file->getPathname();
                }
            }
        }
        $this->assertSame([], $holders);
        $this->assertSame([], $this->remotePackages());
    }

    public function testSecondFetchReplacesTheSnapshot(): void
    {
        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);
        $firstId = (int) $this->activeSnapshot($this->code)['id'];

        // Zdroj mezitím žije dál.
        $this->sourceDatabase()->connection()->query("INSERT INTO [items] ([id], [name]) VALUES (50, 'New item')");
        file_put_contents($this->sourceAtt . '/2026/01/new.pdf', 'new');

        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString("Replaced:    snapshot {$firstId} (database dropped)", $display);

        $second = $this->activeSnapshot($this->code);
        $this->assertGreaterThan($firstId, (int) $second['id']);
        $this->assertSame(SnapshotState::Dropped->value, $this->registry->snapshot($firstId)['state']);
        $this->assertFalse($this->admin->databaseExists($this->rawDatabase($firstId)));
        $this->assertSame(4, $this->admin->countRows($this->rawDatabase((int) $second['id']), 'items'));
        $this->assertSame('complete', $second['att_state']);
        $this->assertSame(4, (int) $second['att_files']);
        $this->assertContains('2026/01/new.pdf', $this->localAttachments());
        $this->assertNoLocalPackage();
        $this->assertSame([], $this->remotePackages());
    }

    public function testAttOnlyDownloadsAttachmentsOfTheActiveSnapshot(): void
    {
        // Bez snímku není co stahovat.
        [$exit, $display] = $this->runFetch(['--att' => true]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('has no active snapshot — --att only downloads the attachments', $display);
        $this->assertSame([], $this->remotePackages());

        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);
        $snapshotId = (int) $this->activeSnapshot($this->code)['id'];

        // Příloha se ztratila — evidence to po kontrole ví.
        unlink($this->paths->attDir($this->code) . '/note.txt');

        [$exit, $display] = $this->runFetch(['--att' => true]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringNotContainsString('to pack source', $display);
        $this->assertStringNotContainsString('Loading the dump', $display);
        $this->assertStringContainsString('Attachments are complete.', $display);
        $this->assertMatchesRegularExpression('/Steps: check [0-9.]+ s, attachments [0-9.]+ s, attachmentsCheck [0-9.]+ s/', $display);

        $snapshot = $this->activeSnapshot($this->code);
        $this->assertSame($snapshotId, (int) $snapshot['id'], 'nový snímek nevznikl');
        $this->assertSame('complete', $snapshot['att_state']);
        $this->assertFileExists($this->paths->attDir($this->code) . '/note.txt');
        $this->assertCount(1, $this->registry->snapshotsOf((int) $this->sourceRow($this->code)['id']));
    }

    public function testMissingAttachmentOnTheSourceMakesTheRunFail(): void
    {
        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);

        // Soubor ze seznamu snímku na zdroji zmizel i lokálně — stažení ho nevrátí.
        unlink($this->sourceAtt . '/note.txt');
        unlink($this->paths->attDir($this->code) . '/note.txt');

        [$exit, $display] = $this->runFetch(['--att' => true]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('Missing:       1', $display);
        $this->assertStringContainsString('  note.txt', $display);
        $this->assertStringContainsString('Attachments are incomplete', $display);
        $this->assertSame('incomplete', $this->activeSnapshot($this->code)['att_state']);
    }

    public function testDryRunChecksTheConnectionAndWritesNothing(): void
    {
        $mainBefore = file_get_contents($this->dsPath . '/config/main.json');

        [$exit, $display] = $this->runFetch(['--dry-run' => true]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString("Gateway on 'test-remote': version " . SshGatewayTransport::SHIPPED_GATEWAY, $display);
        $this->assertStringContainsString('Dry run — the pairing and the connection', $display);

        $this->assertNull($this->registry->findSource($this->code), 'zdroj převodu nevznikl');
        $this->assertDirectoryDoesNotExist($this->paths->root(), 'adresáře surové vrstvy nevznikly');
        $this->assertDirectoryDoesNotExist($this->dsPath . '/tmp');
        $this->assertSame([], $this->remotePackages(), 'na zdroji se nebalilo');
        $this->assertSame($mainBefore, file_get_contents($this->dsPath . '/config/main.json'));
    }

    public function testSourceThatIsNotAllowedIsRefusedAndNothingChanges(): void
    {
        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);
        $before = $this->activeSnapshot($this->code);

        $this->gateway('deny', $this->code->code(), self::CLIENT);

        foreach ([[], ['--att' => true], ['--dry-run' => true]] as $options) {
            [$exit, $display] = $this->runFetch($options);
            $this->assertSame(1, $exit, $display);
            $this->assertStringContainsString("source {$this->code} is not allowed on 'test-remote' for the client 'shpd-test'", $display);
            $this->assertStringContainsString("shpd-raw-export allow {$this->code} shpd-test", $display);
        }

        $after = $this->activeSnapshot($this->code);
        $this->assertSame((int) $before['id'], (int) $after['id']);
        $this->assertSame($before['att_checked_at'], $after['att_checked_at']);
        $this->assertCount(1, $this->registry->snapshotsOf((int) $this->sourceRow($this->code)['id']));
        $this->assertNoLocalPackage();
        $this->assertSame([], $this->remotePackages());
    }

    public function testUnpairedSourceAndBrokenPairingAreRefused(): void
    {
        $code = $this->code;
        MainConfigFile::patch($this->dsPath, static fn (array $main): array => ImportSourceSettings::withoutPairing($main, $code));
        $this->sandbox = new DataSourceConfig($this->dsPath);
        [$exit, $display] = $this->runFetch();
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("Source {$code} is not paired with a remote source", $display);

        // Ruční zásah do main.json: alias, který by v argv `ssh` byl volbou.
        MainConfigFile::patch($this->dsPath, static function (array $main) use ($code): array {
            $main['importSources'][$code->code()] = ['transport' => 'sshGateway', 'remote' => '-oProxyCommand=id'];
            return $main;
        });
        $this->sandbox = new DataSourceConfig($this->dsPath);
        [$exit, $display] = $this->runFetch();
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("The pairing of source {$code} cannot be used", $display);
        $this->assertStringContainsString("setting 'remote' must be a name from the ssh config", $display);

        $this->assertNull($this->registry->findSource($code));
        $this->assertSame([], $this->remotePackages());
    }

    public function testFetchOfANewSourceNextToAnOpenOneIsRefusedBeforeTheConnection(): void
    {
        // Jiný otevřený zdroj převodu (#185 D75): načtení by založilo druhý.
        $open = $this->newSource();
        $this->registry->createSource($open, null);

        foreach ([[], ['--dry-run' => true]] as $options) {
            [$exit, $display] = $this->runFetch($options);
            $this->assertSame(1, $exit, $display);
            $this->assertStringContainsString("already has an open import source {$open}", $display);
            $this->assertStringNotContainsString('Gateway on', $display, 'na zdrojový server se nesahalo');
        }
        $this->assertNull($this->registry->findSource($this->code));
        $this->assertDirectoryDoesNotExist($this->paths->root());
        $this->assertSame([], $this->remotePackages());

        // Po zamčení otevřeného zdroje načtení proběhne.
        $this->lockSource($open);
        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);
        $this->assertNotNull($this->activeSnapshot($this->code));
    }

    public function testRealDataOfTheSourceIsRefusedInAFreeDataSourceBeforePacking(): void
    {
        // Zdroj bez příznaku syntetických dat = reálná data (D22).
        $this->registerSource(false);

        [$exit, $display] = $this->runFetch();
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('holds real data', $display);
        $this->assertStringNotContainsString('to pack source', $display);
        $this->assertSame([], $this->remotePackages());
        $this->assertNoLocalPackage();
        $source = $this->registry->findSource($this->code);
        $this->assertTrue($source === null || $this->registry->snapshotsOf((int) $source['id']) === []);
    }

    public function testLocalAndRemotePackageAreRemovedEvenWhenTheLoadFails(): void
    {
        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);
        $activeId = (int) $this->activeSnapshot($this->code)['id'];

        $failing = new class ($this->dsPath) extends DumpImporter {
            public bool $packagePresent = false;

            public function import(string $dumpPath, string $database, string $user, #[\SensitiveParameter] string $password, ?callable $onTable = null): void
            {
                // Balík je při načítání na místě, v privátním tmp/ a jen pro vlastníka.
                $this->packagePresent = is_file($dumpPath)
                    && str_contains($dumpPath, '/tmp/raw-fetch/')
                    && (fileperms($dumpPath) & 0077) === 0
                    && (fileperms(dirname($dumpPath)) & 0077) === 0;
                throw new \RuntimeException('simulated failure of the database client');
            }
        };

        [$exit, $display] = $this->runFetch([], null, $failing);
        $this->assertSame(1, $exit, $display);
        $this->assertTrue($failing->packagePresent);
        $this->assertStringContainsString('simulated failure of the database client', $display);
        $this->assertStringContainsString('the previous active snapshot is unchanged', $display);
        $this->assertStringContainsString('The downloaded package was removed from this server.', $display);

        // Dosavadní snímek platí dál, nový je `failed`, balík nezůstal nikde.
        $this->assertSame($activeId, (int) $this->activeSnapshot($this->code)['id']);
        $failed = $this->registry->snapshotsOf((int) $this->sourceRow($this->code)['id'], SnapshotState::Failed);
        $this->assertCount(1, $failed);
        $this->assertNoLocalPackage();
        $this->assertSame([], $this->remotePackages());
    }

    public function testUnexpectedErrorStillRemovesTheDownloadedPackage(): void
    {
        // Chyba, kterou načtení nezná (chyba v kódu, výpadek mimo načtení),
        // jde ven beze změny — balík s tajemstvím ale na disku nezůstane.
        try {
            $this->runFetch([], null, null, new \LogicException('unexpected failure before the load'));
            $this->fail('nečekaná chyba se nemá spolknout');
        } catch (\LogicException $e) {
            $this->assertSame('unexpected failure before the load', $e->getMessage());
        }
        $this->assertNoLocalPackage();
        $this->assertSame([], $this->remotePackages());

        // Zámek zdroje je po chybě volný — další běh projde.
        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);
    }

    public function testLeftoversOfAKilledRunAreRemovedByTheNextOne(): void
    {
        $stale = $this->dsPath . '/tmp/raw-fetch/' . $this->code->code() . '/20260101T000000Z-aaaaaa';
        mkdir($stale, 0700, true);
        file_put_contents($stale . '/database.sql.gz', 'leftover with secrets');

        [$exit, $display] = $this->runFetch();
        $this->assertSame(0, $exit, $display);
        $this->assertNoLocalPackage();
    }

    public function testSourceIsLockedForOtherProcessesDuringTheWholeRun(): void
    {
        // Přenos, který uprostřed běhu zkusí zámek zdroje vzít z jiného
        // procesu — tak, jak ho bere `raw-drop`, `raw-lock` i `raw-load`.
        $lockFile = $this->paths->lockFile($this->code);
        $probe = new class ($this->transport(), $lockFile, $this->dsPath . '/config/main.json') implements ImportTransport {
            /** @var array<string, ?int> krok → exit pokusu z jiného procesu (0 = zámek dostal, 3 = odmítnut) */
            public array $attempts = [];

            public function __construct(
                private readonly ImportTransport $inner,
                private readonly string $lockFile,
                private readonly string $reference,
            ) {
            }

            private function attempt(string $step): void
            {
                $script = 'require ' . var_export(dirname(__DIR__, 3) . '/tests/bootstrap.php', true) . ';'
                    . '$lock = new \\Shipard\\Module\\Imports\\Core\\Raw\\RawSourceLock($argv[1], $argv[2]);'
                    . 'exit($lock->tryAcquire() ? 0 : 3);';
                $this->attempts[$step] = CapturedProcess::run([PHP_BINARY, '-r', $script, '--', $this->lockFile, $this->reference], null, 30.0)['exitCode'];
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
                $this->attempt('check');
                return $this->inner->check($context);
            }

            public function fetchPackage(FetchContext $context, string $targetDir, FetchProgress $progress): FetchedPackage
            {
                $this->attempt('package');
                return $this->inner->fetchPackage($context, $targetDir, $progress);
            }

            public function cleanupPackage(FetchContext $context, FetchedPackage $package): void
            {
                $this->inner->cleanupPackage($context, $package);
            }

            public function syncAttachments(FetchContext $context, string $attDir, FetchProgress $progress): void
            {
                // Načtení zámek vzalo a uvolnilo uvnitř — vnější držitel ho drží dál.
                $this->attempt('attachments');
                $this->inner->syncAttachments($context, $attDir, $progress);
            }
        };

        [$exit, $display] = $this->runFetch([], $probe);
        $this->assertSame(0, $exit, $display);
        $this->assertSame(['check' => 3, 'package' => 3, 'attachments' => 3], $probe->attempts);

        // Po běhu je zámek volný.
        $probe->check(new FetchContext($this->code, ['remote' => self::ALIAS], ['profile' => TestSystemConnector::PACKER_PROFILE], $this->sandbox, $this->paths));
        $this->assertSame(0, $probe->attempts['check']);
    }

    public function testFetchFromTheConsoleIsRecordedAsAJobAndRefreshesTheMaps(): void
    {
        $sourceId = $this->registerInTheRegistry();

        // Přenos, který si v každém kroku přečte, co o běhu říká evidence.
        $jobs = $this->jobs();
        $probe = new class ($this->transport(), $jobs, $sourceId) implements ImportTransport {
            /** @var array<string, array{?string, string}> krok → fáze a efektivní stav úlohy */
            public array $seen = [];
            /** @var array<string, list<array{int, ?int}>> krok → hlášené bajty a celek */
            public array $bytes = ['package' => [], 'attachments' => []];

            public function __construct(
                private readonly ImportTransport $inner,
                private readonly JobLog $jobs,
                private readonly int $sourceId,
            ) {
            }

            private function look(string $step): void
            {
                $job = $this->jobs->lastOf($this->sourceId);
                $this->seen[$step] = [$job?->phase, $job === null ? '-' : $this->jobs->effectiveState($job)];
            }

            /** Průběh, který si cestou zapíše hlášené bajty. */
            private function recording(string $step, FetchProgress $progress): FetchProgress
            {
                return new CallbackFetchProgress(
                    $progress->message(...),
                    $progress->phase(...),
                    function (int $done, ?int $total) use ($step, $progress): void {
                        $this->bytes[$step][] = [$done, $total];
                        $progress->bytes($done, $total);
                    },
                );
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
                $this->look('check');
                return $this->inner->check($context);
            }

            public function fetchPackage(FetchContext $context, string $targetDir, FetchProgress $progress): FetchedPackage
            {
                $this->look('package');
                return $this->inner->fetchPackage($context, $targetDir, $this->recording('package', $progress));
            }

            public function cleanupPackage(FetchContext $context, FetchedPackage $package): void
            {
                $this->inner->cleanupPackage($context, $package);
            }

            public function syncAttachments(FetchContext $context, string $attDir, FetchProgress $progress): void
            {
                $this->look('attachments');
                $this->inner->syncAttachments($context, $attDir, $this->recording('attachments', $progress));
            }
        };

        [$exit, $display] = $this->runFetch([], $probe);
        $this->assertSame(0, $exit, $display);

        // `rsync --info=progress2` hlásí bajty: u balíku proti velikosti
        // z odpovědi brány, u příloh proti součtu ze seznamu snímku.
        foreach (['package', 'attachments'] as $step) {
            $this->assertNotSame([], $probe->bytes[$step], "průběh kroku {$step}");
            [$done, $total] = $probe->bytes[$step][array_key_last($probe->bytes[$step])];
            $this->assertGreaterThan(0, $done, $step);
            $this->assertNotNull($total, $step);
        }
        $this->assertSame(1804, $probe->bytes['attachments'][0][1], 'celek příloh = součet ze seznamu snímku');
        $this->assertSame(1804, $probe->bytes['attachments'][array_key_last($probe->bytes['attachments'])][0]);

        $this->assertSame([
            'check' => [Job::PHASE_CHECK, Job::STATE_RUNNING],
            'package' => [Job::PHASE_PACKAGE, Job::STATE_RUNNING],
            'attachments' => [Job::PHASE_ATTACHMENTS, Job::STATE_RUNNING],
        ], $probe->seen);

        $snapshot = $this->activeSnapshot($this->code);
        $job = $jobs->lastOf($sourceId);
        $this->assertNotNull($job);
        $this->assertSame(Job::KIND_FETCH, $job->kind);
        $this->assertSame(Job::MODE_SNAPSHOT, $job->mode);
        $this->assertSame(Job::ORIGIN_CLI, $job->origin);
        $this->assertSame(self::currentUser(), $job->osUser);
        $this->assertNull($job->user);
        $this->assertNotNull($job->takenAt);
        $this->assertSame(Job::STATE_DONE, $job->state);
        $this->assertNotNull($job->finishedAt);
        $this->assertSame((int) $snapshot['id'], $job->snapshot);
        $this->assertSame('complete', $job->attState);
        $this->assertNull($job->message);
        $this->assertNull($job->outputTail);
        $this->assertSame(Job::PHASE_MAPS, $job->phase, 'poslední fáze běhu');

        // Mapy jsou obnovené pro nový snímek — bez dalšího příkazu.
        $this->assertStringContainsString('Refreshing the maps of source ' . $this->code, $display);
        $this->assertStringContainsString('Maps refreshed: 1 (entries new 3, updated 0, missing in the snapshot 0).', $display);
        $this->assertMatchesRegularExpression('/attachmentsCheck [0-9.]+ s, maps [0-9.]+ s/', $display);
        $maps = (new MapStore($this->db))->mapsOf($sourceId);
        $this->assertCount(1, $maps);
        $this->assertSame(GatewaySourceConnector::MAP_BANK_ACCOUNTS, $maps[0]['map_id']);
        $this->assertGreaterThanOrEqual(strtotime((string) $snapshot['loaded_at']), strtotime((string) $maps[0]['refreshed_at']));
        $refreshedAt = $maps[0]['refreshed_at'];

        // Zámek zdroje je po běhu volný a další běh je další úloha.
        [$exit, $display] = $this->runFetch(['--att' => true]);
        $this->assertSame(0, $exit, $display);
        $second = $jobs->lastOf($sourceId);
        $this->assertGreaterThan($job->id, $second?->id);
        $this->assertSame(Job::MODE_ATTACHMENTS, $second->mode);
        $this->assertSame(Job::STATE_DONE, $second->state);
        $this->assertSame((int) $snapshot['id'], $second->snapshot);
        // „Jen přílohy“ mapy neobnovuje (D62).
        $this->assertStringNotContainsString('Maps refreshed', $display);
        $this->assertSame($refreshedAt, (new MapStore($this->db))->mapsOf($sourceId)[0]['refreshed_at']);
        $this->assertSame(Job::PHASE_ATTACHMENTS_CHECK, $second->phase);
    }

    public function testNoMapsRefreshLeavesTheMapsAlone(): void
    {
        $sourceId = $this->registerInTheRegistry();

        [$exit, $display] = $this->runFetch(['--no-maps-refresh' => true]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringNotContainsString('Maps refreshed', $display);
        $this->assertSame([], (new MapStore($this->db))->mapsOf($sourceId));
        $this->assertSame(Job::STATE_DONE, $this->jobs()->lastOf($sourceId)?->state);
    }

    public function testFailedRefreshOfMapsDoesNotFailTheFetch(): void
    {
        $sourceId = $this->registerInTheRegistry();

        [$exit, $display] = $this->runFetch([], null, null, null, new GatewaySourceConnector(failMaps: true));
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Warning: The maps could not be refreshed: The test connector cannot read the values of the map.', $display);
        $this->assertStringContainsString("Run shpd-ds import-maps-refresh {$this->code}.", $display);

        // Snímek platí a úloha je hotová — s varováním.
        $snapshot = $this->activeSnapshot($this->code);
        $job = $this->jobs()->lastOf($sourceId);
        $this->assertSame(Job::STATE_DONE, $job?->state);
        $this->assertSame((int) $snapshot['id'], $job->snapshot);
        $this->assertStringContainsString('The maps could not be refreshed', (string) $job->message);
    }

    public function testRefusedFetchClosesTheJobAsFailedWithTheOutput(): void
    {
        $sourceId = $this->registerInTheRegistry();
        $this->gateway('deny', $this->code->code(), self::CLIENT);

        [$exit, $display] = $this->runFetch();
        $this->assertSame(1, $exit, $display);

        $job = $this->jobs()->lastOf($sourceId);
        $this->assertSame(Job::STATE_FAILED, $job?->state);
        $this->assertNull($job->snapshot);
        $this->assertStringContainsString("The transport 'sshGateway' of source {$this->code} cannot run:", (string) $job->message);
        $this->assertStringContainsString("- source {$this->code} is not allowed on 'test-remote'", (string) $job->message);
        $this->assertStringContainsString('Error: The transport', (string) $job->outputTail);
        $this->assertSame(Job::PHASE_CHECK, $job->phase, 'fáze říká, kde běh skončil');
        $this->assertNull($this->registry->activeSnapshot($sourceId));

        // Kontrola nanečisto se neeviduje.
        [$exit] = $this->runFetch(['--dry-run' => true]);
        $this->assertSame(1, $exit);
        $this->assertCount(1, $this->jobs()->recentOf($sourceId));
    }

    public function testJobCreatedByTheApplicationIsTakenOverOnlyOnce(): void
    {
        $sourceId = $this->registerInTheRegistry();
        $jobs = $this->jobs();
        $started = $jobs->start(Job::KIND_FETCH, $sourceId, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 1);

        // Běh z konzole se s úlohou z aplikace nesrazí — odmítne se.
        [$exit, $display] = $this->runFetch();
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("Source {$this->code} already has a running job ({$started->id})", $display);
        $this->assertNull($this->registry->activeSnapshot($sourceId));

        // Jiný režim, než s jakým úloha vznikla, ji nepřevezme.
        [$exit, $display] = $this->runFetch(['--job' => (string) $started->id, '--att' => true]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("Cannot take over job {$started->id}:", $display);
        $this->assertNull($jobs->get($started->id)?->takenAt);

        [$exit, $display] = $this->runFetch(['--job' => (string) $started->id]);
        $this->assertSame(0, $exit, $display);
        $done = $jobs->get($started->id);
        $this->assertSame(Job::STATE_DONE, $done?->state);
        $this->assertSame(Job::ORIGIN_APP, $done->origin);
        $this->assertSame(1, $done->user);
        $this->assertNull($done->osUser);
        $this->assertNotNull($done->takenAt);
        $snapshotId = (int) $this->activeSnapshot($this->code)['id'];
        $this->assertSame($snapshotId, $done->snapshot);

        // Podruhé už převzít nejde a nic se nestahuje.
        [$exit, $display] = $this->runFetch(['--job' => (string) $started->id]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("Cannot take over job {$started->id}: Job {$started->id} is not running", $display);
        $this->assertSame($snapshotId, (int) $this->activeSnapshot($this->code)['id']);
        $this->assertCount(1, $jobs->recentOf($sourceId));

        foreach ([['--job' => 'abc'], ['--job' => '0'], ['--job' => (string) $started->id, '--dry-run' => true]] as $options) {
            [$exit, $display] = $this->runFetch($options);
            $this->assertSame(1, $exit, $display);
            $this->assertStringContainsString('--job', $display);
        }
    }

    public function testFailedDownloadOfAttachmentsFailsTheJobButKeepsTheNewSnapshot(): void
    {
        $sourceId = $this->registerInTheRegistry();
        $failing = new class ($this->transport()) implements ImportTransport {
            public function __construct(private readonly ImportTransport $inner)
            {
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
                return $this->inner->fetchPackage($context, $targetDir, $progress);
            }

            public function cleanupPackage(FetchContext $context, FetchedPackage $package): void
            {
                $this->inner->cleanupPackage($context, $package);
            }

            public function syncAttachments(FetchContext $context, string $attDir, FetchProgress $progress): void
            {
                throw new TransportFailed('the connection to the source was lost');
            }
        };

        [$exit, $display] = $this->runFetch([], $failing);
        $this->assertSame(1, $exit, $display);

        $snapshot = $this->activeSnapshot($this->code);
        $job = $this->jobs()->lastOf($sourceId);
        $this->assertSame(Job::STATE_FAILED, $job?->state);
        $this->assertSame((int) $snapshot['id'], $job->snapshot, 'nový snímek už platí');
        $this->assertSame('incomplete', $job->attState);
        $this->assertSame('The connection to the source was lost', $job->message);
        $this->assertNotNull($job->outputTail);
    }

    public function testRunOfAnotherProcessOnTheSameSourceRefusesTheFetch(): void
    {
        $this->paths->ensure($this->code);
        $held = fopen($this->paths->lockFile($this->code), 'c');
        $this->assertNotFalse($held);
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        try {
            [$exit, $display] = $this->runFetch();
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('is being loaded, fetched or dropped by another process', $display);
        $this->assertSame([], $this->remotePackages());
        $this->assertNull($this->registry->findSource($this->code));
    }
}
