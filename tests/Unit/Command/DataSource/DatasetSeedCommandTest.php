<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use Dibi\Connection;
use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DatasetSeedCommand;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModulePolicy;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Module\Core\Attachments\AttachmentService;
use Shipard\Module\Core\Exchange\Dataset\DatasetManifest;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetWriter;
use Shipard\Module\Core\Exchange\Dataset\SectionSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Dataset\SeedReport;
use Shipard\Module\Test\DatasetSection\ThingsSection;
use Shipard\Tests\Unit\Module\Core\Exchange\Dataset\DatasetPreflightTest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDatasetSeedCommand extends DatasetSeedCommand
{
    public int $resetRuns = 0;
    public int $upgradeRuns = 0;
    public int $upgradeResult = Command::SUCCESS;
    public bool $settingsTable = true;
    public int $settingsApplied = -1;
    public int $settingsToReport = 3;
    public int $resetResult = Command::SUCCESS;
    public ?bool $lastMerge = null;
    public string $serverMode = 'development';
    /** Server nabízí serverové AI připojení (klíč dev-ai-key) — jen souhrn (#126 D9). */
    public bool $serverAi = false;
    /** @var list<array{string, string, ?string}> volání markFree: adresář, původ, účel z titulku */
    public array $marked = [];
    public ?string $markError = null;
    /** @var list<array{string, array{name: string, hash: string}|null}> volání markDataset (D59) */
    public array $datasets = [];
    public ?string $datasetError = null;
    /** @var list<string> pořadí kroků upgrade / settings / reset / markFree */
    public array $order = [];
    /** @var list<SectionSeeder> */
    public array $seeders = [];

    /** Kolikrát si příkaz řekl o zámek zdroje dat (U20) — na vývojovém serveru nikdy. */
    public int $lockRequests = 0;
    /** Zavolá se těsně před vznikem zámku — změna `main.json`, kterou příkaz smí vidět až pod ním. */
    public ?\Closure $beforeLock = null;
    /** Držel příkaz zámek, když běžel reset / seed? */
    public ?bool $lockedDuringReset = null;
    public ?bool $lockedDuringSeed = null;

    public function __construct(
        ?DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        private readonly string $dsDir,
    ) {
        parent::__construct($dsConfig, $dsConnection);
    }

    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        $this->lockRequests++;
        if ($this->beforeLock !== null) {
            ($this->beforeLock)();
        }
        return DataSourceUpgradeLock::forDataSource($dsDir, $this->runDir());
    }

    protected function lockTimeoutSeconds(): int
    {
        return 0;
    }

    public function runDir(): string
    {
        return dirname($this->dsDir) . '/run';
    }

    /** Zámek zdroje dat drží někdo jiný než nový popisovač — tedy tento proces. */
    public function lockIsHeld(): bool
    {
        $files = glob($this->runDir() . '/' . DataSourceUpgradeLock::FILE_PREFIX . '*.lock') ?: [];
        if ($files === []) {
            return false;
        }
        $handle = fopen($files[0], 'c');
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return !$free;
    }

    protected function getDataSourceDir(): string
    {
        return $this->dsDir;
    }

    /** Kořeny modulů testu; výchozí prázdný strom = žádné sekce modulů ani doplňky. */
    public ?ModulePathResolver $resolver = null;
    /** @var list<array{string, bool}> volání enableAddon: id, noUpgrade */
    public array $enabled = [];
    public int $enableResult = Command::SUCCESS;
    /** Konfigurace zdroje dat po zapnutí doplňku (reloadConfig). */
    public ?DataSourceConfig $reloaded = null;
    public ?DataSourceConfig $contextConfig = null;

    protected function buildResolver(): ModulePathResolver
    {
        return $this->resolver ?? new ModulePathResolver([]);
    }

    protected function getModulePolicy(): ModulePolicy
    {
        return ModulePolicy::none();
    }

    protected function enableAddon(string $id, bool $noUpgrade, OutputInterface $output): int
    {
        $this->enabled[] = [$id, $noUpgrade];
        $this->order[] = 'enable';
        return $this->enableResult;
    }

    protected function reloadConfig(string $dsDir): DataSourceConfig
    {
        $this->order[] = 'reload';
        return $this->reloaded ?? throw new \LogicException('test nenastavil konfiguraci po zapnutí doplňku');
    }

    protected function hasSettingsTable(DataSourceConnection $dsConnection): bool
    {
        return $this->settingsTable;
    }

    protected function runUpgrade(OutputInterface $output): int
    {
        $this->upgradeRuns++;
        $this->order[] = 'upgrade';
        return $this->upgradeResult;
    }

    protected function applySettingsBeforeReset(DatasetReader $reader, DataSourceConfig $dsConfig): int
    {
        $this->settingsApplied = $this->resetRuns; // musí být 0 = před resetem
        $this->order[] = 'settings';
        return $this->settingsToReport;
    }

    protected function runReset(OutputInterface $output): int
    {
        $this->resetRuns++;
        $this->order[] = 'reset';
        $this->lockedDuringReset = $this->lockIsHeld();
        return $this->resetResult;
    }

    protected function getServerMode(): string
    {
        return $this->serverMode;
    }

    protected function serverOffersAi(): bool
    {
        return $this->serverAi;
    }

    protected function markFree(string $dsDir, string $origin, ?string $purpose): void
    {
        if ($this->markError !== null) {
            throw new \RuntimeException($this->markError);
        }
        $this->order[] = 'markFree';
        $this->marked[] = [$dsDir, $origin, $purpose];
    }

    protected function markDataset(string $dsDir, ?array $dataset): void
    {
        if ($this->datasetError !== null) {
            throw new \RuntimeException($this->datasetError);
        }
        $this->order[] = 'markDataset';
        $this->datasets[] = [$dsDir, $dataset];
    }

    /** @var (\Closure(DatasetReader, DataSourceConfig, DataSourceConnection, string, bool): SeedContext)|null */
    public ?\Closure $contextFactory = null;

    protected function createContext(
        DatasetReader $reader,
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        string $dsDir,
        bool $merge,
    ): SeedContext {
        $this->lastMerge = $merge;
        $this->contextConfig = $dsConfig;
        return ($this->contextFactory)($reader, $dsConfig, $dsConnection, $dsDir, $merge);
    }

    protected function createSeeders(SeedContext $ctx): array
    {
        $this->lockedDuringSeed = $this->lockIsHeld();
        return $this->seeders;
    }
}

class DatasetSeedCommandTest extends TestCase
{
    private string $tmp;
    private string $dsDir;
    private string $setDir;
    /** Co mock konfigurace odpoví na `productionResetReason()` — `null` = ostrý zdroj dat. */
    private ?string $resetReason = null;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/shpd_seedcmd_' . bin2hex(random_bytes(4));
        $this->dsDir = $this->tmp . '/ds';
        mkdir($this->dsDir . '/config', 0755, true);
        file_put_contents($this->dsDir . '/config/main.json', '{}');
        $this->setDir = $this->writeSet();
    }

    protected function tearDown(): void
    {
        DatasetReader::removeTree($this->tmp);
    }

    private function writeSet(bool $valid = true, ?string $country = null): string
    {
        $dir = $this->tmp . '/set' . ($valid ? '' : '-bad') . ($country !== null ? "-{$country}" : '');
        $w = DatasetWriter::create($dir);
        $w->writeJsonc('persons/0001-acme.jsonc', $valid ? DatasetPreflightTest::person() : ['format' => 'shpd.persons.person']);
        $w->writeManifest(new DatasetManifest(
            'demo', 'Demo', null, 'fixed', '2026-08-26T10:00:00Z', ['persons' => 1],
            country: $country,
        ));
        return $dir;
    }

    // ── třída dat (#126 D7, D9, D11) ─────────────────────────────────────────

    public function testResetMarksTheDataSourceFreeAfterASuccessfulReset(): void
    {
        // D7/U2/U4: free až po úspěšném resetu, původ dataset-seed <sada>, účel z titulku sady.
        $cmd = $this->command();
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->setDir, '--yes' => true]);

        $display = $tester->getDisplay();
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertSame([[$this->dsDir, 'dataset-seed demo', 'Demo']], $cmd->marked);
        $this->assertSame(['settings', 'reset', 'markFree', 'markDataset'], $cmd->order);
        $this->assertStringContainsString('Data class: free (origin: dataset-seed demo)', $display);
        // D59: po úspěšném seedu záznam sady s hashem obsahu (mail/ + expected/ — prázdné = hash prázdného seznamu).
        $this->assertCount(1, $cmd->datasets);
        $this->assertSame($this->dsDir, $cmd->datasets[0][0]);
        $this->assertSame('demo', $cmd->datasets[0][1]['name']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $cmd->datasets[0][1]['hash']);
        $this->assertStringContainsString('Dataset: demo (' . substr($cmd->datasets[0][1]['hash'], 0, 12) . ')', $display);
        $this->assertStringContainsString('Server AI: off (no server AI key — shpd-server dev-ai-key)', $display);
    }

    public function testFreeDataSourceWithAServerKeyReportsServerAiOn(): void
    {
        $cmd = $this->command();
        $cmd->serverAi = true;
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => $this->setDir, '--yes' => true]));
        $this->assertStringContainsString('Server AI: on (free data source)', $tester->getDisplay());
    }

    public function testProductionSeedMarksFreeWithoutAServerAiLine(): void
    {
        // Platí v obou režimech (zkušební zdroj dat na produkci); řádek Server AI jen ve vývoji.
        $this->resetReason = 'trial mode';
        $cmd = $this->command();
        $cmd->serverMode = 'production';
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => $this->setDir, '--yes' => true]));
        $this->assertCount(1, $cmd->marked);
        $this->assertStringNotContainsString('Server AI:', $tester->getDisplay());
    }

    public function testFailedResetLeavesTheDataClassAlone(): void
    {
        $cmd = $this->command();
        $cmd->resetResult = Command::FAILURE;
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => $this->setDir, '--yes' => true]));
        $this->assertSame([], $cmd->marked, 'selhaný reset = data jsou původní, třída se nemění');
        $this->assertStringNotContainsString('Data class: free (origin', $tester->getDisplay());
    }

    public function testNoResetLeavesTheDataClassAlone(): void
    {
        $cmd = $this->command();
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => $this->setDir, '--yes' => true, '--no-reset' => true]));
        $this->assertSame([], $cmd->marked);
        $this->assertStringNotContainsString('Data class: free (origin', $tester->getDisplay());
        // D59: merge = zdroj dat už není čistá kopie jedné sady → záznam se odebere.
        $this->assertSame([[$this->dsDir, null]], $cmd->datasets);
        $this->assertStringContainsString('Dataset: not recorded', $tester->getDisplay());
    }

    public function testDatasetRecordFailureAfterSeedIsAnError(): void
    {
        $cmd = $this->command();
        $cmd->datasetError = 'cannot replace main.json';
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => $this->setDir, '--yes' => true]));
        $this->assertStringContainsString('Dataset record update failed after seed: cannot replace main.json', $tester->getDisplay());
        $this->assertStringNotContainsString('Seed complete', $tester->getDisplay());
    }

    public function testRealMarkFreeClearsTheDatasetAndMarkDatasetWritesIt(): void
    {
        // Skutečné patchování main.json (bez seamu): reset smaže starý záznam, seed zapíše nový, merge odebere.
        file_put_contents($this->dsDir . '/config/main.json', json_encode(['id' => 'x', 'dataset' => ['name' => 'old', 'hash' => 'h', 'seededAt' => 't']]));
        $cmd = new class extends DatasetSeedCommand {
            public function free(string $dir): void { $this->markFree($dir, 'dataset-seed demo', 'Demo'); }
            public function record(string $dir, ?array $dataset): void { $this->markDataset($dir, $dataset); }
            protected function now(): \DateTimeImmutable { return new \DateTimeImmutable('2026-10-16T12:00:00Z'); }
        };
        $read = fn (): array => json_decode((string) file_get_contents($this->dsDir . '/config/main.json'), true);

        $cmd->free($this->dsDir);
        $this->assertSame('free', $read()['dataClass']);
        $this->assertArrayNotHasKey('dataset', $read(), 'reset smaže starý záznam sady');

        $cmd->record($this->dsDir, ['name' => 'demo', 'hash' => str_repeat('a', 64)]);
        $this->assertSame(['name' => 'demo', 'hash' => str_repeat('a', 64), 'seededAt' => '2026-10-16T12:00:00Z'], $read()['dataset']);
        $this->assertSame('free', $read()['dataClass'], 'třída zůstává');

        $cmd->record($this->dsDir, null);
        $this->assertArrayNotHasKey('dataset', $read());
    }

    public function testMarkFreeFailureAfterResetIsAnError(): void
    {
        $cmd = $this->command();
        $cmd->markError = 'cannot replace main.json';
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => $this->setDir, '--yes' => true]));
        $display = $tester->getDisplay();
        $this->assertSame(1, $cmd->resetRuns);
        $this->assertStringContainsString('Data class update failed after reset: cannot replace main.json', $display);
        $this->assertStringContainsString('shpd-ds ds-class set free', $display);
        $this->assertStringNotContainsString('Seed complete', $display);
    }

    public function testPromptNamesTheDataClassOfARealCopy(): void
    {
        // D11: řádek třídy a dotaz uvádějí REAL COPY s účelem; chování --yes se nemění.
        $cmd = $this->command(purpose: 'Ověřování importu');
        $tester = new CommandTester($cmd);
        $tester->setInputs(['n']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => $this->setDir]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Data class: realCopy — Ověřování importu', $display);
        $this->assertStringContainsString("RESET data source 'Test DS' — a REAL COPY (purpose: Ověřování importu) (all data tables dropped)", $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame(0, $cmd->resetRuns);
    }

    public function testRealCopyWithoutPurposeAndWithYesStillPrintsTheClassLine(): void
    {
        $cmd = $this->command();
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => $this->setDir, '--yes' => true]));
        $this->assertStringContainsString('Data class: realCopy — no purpose set', $tester->getDisplay());
    }

    public function testPromptForAFreeDataSourceIsPlain(): void
    {
        $cmd = $this->command(free: true);
        $tester = new CommandTester($cmd);
        $tester->setInputs(['n']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => $this->setDir]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Data class: free', $display);
        $this->assertStringNotContainsString('REAL COPY', $display);
    }

    /** @param list<string> $modules přímé moduly zdroje dat */
    // ── produkční server a režim zdroje dat (#56 D13, U20) ───────────────────

    /** @return array<string, array{array<string, bool>}> */
    public static function seedVariants(): array
    {
        return [
            'with reset' => [[]],
            '--no-reset' => [['--no-reset' => true]],
        ];
    }

    /**
     * @param array<string, bool> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('seedVariants')]
    public function testProductionLiveDataSourceIsRefusedBeforeAnyChange(array $options): void
    {
        $before = (string) file_get_contents($this->dsDir . '/config/main.json');
        $cmd = $this->command();
        $cmd->serverMode = 'production';
        $cmd->settingsTable = false; // čerstvý zdroj dat by jinak dostal ds-upgrade
        $tester = new CommandTester($cmd);

        // Bez --yes: odmítnutí musí přijít dřív než potvrzovací dotaz.
        $exit = $tester->execute(['path' => $this->setDir] + $options);

        $display = $tester->getDisplay();
        $this->assertSame(Command::FAILURE, $exit, $display);
        $this->assertStringContainsString('Refusing to seed a dataset into a live data source on a production server', $display);
        $this->assertStringContainsString('shpd-ds ds-mode', $display);
        $this->assertStringNotContainsString('[y/N]', $display);
        $this->assertSame([], $cmd->order, 'žádný upgrade, nastavení, reset ani zápis main.json');
        $this->assertSame(-1, $cmd->settingsApplied, 'nastavení firmy ze sady se nezapsalo');
        $this->assertSame(0, $cmd->upgradeRuns);
        $this->assertSame([], $cmd->enabled);
        $this->assertSame([], $cmd->marked);
        $this->assertSame([], $cmd->datasets);
        $this->assertNull($cmd->lastMerge, 'seed nezačal');
        $this->assertSame($before, (string) file_get_contents($this->dsDir . '/config/main.json'));
        $this->assertFalse($cmd->lockIsHeld(), 'zámek je po odmítnutí volný');
    }

    /**
     * @param array<string, bool> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('seedVariants')]
    public function testProductionTrialDataSourceSeedsUnderTheLock(array $options): void
    {
        $this->resetReason = 'trial mode';
        $cmd = $this->command();
        $cmd->serverMode = 'production';
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => $this->setDir, '--yes' => true] + $options), $tester->getDisplay());
        $this->assertSame(1, $cmd->lockRequests);
        if ($options === []) {
            $this->assertTrue($cmd->lockedDuringReset, 'reset běží pod zámkem nahrání');
        } else {
            $this->assertSame(0, $cmd->resetRuns);
        }
        $this->assertTrue($cmd->lockedDuringSeed, 'zámek platí do konce nahrání');
        $this->assertFalse($cmd->lockIsHeld(), 'po doběhnutí je zámek volný');
    }

    public function testProductionModeIsReadUnderTheLock(): void
    {
        // Skutečný main.json: zdroj dat je při spuštění zkušební, než příkaz
        // dostane zámek, přejde do ostrého provozu — nahrání ho nezmění.
        $main = ['id' => 'abcd-efgh-ijkl-mnop', 'name' => 'Test DS', 'database_name' => 'd', 'database_user' => 'u', 'created' => '2026-01-01'];
        $write = fn (array $extra) => file_put_contents($this->dsDir . '/config/main.json', json_encode($main + $extra));
        $write(['operatingMode' => 'trial']);

        $cmd = new TestableDatasetSeedCommand(null, $this->createMock(DataSourceConnection::class), $this->dsDir);
        $cmd->setHelperSet(new HelperSet([new QuestionHelper()]));
        $cmd->serverMode = 'production';
        $cmd->beforeLock = static fn () => $write([]);
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => $this->setDir, '--yes' => true, '--no-reset' => true]));
        $this->assertStringContainsString('Refusing to seed a dataset into a live data source', $tester->getDisplay());
        $this->assertSame([], $cmd->order);
        $this->assertNull($cmd->lastMerge);
    }

    public function testProductionRefusalNamesAnInvalidModeAndTheLegacyResetFlag(): void
    {
        $main = ['id' => 'abcd-efgh-ijkl-mnop', 'name' => 'Test DS', 'database_name' => 'd', 'database_user' => 'u', 'created' => '2026-01-01'];
        file_put_contents($this->dsDir . '/config/main.json', json_encode($main + ['operatingMode' => 'trail', 'enableReset' => true]));

        $cmd = new TestableDatasetSeedCommand(null, $this->createMock(DataSourceConnection::class), $this->dsDir);
        $cmd->serverMode = 'production';
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::FAILURE, $tester->execute(['path' => $this->setDir, '--yes' => true]));
        $this->assertStringContainsString('operatingMode in config/main.json is invalid', $tester->getDisplay());
        $this->assertStringContainsString('"enableReset" in config/main.json is no longer read', $tester->getDisplay());
        $this->assertSame([], $cmd->order);
    }

    public function testProductionSeedIsRefusedWhileSomeoneElseHoldsTheLock(): void
    {
        $this->resetReason = 'trial mode';
        $cmd = $this->command();
        $cmd->serverMode = 'production';
        $lockPath = $cmd->runDir() . '/' . DataSourceUpgradeLock::FILE_PREFIX . 'ds.lock';
        mkdir(dirname($lockPath), 0755, true);
        $other = fopen($lockPath, 'c');
        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));

        try {
            $tester = new CommandTester($cmd);
            $this->assertSame(Command::FAILURE, $tester->execute(['path' => $this->setDir, '--yes' => true]));
            $this->assertStringContainsString('Another upgrade or module change of this data source is still running', $tester->getDisplay());
            $this->assertStringContainsString('nothing was changed', $tester->getDisplay());
            $this->assertSame([], $cmd->order);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
    }

    /**
     * @param array<string, bool> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('seedVariants')]
    public function testDevelopmentServerSeedsALiveDataSourceWithoutTheLock(array $options): void
    {
        // Na vývojovém serveru se nic nemění: ostrý zdroj dat jde nahrát a zámek se nebere.
        $cmd = $this->command();
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::SUCCESS, $tester->execute(['path' => $this->setDir, '--yes' => true] + $options), $tester->getDisplay());
        $this->assertSame(0, $cmd->lockRequests);
        $this->assertFalse($cmd->lockedDuringSeed);
    }

    private function dsConfig(string $dsCountry = 'cz', bool $free = false, ?string $purpose = null, array $modules = []): DataSourceConfig
    {
        $dsConfig = $this->createMock(DataSourceConfig::class);
        $dsConfig->method('getName')->willReturn('Test DS');
        $dsConfig->method('getId')->willReturn('abcd-efgh-ijkl-mnop');
        $dsConfig->method('getDefaultLanguage')->willReturn('cs');
        $dsConfig->method('getCountry')->willReturn($dsCountry);
        $dsConfig->method('hasCountry')->willReturn(true);
        $dsConfig->method('isFree')->willReturn($free);
        $dsConfig->method('getPurpose')->willReturn($purpose);
        $dsConfig->method('getModules')->willReturn($modules);
        $dsConfig->method('productionResetReason')->willReturn($this->resetReason);
        return $dsConfig;
    }

    private function command(string $dsCountry = 'cz', bool $free = false, ?string $purpose = null): TestableDatasetSeedCommand
    {
        $dsConfig = $this->dsConfig($dsCountry, $free, $purpose);
        $dsConnection = $this->createMock(DataSourceConnection::class);

        $cmd = new TestableDatasetSeedCommand($dsConfig, $dsConnection, $this->dsDir);
        $cmd->setHelperSet(new HelperSet([new QuestionHelper()]));
        $cmd->contextFactory = fn(DatasetReader $reader, DataSourceConfig $cfg, DataSourceConnection $conn, string $dir, bool $merge): SeedContext
            => new SeedContext(
                reader: $reader,
                db: $this->createMock(Connection::class),
                dsConnection: $conn,
                config: $this->createMock(ConfigRuntime::class),
                dsConfig: $cfg,
                registry: new DocumentRegistry(),
                tables: [],
                dsDir: $dir,
                attachments: $this->createMock(AttachmentService::class),
                dispatcher: null,
                merge: $merge,
            );
        $cmd->seeders = [new class implements SectionSeeder {
            public function section(): string { return 'persons'; }
            public function seed(SeedContext $ctx, SeedReport $report): void
            {
                foreach ($ctx->reader->listFiles('persons') as $rel) {
                    $report->ok('persons');
                }
            }
        }];
        return $cmd;
    }

    private function contextAwareCommand(): TestableDatasetSeedCommand
    {
        return $this->command();
    }

    public function testResetAndSeedWithYes(): void
    {
        $cmd = $this->contextAwareCommand();
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->setDir, '--yes' => true]);

        $display = $tester->getDisplay();
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertSame(1, $cmd->resetRuns);
        $this->assertSame(0, $cmd->settingsApplied, 'settings are applied before the reset runs');
        $this->assertStringContainsString('Applied 3 data source setting(s)', $display);
        $this->assertFalse($cmd->lastMerge);
        $this->assertStringContainsString('Dataset demo — Demo (persons 1)', $display);
        $this->assertStringContainsString('persons:          ok 1', $display);
        $this->assertStringContainsString('Seed complete.', $display);
        $this->assertSame(0, $cmd->upgradeRuns, 'existing schema → no ds-upgrade before settings');
        $this->assertSame(['settings', 'reset', 'markFree', 'markDataset'], $cmd->order);
    }

    // ── doplňky a sekce modulů (#224 U2, U3) ─────────────────────────────────

    private const string ADDON = 'test.datasetSection';

    /** Sada se sekcí fixturového doplňku; `$addons` = co uvádí manifest. */
    private function writeAddonSet(array $addons = [self::ADDON]): string
    {
        $dir = $this->tmp . '/set-addon-' . bin2hex(random_bytes(3));
        $w = DatasetWriter::create($dir);
        $w->writeJsonc('persons/0001-acme.jsonc', DatasetPreflightTest::person());
        $w->writeJsonc('testThings/0001-a.jsonc', ['format' => 'shpd.dataset.testThing.v1', 'code' => 'a']);
        $w->writeManifest(new DatasetManifest(
            'demo', 'Demo', null, 'fixed', '2026-08-26T10:00:00Z', ['persons' => 1, 'testThings' => 1],
            addons: $addons,
        ));
        return $dir;
    }

    /** Příkaz nad stromem fixtur; po zapnutí doplňku má zdroj dat modul v konfiguraci. */
    private function addonCommand(bool $free = true): TestableDatasetSeedCommand
    {
        $fixtures = dirname(__DIR__, 3) . '/Fixtures/modules';
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules', $fixtures]));
        ThingsSection::$seeded = [];

        $cmd = $this->command(free: $free);
        $cmd->resolver = new ModulePathResolver([$fixtures]);
        $cmd->reloaded = $this->dsConfig(free: $free, modules: [self::ADDON]);
        return $cmd;
    }

    private function restoreClassLoader(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
    }

    public function testFreeDataSourceGetsTheAddonEnabledBeforeTheResetAndItsSectionSeeded(): void
    {
        $cmd = $this->addonCommand();
        try {
            $tester = new CommandTester($cmd);
            $exit = $tester->execute(['path' => $this->writeAddonSet(), '--yes' => true]);
        } finally {
            $this->restoreClassLoader();
        }

        $display = $tester->getDisplay();
        $this->assertSame(Command::SUCCESS, $exit, $display);
        // Jen zápis main.json — schéma doplňku založí ds-upgrade uvnitř resetu.
        $this->assertSame([[self::ADDON, true]], $cmd->enabled);
        $this->assertSame(['enable', 'settings', 'reset', 'markFree', 'reload', 'markDataset'], $cmd->order);
        // Seedery dostaly konfiguraci načtenou po zapnutí — stará doplněk nezná.
        $this->assertSame($cmd->reloaded, $cmd->contextConfig);
        $this->assertSame(['testThings/0001-a.jsonc'], ThingsSection::$seeded);
        $this->assertStringContainsString('Add-ons to enable: ' . self::ADDON, $display);
        $this->assertStringContainsString('testThings:       ok 1', $display);
        $this->assertLessThan(
            strpos($display, 'testThings:'),
            strpos($display, 'persons:'),
            'sekce modulu se nahrává za sekcemi jádra',
        );
    }

    public function testFreshDataSourceIsUpgradedBeforeTheAddonIsEnabled(): void
    {
        $cmd = $this->addonCommand();
        $cmd->settingsTable = false;
        try {
            $tester = new CommandTester($cmd);
            $exit = $tester->execute(['path' => $this->writeAddonSet(), '--yes' => true]);
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertSame(['upgrade', 'enable', 'settings', 'reset', 'markFree', 'reload', 'markDataset'], $cmd->order);
    }

    public function testNoResetEnablesTheAddonWithTheUpgrade(): void
    {
        $cmd = $this->addonCommand();
        try {
            $tester = new CommandTester($cmd);
            $exit = $tester->execute(['path' => $this->writeAddonSet(), '--yes' => true, '--no-reset' => true]);
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertSame([[self::ADDON, false]], $cmd->enabled);
        $this->assertSame(['enable', 'reload', 'markDataset'], $cmd->order);
        $this->assertSame(['testThings/0001-a.jsonc'], ThingsSection::$seeded);
    }

    public function testActiveAddonIsNotEnabledAgainAndTheConfigIsNotReloaded(): void
    {
        $cmd = $this->addonCommand(free: false);
        $active = new TestableDatasetSeedCommand(
            $this->dsConfig(modules: [self::ADDON]),
            $this->createMock(DataSourceConnection::class),
            $this->dsDir,
        );
        $active->setHelperSet(new HelperSet([new QuestionHelper()]));
        $active->resolver = $cmd->resolver;
        $active->contextFactory = $cmd->contextFactory;
        try {
            $tester = new CommandTester($active);
            $exit = $tester->execute(['path' => $this->writeAddonSet(), '--yes' => true]);
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertSame([], $active->enabled);
        $this->assertSame(['settings', 'reset', 'markFree', 'markDataset'], $active->order);
        $this->assertSame(['testThings/0001-a.jsonc'], ThingsSection::$seeded);
    }

    public function testRealCopyWithoutTheAddonIsRefusedBeforeAnyChange(): void
    {
        $cmd = $this->addonCommand(free: false);
        try {
            $tester = new CommandTester($cmd);
            $exit = $tester->execute(['path' => $this->writeAddonSet(), '--yes' => true]);
        } finally {
            $this->restoreClassLoader();
        }

        $display = $tester->getDisplay();
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame([], $cmd->order, 'nic se nezmění');
        $this->assertStringContainsString('Dataset preflight failed — nothing was changed', $display);
        $this->assertStringContainsString('shpd-ds ds-module enable ' . self::ADDON, $display);
    }

    public function testProductionLiveDataSourceGetsNoAddonAndATrialOneDoes(): void
    {
        // U20: ostrý zdroj dat na produkci nahrání odmítne dřív, než doplněk
        // zapne — s resetem i bez něj. Ve zkušebním režimu se doplněk zapne.
        try {
            $cmd = $this->addonCommand();
            $cmd->serverMode = 'production';
            $tester = new CommandTester($cmd);
            $exit = $tester->execute(['path' => $this->writeAddonSet(), '--yes' => true]);

            $merge = $this->addonCommand();
            $merge->serverMode = 'production';
            $mergeExit = (new CommandTester($merge))->execute(['path' => $this->writeAddonSet(), '--yes' => true, '--no-reset' => true]);

            $this->resetReason = 'trial mode';
            $trial = $this->addonCommand();
            $trial->serverMode = 'production';
            $trialExit = (new CommandTester($trial))->execute(['path' => $this->writeAddonSet(), '--yes' => true, '--no-reset' => true]);
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame([], $cmd->order);
        $this->assertStringContainsString('Refusing to seed a dataset into a live data source', $tester->getDisplay());
        $this->assertSame(Command::FAILURE, $mergeExit);
        $this->assertSame([], $merge->enabled);
        $this->assertSame(Command::SUCCESS, $trialExit);
        $this->assertSame([[self::ADDON, false]], $trial->enabled);
    }

    public function testUnknownAddonAndSectionWithoutAddonFailInPreflight(): void
    {
        $cmd = $this->addonCommand();
        try {
            $unknown = new CommandTester($cmd);
            $unknownExit = $unknown->execute(['path' => $this->writeAddonSet(['test.nope']), '--yes' => true]);
            $section = new CommandTester($cmd);
            $sectionExit = $section->execute(['path' => $this->writeAddonSet([]), '--yes' => true]);
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame(Command::FAILURE, $unknownExit);
        $this->assertStringContainsString("manifest addons: Module 'test.nope' not found in any module root.", $unknown->getDisplay());
        $this->assertSame(Command::FAILURE, $sectionExit);
        $this->assertStringContainsString("sekce 'testThings/' patří modulu " . self::ADDON, $section->getDisplay());
        $this->assertSame([], $cmd->order);
    }

    public function testDeclinedConfirmationAndFailedEnableChangeNothingFurther(): void
    {
        $declined = $this->addonCommand();
        $failing = $this->addonCommand();
        $failing->enableResult = Command::FAILURE;
        try {
            $tester = new CommandTester($declined);
            $tester->setInputs(['n']);
            $tester->execute(['path' => $this->writeAddonSet()]);
            $failed = new CommandTester($failing);
            $failedExit = $failed->execute(['path' => $this->writeAddonSet(), '--yes' => true]);
        } finally {
            $this->restoreClassLoader();
        }

        $this->assertSame([], $declined->enabled, 'doplněk se zapíná až po potvrzení');
        $this->assertSame(Command::FAILURE, $failedExit);
        $this->assertSame(['enable'], $failing->order, 'po selhaném zapnutí žádné nastavení ani reset');
        $this->assertStringContainsString('Add-on ' . self::ADDON . ' could not be enabled — dataset not seeded.', $failed->getDisplay());
    }

    public function testFreshDataSourceGetsSchemaBeforeSettings(): void
    {
        $cmd = $this->contextAwareCommand();
        $cmd->settingsTable = false;
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->setDir, '--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertSame(['upgrade', 'settings', 'reset', 'markFree', 'markDataset'], $cmd->order);
        $this->assertStringContainsString('Fresh data source', $tester->getDisplay());
    }

    public function testFreshDataSourceUpgradeFailureStopsBeforeSettings(): void
    {
        $cmd = $this->contextAwareCommand();
        $cmd->settingsTable = false;
        $cmd->upgradeResult = Command::FAILURE;
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->setDir, '--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame(['upgrade'], $cmd->order);
        $this->assertStringContainsString('ds-upgrade failed', $tester->getDisplay());
    }

    public function testCountryMismatchFailsInPreflightBeforeAnyChange(): void
    {
        $cmd = $this->command('cz');
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->writeSet(country: 'sk'), '--yes' => true]);

        $display = $tester->getDisplay();
        $this->assertSame(Command::FAILURE, $exit, $display);
        $this->assertSame([], $cmd->order, 'no upgrade / settings / reset after a country mismatch');
        $this->assertSame(-1, $cmd->settingsApplied);
        $this->assertStringContainsString('preflight failed', $display);
        $this->assertStringContainsString("country 'sk'", $display);
    }

    public function testMatchingCountrySeeds(): void
    {
        $cmd = $this->command('cz');
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->writeSet(country: 'cz'), '--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertSame(1, $cmd->resetRuns);
    }

    public function testNoResetSkipsResetAndSetsMerge(): void
    {
        $cmd = $this->contextAwareCommand();
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->setDir, '--yes' => true, '--no-reset' => true]);

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertSame(0, $cmd->resetRuns);
        $this->assertSame(-1, $cmd->settingsApplied, 'merge mode leaves DS settings alone');
        $this->assertTrue($cmd->lastMerge);
    }

    public function testDeclinedConfirmationAbortsBeforeReset(): void
    {
        $cmd = $this->contextAwareCommand();
        $tester = new CommandTester($cmd);
        $tester->setInputs(['n']);
        $exit = $tester->execute(['path' => $this->setDir]);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertSame(0, $cmd->resetRuns);
        $this->assertStringContainsString('RESET data source', $tester->getDisplay());
        $this->assertStringContainsString('Aborted.', $tester->getDisplay());
    }

    public function testPreflightFailureStopsBeforeReset(): void
    {
        $cmd = $this->contextAwareCommand();
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->writeSet(valid: false), '--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame(0, $cmd->resetRuns);
        $this->assertStringContainsString('preflight failed', $tester->getDisplay());
        $this->assertStringContainsString('persons/0001-acme.jsonc:', $tester->getDisplay());
    }

    public function testResetFailureStopsSeed(): void
    {
        $cmd = $this->contextAwareCommand();
        $cmd->resetResult = Command::FAILURE;
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->setDir, '--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('ds-reset failed', $tester->getDisplay());
        $this->assertStringNotContainsString('Seed complete', $tester->getDisplay());
    }

    public function testRecordErrorsGiveFailureExit(): void
    {
        $cmd = $this->contextAwareCommand();
        $cmd->seeders = [new class implements SectionSeeder {
            public function section(): string { return 'persons'; }
            public function seed(SeedContext $ctx, SeedReport $report): void
            {
                $report->failed('persons', '0001-acme.jsonc: validation_failed — x');
            }
        }];
        $tester = new CommandTester($cmd);
        $exit = $tester->execute(['path' => $this->setDir, '--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('failed 1', $tester->getDisplay());
        $this->assertStringContainsString('Seed finished with 1 error(s)', $tester->getDisplay());
    }

    public function testInvalidPathFails(): void
    {
        $tester = new CommandTester($this->contextAwareCommand());
        $this->assertSame(Command::FAILURE, $tester->execute(['path' => $this->tmp . '/nope', '--yes' => true]));
        $this->assertStringContainsString('not found', $tester->getDisplay());
    }

    public function testOutsideDataSourceDirectoryFails(): void
    {
        unlink($this->dsDir . '/config/main.json');
        $tester = new CommandTester($this->contextAwareCommand());
        $this->assertSame(Command::FAILURE, $tester->execute(['path' => $this->setDir, '--yes' => true]));
    }
}
