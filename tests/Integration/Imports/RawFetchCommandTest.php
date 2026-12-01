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
use Shipard\Module\Imports\Core\Command\RawFetchCommand;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\Load\DumpImporter;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\FetchContext;
use Shipard\Module\Imports\Core\Transport\FetchedPackage;
use Shipard\Module\Imports\Core\Transport\ImportSourceSettings;
use Shipard\Module\Imports\Core\Transport\ImportTransport;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\Ssh\SshGatewayTransport;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;
use Shipard\Module\Imports\Core\Transport\TransportCheck;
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
class RawFetchCommandTest extends RawLayerTestCase
{
    private const GATEWAY = __DIR__ . '/../../../scripts/raw-pack/shpd-raw-export.py';
    private const CLIENT = 'shpd-test';
    private const ALIAS = 'test-remote';

    private DataSourceConfig $sandbox;
    private SourceCode $code;
    private string $work;
    private string $gatewayConfig;
    private string $spool;
    private string $sourceAtt;
    private string $wrapper;
    private SshIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['rsync', 'rrsync', 'python3', 'gzip'] as $tool) {
            if (!self::hasTool([$tool])) {
                $this->markTestSkipped("Automatický přenos potřebuje nástroj {$tool}.");
            }
        }
        if (!self::hasTool(['mariadb-dump', 'mysqldump'])) {
            $this->markTestSkipped('Chybí nástroj na dump (mariadb-dump / mysqldump).');
        }
        $root = dirname(__DIR__, 3);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));

        // Zdroj dat testu: kopie konfigurace, vlastní `raw/` a `tmp/`.
        $this->sandbox = $this->sandboxConfig();
        $this->paths = new RawPaths($this->dsPath);
        $this->code = $this->newSource();

        // Cesty jdou do `rsync -e` a do registru brány — skutečná cesta bez symlinků.
        $this->work = (string) realpath($this->dsPath) . '/gw';
        mkdir($this->work, 0700);
        $this->gatewayConfig = $this->work . '/etc';
        $this->spool = $this->work . '/spool';
        $this->sourceAtt = $this->work . '/source-att';
        mkdir($this->sourceAtt . '/2026/01', 0755, true);
        file_put_contents($this->sourceAtt . '/2026/01/invoice.pdf', str_repeat('x', 1500));
        file_put_contents($this->sourceAtt . '/2026/01/scan s mezerou.jpg', str_repeat('y', 300));
        file_put_contents($this->sourceAtt . '/note.txt', 'note');

        $this->gateway('init', '--user=' . self::currentUser(), '--spool-dir=' . $this->spool);
        $this->registerSource(true);
        $this->gateway('allow', $this->code->code(), self::CLIENT);

        // Obal místo `ssh`: přeskočí volby až po `--`, zahodí alias a pustí
        // bránu jako sshd — požadavek v SSH_ORIGINAL_COMMAND, klient
        // z „řádku authorized_keys“.
        $this->wrapper = $this->work . '/ssh-wrapper';
        file_put_contents(
            $this->wrapper,
            "#!/bin/sh\n"
            . 'while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do shift; done' . "\n"
            . "shift\nshift\n"
            . 'SSH_ORIGINAL_COMMAND="$*" exec python3 -I ' . escapeshellarg((string) realpath(self::GATEWAY))
            . ' serve --client=' . self::CLIENT . ' --config-dir=' . escapeshellarg($this->gatewayConfig) . "\n",
        );
        chmod($this->wrapper, 0755);

        $this->identity = new SshIdentity($this->work . '/ssh');
        mkdir($this->identity->dir(), 0700);
        foreach ([$this->identity->keyFile(), $this->identity->configFile(), $this->identity->knownHostsFile()] as $file) {
            file_put_contents($file, '');
        }

        $this->pair();
    }

    protected function onTearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
        parent::onTearDown();
    }

    // ── Příprava ───────────────────────────────────────────────────────────

    private static function currentUser(): string
    {
        return (string) (posix_getpwuid(posix_geteuid())['name'] ?? '');
    }

    /** Správní příkaz brány nad dočasným registrem. */
    private function gateway(string ...$argv): string
    {
        $stdin = null;
        if ($argv[0] === 'source' && $argv[1] === 'set') {
            // Heslo k databázi čte brána ze stdin.
            $stdin = $this->work . '/password';
            file_put_contents($stdin, $this->sourceDatabase()->password() . "\n");
            chmod($stdin, 0600);
        }
        $command = array_merge(['python3', '-I', (string) realpath(self::GATEWAY)], $argv, ['--config-dir=' . $this->gatewayConfig]);
        $process = proc_open($command, [0 => ['file', $stdin ?? '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);
        if ($stdin !== null) {
            unlink($stdin);
        }
        $this->assertSame(0, $exit, implode(' ', $argv) . ': ' . $stderr);
        return $stdout;
    }

    private function registerSource(bool $synthetic): void
    {
        $source = $this->sourceDatabase();
        $this->gateway(...array_merge(
            ['source', 'set', $this->code->code(), '--engine=mysql', '--database=' . $source->name, '--db-user=' . $source->user,
                '--attachments-dir=' . $this->sourceAtt, '--name=Synthetic shop'],
            $synthetic ? ['--synthetic'] : [],
        ));
    }

    private function pair(): void
    {
        $code = $this->code;
        MainConfigFile::patch(
            $this->dsPath,
            static fn (array $main): array => ImportSourceSettings::withPairing($main, $code, SshGatewayTransport::TYPE, ['remote' => self::ALIAS]),
        );
        $this->sandbox = new DataSourceConfig($this->dsPath);
    }

    private function transport(): SshGatewayTransport
    {
        return new SshGatewayTransport($this->identity, [$this->wrapper]);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function runFetch(array $options = [], ?ImportTransport $transport = null, ?DumpImporter $importer = null, ?\Throwable $loaderFailure = null): array
    {
        $command = new class ($this->sandbox, $this->db, $this->admin, $transport ?? $this->transport(), $importer, $loaderFailure) extends RawFetchCommand {
            public function __construct(
                DataSourceConfig $config,
                DataSourceConnection $db,
                DatabaseManager $admin,
                private readonly ImportTransport $testTransport,
                private readonly ?DumpImporter $testImporter,
                private readonly ?\Throwable $testLoaderFailure,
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

    // ── Co zůstalo ─────────────────────────────────────────────────────────

    /** @return list<string> balíky zdroje ve spoolu brány */
    private function remotePackages(): array
    {
        $dir = $this->spool . '/' . $this->code->code();
        if (!is_dir($dir)) {
            return [];
        }
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..', '.lock']));
    }

    private function assertNoLocalPackage(): void
    {
        $this->assertDirectoryDoesNotExist($this->dsPath . '/tmp/raw-fetch', 'stažený balík na serveru nezůstává');
    }

    /** @return list<string> soubory příloh surové vrstvy, relativně */
    private function localAttachments(): array
    {
        $dir = $this->paths->attDir($this->code);
        $files = [];
        if (is_dir($dir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $files[] = substr($file->getPathname(), strlen($dir) + 1);
            }
        }
        sort($files);
        return $files;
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
        $this->assertStringContainsString("Gateway on 'test-remote': version 1.0.0, this server is its client 'shpd-test'", $display);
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
        $this->assertStringContainsString("Gateway on 'test-remote': version 1.0.0", $display);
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

            public function fetchPackage(FetchContext $context, string $targetDir, callable $progress): FetchedPackage
            {
                $this->attempt('package');
                return $this->inner->fetchPackage($context, $targetDir, $progress);
            }

            public function cleanupPackage(FetchContext $context, FetchedPackage $package): void
            {
                $this->inner->cleanupPackage($context, $package);
            }

            public function syncAttachments(FetchContext $context, string $attDir, callable $progress): void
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
