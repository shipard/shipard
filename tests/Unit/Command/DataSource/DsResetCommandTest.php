<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsResetCommand;
use Shipard\Core\Config\DataClass;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\DataSourceInventory;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\FileOwnership;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDsResetCommand extends DsResetCommand
{
    public bool $upgradeRan = false;
    /** Zavolá se těsně před převzetím zámku — „jiný proces“ mezitím změní režim. */
    public ?\Closure $beforeLock = null;
    /** Kolikrát příkaz o zámek požádal. */
    public int $lockRequests = 0;
    /** Zámek držel proces ve chvíli, kdy běžel `ds-upgrade`. */
    public ?bool $lockedDuringUpgrade = null;
    /** Vlastník, pod kterým se `main.json` nepovede přepsat. */
    public ?FileOwnership $ownership = null;

    public function __construct(
        ?DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        private readonly string $modulesPath,
        private readonly string $dsDir,
        private readonly string $serverMode = 'development',
    ) {
        parent::__construct($dsConfig, $dsConnection);
    }

    protected function getDataSourceDir(): string
    {
        return $this->dsDir;
    }

    protected function getModulePathResolver(): ModulePathResolver
    {
        return new ModulePathResolver([$this->modulesPath]);
    }

    protected function getServerMode(): string
    {
        return $this->serverMode;
    }

    protected function runUpgrade(OutputInterface $output): int
    {
        $this->upgradeRan = true;
        $this->lockedDuringUpgrade = $this->lockIsHeld();
        return Command::SUCCESS;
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

    protected function mainConfigOwnership(): ?FileOwnership
    {
        return $this->ownership;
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
}

class DsResetCommandTest extends TestCase
{
    private string $tempDir;
    private string $modulesPath;
    private string $dsDir;
    private MockObject $dsConfig;
    private MockObject $dsConnection;
    private TestableDsResetCommand $command;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/shpd_reset_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);

        $this->modulesPath = $this->tempDir . '/modules';
        $this->dsDir = $this->tempDir . '/ds';

        $this->createFixtures();

        $this->dsConfig = $this->createMock(DataSourceConfig::class);
        $this->dsConfig->method('getModules')->willReturn(['test.unit']);
        $this->dsConfig->method('getName')->willReturn('Test DS');
        $this->dsConfig->method('getId')->willReturn('test-0001-test-0001');

        $this->dsConnection = $this->createMock(DataSourceConnection::class);
    }

    protected function tearDown(): void
    {
        $this->rmdirRecursive($this->tempDir);
    }

    private function createFixtures(): void
    {
        $moduleDir = $this->modulesPath . '/test/unit';
        mkdir($moduleDir, 0755, true);
        mkdir($this->dsDir . '/config', 0755, true);

        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id'           => 'test.unit',
            'name'         => 'Test Unit Module',
            'dependencies' => [],
            'tables'       => ['keep_me', 'drop_me'],
            'extensions'   => [],
            'config'       => [],
            'keepOnReset'  => ['keep_me'],
        ]));

        // Marker so the dir-guard in execute() passes when needed.
        file_put_contents($this->dsDir . '/config/main.json', '{}');
    }

    /**
     * Modul fixture s nastaveními, která nesou id řádků (#131 D42): jedno
     * míří do tabulky, kterou reset dropuje, druhé do tabulky, kterou drží.
     */
    private function declareClearSettings(bool $keepSettingsTable = true): void
    {
        file_put_contents($this->modulesPath . '/test/unit/module.jsonc', json_encode([
            'id'           => 'test.unit',
            'name'         => 'Test Unit Module',
            'dependencies' => [],
            'tables'       => ['keep_me', 'drop_me', 'core_system_settings'],
            'extensions'   => [],
            'config'       => [],
            'keepOnReset'  => $keepSettingsTable ? ['keep_me', 'core_system_settings'] : ['keep_me'],
            'clearSettingsOnReset' => [
                ['key' => 'test.unit.seriesId', 'table' => 'drop_me'],
                ['key' => 'test.unit.keptRef',  'table' => 'keep_me'],
            ],
        ]));
    }

    /**
     * @param list<string> $events pořadí DROP a mazání klíčů
     */
    private function recordDeletes(array &$events): void
    {
        $this->dsConnection->method('deleteWhere')
            ->willReturnCallback(function (string $table, string $where, mixed ...$params) use (&$events): void {
                $events[] = 'delete ' . $table . ' ' . $where . ' ' . implode(',', array_map('strval', $params));
            });
    }

    /**
     * @param string[] $tables names returned by getAllTableNames()
     */
    private function createCommandTester(
        array $tables,
        array &$executedSQLs,
        string $serverMode = 'development',
        bool $trial = false,
        bool $conversion = false,
    ): CommandTester {
        $this->dsConfig->method('isConversion')->willReturn($conversion);
        $this->dsConfig->method('productionResetReason')->willReturn(match (true) {
            $conversion => 'conversion mode',
            $trial => 'trial mode',
            default => null,
        });
        $this->dsConnection->method('getAllTableNames')->willReturn($tables);
        $this->dsConnection->method('executeSQL')
            ->willReturnCallback(function (string $sql) use (&$executedSQLs): void {
                $executedSQLs[] = $sql;
            });

        $this->command = new TestableDsResetCommand(
            $this->dsConfig,
            $this->dsConnection,
            $this->modulesPath,
            $this->dsDir,
            $serverMode,
        );

        $app = new Application();
        $app->add($this->command);

        return new CommandTester($this->command);
    }

    public function testDropSetExcludesKeep(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me', 'orphan_table'], $executed);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);

        $dropSql = implode("\n", array_filter($executed, fn(string $s) => str_contains($s, 'DROP TABLE')));
        $this->assertStringContainsString('drop_me', $dropSql);
        $this->assertStringContainsString('orphan_table', $dropSql);
        $this->assertStringNotContainsString('keep_me', $dropSql);

        $this->assertTrue($this->command->upgradeRan);
    }

    public function testDryRunChangesNothing(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $exitCode = $tester->execute(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([], $executed);

        $this->assertFalse($this->command->upgradeRan);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('[drop] drop_me', $display);
        $this->assertStringContainsString('[keep]', $display);
        $this->assertStringContainsString('keep_me', $display);
    }

    public function testProductionModeRefuses(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['drop_me'], $executed, 'production');
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertSame([], $executed);
        $this->assertFalse($this->command->upgradeRan);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('production mode', $display);
        $this->assertStringContainsString('shpd-ds ds-mode', $display);
        $this->assertStringNotContainsString('enableReset', $display, 'klíč se zmiňuje jen tam, kde v souboru je');
    }

    public function testProductionModeAllowedInTheTrialMode(): void
    {
        // #56 D11: zkušební zdroj dat jde resetovat i na produkci.
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed, 'production', trial: true);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);

        $dropSql = implode("\n", array_filter($executed, fn(string $s) => str_contains($s, 'DROP TABLE')));
        $this->assertStringContainsString('drop_me', $dropSql);

        $this->assertTrue($this->command->upgradeRan);
        $this->assertStringContainsString('Reset allowed by the trial mode — resetting a PRODUCTION data source.', $tester->getDisplay());
    }

    public function testProductionModeAllowedInTheConversionMode(): void
    {
        // #185 D72: cíl převodu jde přestavět i na produkci.
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed, 'production', conversion: true);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $dropSql = implode("\n", array_filter($executed, fn(string $s) => str_contains($s, 'DROP TABLE')));
        $this->assertStringContainsString('drop_me', $dropSql);
        $this->assertTrue($this->command->upgradeRan);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Reset allowed by the conversion mode', $display);
        $this->assertStringContainsString('PRODUCTION', $display);
        $this->assertStringNotContainsString('enableReset', $display);
    }

    public function testConversionModeChangesNothingOnADevelopmentServer(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed, conversion: true);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertTrue($this->command->upgradeRan);
        $this->assertStringNotContainsString('conversion mode', $tester->getDisplay());
        $this->assertStringNotContainsString('PRODUCTION', $tester->getDisplay());
    }

    public function testDevelopmentModeWithoutFlagUnchanged(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertTrue($this->command->upgradeRan);
        $this->assertStringNotContainsString('PRODUCTION', $tester->getDisplay());
    }

    public function testConfirmationDeclined(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $tester->setInputs(['n']);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([], $executed);

        $this->assertFalse($this->command->upgradeRan);
        $this->assertStringContainsString('Aborted', $tester->getDisplay());
    }

    public function testReportNamesTheDataClassOfARealCopyEvenWithDryRunAndYes(): void
    {
        // #126 D11: řádek třídy vždy; dotaz u kopie reálných dat třídu a účel zopakuje.
        $this->dsConfig->method('getPurpose')->willReturn('Ověřování importu');

        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        $this->assertStringContainsString('Data class: realCopy — Ověřování importu', $tester->getDisplay());

        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $tester->setInputs(['n']);
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('This data source is a REAL COPY (purpose: Ověřování importu). Drop 1 table(s) and recreate? [y/N]', $display);
        $this->assertStringContainsString('Aborted', $display);
        $this->assertSame([], $executed);

        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--yes' => true]));
        $this->assertStringContainsString('Data class: realCopy — Ověřování importu', $tester->getDisplay());
        $this->assertStringNotContainsString('REAL COPY', $tester->getDisplay(), '--yes se neptá, jen řádek');
        $this->assertNotSame([], $executed, '--yes dál maže bez dotazu');
    }

    public function testReportForARealCopyWithoutPurposeAndForAFreeDataSource(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        $this->assertStringContainsString('Data class: realCopy — no purpose set', $tester->getDisplay());

        $this->dsConfig = $this->createMock(DataSourceConfig::class);
        $this->dsConfig->method('getModules')->willReturn(['test.unit']);
        $this->dsConfig->method('getName')->willReturn('Test DS');
        $this->dsConfig->method('getId')->willReturn('test-0001-test-0001');
        $this->dsConfig->method('isFree')->willReturn(true);
        $this->dsConnection = $this->createMock(DataSourceConnection::class);

        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $tester->setInputs(['n']);
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Data class: free', $display);
        $this->assertStringNotContainsString('REAL COPY', $display);
        $this->assertStringContainsString('Drop 1 table(s) and recreate? [y/N]', $display);
    }

    public function testConfirmationAccepted(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $tester->setInputs(['y']);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);

        $dropSql = implode("\n", array_filter($executed, fn(string $s) => str_contains($s, 'DROP TABLE')));
        $this->assertStringContainsString('drop_me', $dropSql);

        $this->assertTrue($this->command->upgradeRan);
    }

    public function testAdHocKeepOption(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me', 'orphan_table'], $executed);
        $exitCode = $tester->execute(['--yes' => true, '--keep' => ['orphan_table']]);

        $this->assertSame(Command::SUCCESS, $exitCode);

        $dropSql = implode("\n", array_filter($executed, fn(string $s) => str_contains($s, 'DROP TABLE')));
        $this->assertStringContainsString('drop_me', $dropSql);
        $this->assertStringNotContainsString('orphan_table', $dropSql);
    }

    public function testEmptyDropSetStillUpgrades(): void
    {
        $executed = [];
        $tester = $this->createCommandTester(['keep_me'], $executed);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([], $executed);

        $this->assertTrue($this->command->upgradeRan);
    }

    public function testCleansAttachmentFoldersWhenFilesTableDropped(): void
    {
        mkdir($this->dsDir . '/att', 0755, true);
        mkdir($this->dsDir . '/cache/thumbnails', 0755, true);
        file_put_contents($this->dsDir . '/att/x.bin', 'data');
        file_put_contents($this->dsDir . '/cache/thumbnails/y.jpg', 'img');

        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'core_attachments_files'], $executed);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileDoesNotExist($this->dsDir . '/att/x.bin');
        $this->assertFileDoesNotExist($this->dsDir . '/cache/thumbnails/y.jpg');
        $this->assertDirectoryExists($this->dsDir . '/att');
        $this->assertDirectoryExists($this->dsDir . '/cache/thumbnails');
    }

    public function testRawLayerDirectorySurvivesTheReset(): void
    {
        // Surová vrstva importu (#185 D18): `ds-reset` čistí jen `att/`
        // a náhledy — `raw/` s přílohami zdroje a seznamy snímků nechává,
        // stejně jako surové databáze (maže jen tabulky vlastní databáze).
        mkdir($this->dsDir . '/att', 0755, true);
        mkdir($this->dsDir . '/raw/testSystem-11111111111111/att/2026', 0755, true);
        mkdir($this->dsDir . '/raw/testSystem-11111111111111/lists', 0755, true);
        file_put_contents($this->dsDir . '/att/x.bin', 'data');
        file_put_contents($this->dsDir . '/raw/testSystem-11111111111111/att/2026/a.pdf', 'attachment');
        file_put_contents($this->dsDir . '/raw/testSystem-11111111111111/lists/7.tsv', "2026/a.pdf\t10\n");

        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'core_attachments_files', 'drop_me'], $executed);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileDoesNotExist($this->dsDir . '/att/x.bin');
        $this->assertSame('attachment', file_get_contents($this->dsDir . '/raw/testSystem-11111111111111/att/2026/a.pdf'));
        $this->assertSame("2026/a.pdf\t10\n", file_get_contents($this->dsDir . '/raw/testSystem-11111111111111/lists/7.tsv'));
        // Maže se jen z tabulek vlastní databáze zdroje dat — žádný DROP DATABASE.
        $this->assertStringNotContainsStringIgnoringCase('DROP DATABASE', implode("\n", $executed));
        $this->assertStringNotContainsString('__raw_', implode("\n", $executed));
    }

    public function testNoFolderCleanWithoutAttachmentsTable(): void
    {
        mkdir($this->dsDir . '/att', 0755, true);
        file_put_contents($this->dsDir . '/att/x.bin', 'data');

        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $executed);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileExists($this->dsDir . '/att/x.bin');
    }

    public function testClearsSettingsHoldingIdsOfRowsInDroppedTables(): void
    {
        // #131 D42: klíč s id řádku dropnuté tabulky zmizí po DROP a před
        // ds-upgrade (provisioner prázdný klíč naplní, vyplněný nechá);
        // klíč mířící do držené tabulky zůstává.
        $this->declareClearSettings();
        $events = [];
        $this->recordDeletes($events);
        $tester = $this->createCommandTester(['keep_me', 'drop_me', 'core_system_settings'], $events);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([
            'DROP TABLE IF EXISTS `drop_me`',
            'delete core_system_settings `key` = %s test.unit.seriesId',
        ], $events);
        $this->assertTrue($this->command->upgradeRan);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Clearing 1 setting(s) holding ids of rows in dropped tables:', $display);
        $this->assertStringContainsString('[clear] test.unit.seriesId (id in drop_me)', $display);
        $this->assertStringNotContainsString('test.unit.keptRef', $display);
        $this->assertStringContainsString('Cleared 1 setting(s).', $display);
    }

    public function testDryRunListsSettingsToClearWithoutDeleting(): void
    {
        $this->declareClearSettings();
        $events = [];
        $this->recordDeletes($events);
        $tester = $this->createCommandTester(['keep_me', 'drop_me', 'core_system_settings'], $events);
        $exitCode = $tester->execute(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([], $events);
        $this->assertStringContainsString('[clear] test.unit.seriesId (id in drop_me)', $tester->getDisplay());
    }

    public function testKeptTableKeepsItsSetting(): void
    {
        // --keep drží tabulku řádku, takže id platí dál — klíč se nemaže.
        $this->declareClearSettings();
        $events = [];
        $this->recordDeletes($events);
        $tester = $this->createCommandTester(['keep_me', 'drop_me', 'core_system_settings', 'orphan_table'], $events);
        $exitCode = $tester->execute(['--yes' => true, '--keep' => ['drop_me']]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(['DROP TABLE IF EXISTS `orphan_table`'], $events);
        $this->assertStringNotContainsString('[clear]', $tester->getDisplay());
        $this->assertStringNotContainsString('Clearing', $tester->getDisplay());
    }

    public function testNoClearingWithoutSettingsTable(): void
    {
        // Čerstvý DS bez schématu (core_system_settings chybí): není co mazat.
        $this->declareClearSettings();
        $events = [];
        $this->recordDeletes($events);
        $tester = $this->createCommandTester(['keep_me', 'drop_me'], $events);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(['DROP TABLE IF EXISTS `drop_me`'], $events);
        $this->assertStringNotContainsString('Clearing', $tester->getDisplay());
    }

    public function testNoClearingWhenSettingsTableItselfIsDropped(): void
    {
        $this->declareClearSettings(keepSettingsTable: false);
        $events = [];
        $this->recordDeletes($events);
        $tester = $this->createCommandTester(['keep_me', 'drop_me', 'core_system_settings'], $events);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(['DROP TABLE IF EXISTS `core_system_settings`, `drop_me`'], $events);
        $this->assertStringNotContainsString('Clearing', $tester->getDisplay());
    }

    public function testResetKeepsStateJson(): void
    {
        // #115 D13: přepínač periodických úloh přežije cyklus reset → reimport.
        $stateJson = '{"version":1,"state":"active","cron":false,"changedBy":"cli","changed":"2026-10-12T10:00:00Z"}';
        file_put_contents($this->dsDir . '/config/state.json', $stateJson);

        $executed = [];
        $tester = $this->createCommandTester(['keep_me', 'drop_me', 'core_attachments_files'], $executed);
        $exitCode = $tester->execute(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame($stateJson, file_get_contents($this->dsDir . '/config/state.json'));
    }

    // ── Režim ze skutečného main.json (#56 D11, U7–U9) ──────────────────────

    /** @param array<string, mixed> $extra */
    private function writeRealMainJson(array $extra = []): void
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created'       => '2026-03-12T10:00:00+01:00',
            'modules'       => ['test.unit'],
        ] + $extra, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, mixed> */
    private function realMainJson(): array
    {
        return json_decode((string) file_get_contents($this->dsDir . '/config/main.json'), true);
    }

    /** Sada, kterou zdroj dat podle přehledu `ds-list` drží. */
    private function heldDataset(): ?string
    {
        return (new DataSourceInventory(dirname($this->dsDir)))->read($this->dsDir)?->heldDataset();
    }

    /**
     * Příkaz bez podvržené konfigurace — `main.json` čte sám, pod zámkem.
     *
     * @param list<string> $executedSQLs
     */
    private function realConfigTester(array &$executedSQLs, string $serverMode = 'production'): CommandTester
    {
        $this->dsConnection->method('getAllTableNames')->willReturn(['keep_me', 'drop_me']);
        $this->dsConnection->method('executeSQL')
            ->willReturnCallback(function (string $sql) use (&$executedSQLs): void {
                $executedSQLs[] = $sql;
            });
        $this->command = new TestableDsResetCommand(null, $this->dsConnection, $this->modulesPath, $this->dsDir, $serverMode);
        (new Application())->add($this->command);
        return new CommandTester($this->command);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function resettableModes(): array
    {
        return [
            'zkušební režim' => [['operatingMode' => 'trial'], 'trial mode'],
            'režim převodu'  => [['operatingMode' => 'conversion'], 'conversion mode'],
            'starý klíč převodu' => [['conversion' => true], 'conversion mode'],
        ];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('resettableModes')]
    public function testProductionResetsADataSourceInAResettableMode(array $extra, string $reason): void
    {
        $this->writeRealMainJson($extra);
        $executed = [];
        $tester = $this->realConfigTester($executed);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--yes' => true]));
        $this->assertStringContainsString("Reset allowed by the {$reason} — resetting a PRODUCTION data source.", $tester->getDisplay());
        $this->assertNotSame([], $executed);
        $this->assertTrue($this->command->upgradeRan);
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function liveModes(): array
    {
        return [
            'ostrý režim' => [[], []],
            'neplatná hodnota' => [['operatingMode' => 'trail'], ['operatingMode in config/main.json is invalid']],
            // U7: samotné enableReset už reset nepovolí.
            'samotné enableReset' => [['enableReset' => true], ['"enableReset" in config/main.json is no longer read', 'shpd-ds ds-mode trial']],
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @param list<string> $lines
     */
    #[DataProvider('liveModes')]
    public function testProductionRefusesALiveDataSource(array $extra, array $lines): void
    {
        $this->writeRealMainJson($extra);
        $executed = [];
        $tester = $this->realConfigTester($executed);

        $this->assertSame(Command::FAILURE, $tester->execute(['--yes' => true]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Refusing to reset a data source in production mode.', $display);
        foreach ($lines as $line) {
            $this->assertStringContainsString($line, $display);
        }
        $this->assertSame([], $executed);
        $this->assertFalse($this->command->upgradeRan);
    }

    public function testModeIsCheckedUnderTheLock(): void
    {
        // U8: zdroj dat při čekání na zámek přešel do ostrého provozu.
        $this->writeRealMainJson(['operatingMode' => 'trial']);
        $executed = [];
        $tester = $this->realConfigTester($executed);
        $this->command->beforeLock = fn () => $this->writeRealMainJson();

        $this->assertSame(Command::FAILURE, $tester->execute(['--yes' => true]));
        $this->assertStringContainsString('Refusing to reset a data source in production mode.', $tester->getDisplay());
        $this->assertSame([], $executed);
        $this->assertFalse($this->command->upgradeRan);
    }

    public function testLockIsHeldUntilTheEndOfTheUpgradeAndReleasedAfter(): void
    {
        $this->writeRealMainJson(['operatingMode' => 'trial']);
        $executed = [];
        $tester = $this->realConfigTester($executed);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--yes' => true]));
        $this->assertSame(1, $this->command->lockRequests);
        $this->assertTrue($this->command->lockedDuringUpgrade);
        $this->assertFalse($this->command->lockIsHeld(), 'po doběhnutí je zámek volný');
    }

    public function testHeldLockRefusesTheReset(): void
    {
        $this->writeRealMainJson(['operatingMode' => 'trial']);
        $executed = [];
        $tester = $this->realConfigTester($executed);
        $lockPath = $this->command->runDir() . '/' . DataSourceUpgradeLock::FILE_PREFIX . 'ds.lock';
        mkdir(dirname($lockPath), 0755, true);
        $other = fopen($lockPath, 'c');
        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));

        try {
            $this->assertSame(Command::FAILURE, $tester->execute(['--yes' => true]));
            $this->assertStringContainsString('Another upgrade or module change of this data source is still running', $tester->getDisplay());
            $this->assertStringContainsString('nothing was deleted', $tester->getDisplay());
            $this->assertSame([], $executed);
            $this->assertFalse($this->command->upgradeRan);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
    }

    public function testDryRunTakesNoLock(): void
    {
        $this->writeRealMainJson(['operatingMode' => 'trial']);
        $executed = [];
        $tester = $this->realConfigTester($executed);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        $this->assertSame(0, $this->command->lockRequests);
        $this->assertSame([], $executed);
    }

    public function testResetForgetsTheDataset(): void
    {
        // U9: po resetu zdroj dat sadu nedrží — ani polem, ani původem.
        $this->writeRealMainJson([
            'dataClass' => 'free',
            'purpose'   => 'Ukázka',
            'origin'    => 'dataset-seed cz-vat-payer',
            'dataset'   => ['name' => 'cz-vat-payer', 'hash' => 'sha256:abc', 'seededAt' => '2026-12-01T10:00:00Z'],
        ]);
        $this->assertSame('cz-vat-payer', $this->heldDataset());

        $executed = [];
        $tester = $this->realConfigTester($executed, 'development');
        $this->assertSame(Command::SUCCESS, $tester->execute(['--yes' => true]));
        $this->assertStringContainsString('Removed the dataset mark from config/main.json.', $tester->getDisplay());

        $config = $this->realMainJson();
        $this->assertArrayNotHasKey('dataset', $config);
        $this->assertSame('ds-reset', $config['origin']);
        $this->assertSame('free', $config['dataClass'], 'třída dat zůstává');
        $this->assertSame('Ukázka', $config['purpose']);
        $this->assertNull($this->heldDataset());

        // Nový dataset-seed si po svém resetu sadu zapíše znovu.
        MainConfigFile::patch($this->dsDir, static fn (array $raw): array => MainConfigPatcher::withDataset(
            MainConfigPatcher::withDataClass($raw, DataClass::Free, 'dataset-seed demo', '2026-12-27T10:00:00Z'),
            ['name' => 'demo', 'hash' => 'sha256:def', 'seededAt' => '2026-12-27T10:00:00Z'],
        ));
        $this->assertSame('demo', $this->heldDataset());
    }

    public function testResetKeepsAnotherOriginAndWritesNothingWithoutADataset(): void
    {
        $this->writeRealMainJson(['origin' => 'ds-create']);
        $before = (string) file_get_contents($this->dsDir . '/config/main.json');
        $executed = [];
        $tester = $this->realConfigTester($executed, 'development');

        $this->assertSame(Command::SUCCESS, $tester->execute(['--yes' => true]));
        $this->assertStringNotContainsString('Removed the dataset mark', $tester->getDisplay());
        $this->assertSame($before, file_get_contents($this->dsDir . '/config/main.json'));
    }

    public function testDeclinedAndDryRunKeepTheDataset(): void
    {
        $this->writeRealMainJson(['origin' => 'dataset-seed cz-vat-payer']);
        $before = (string) file_get_contents($this->dsDir . '/config/main.json');

        $executed = [];
        $tester = $this->realConfigTester($executed, 'development');
        $this->assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        $this->assertSame($before, file_get_contents($this->dsDir . '/config/main.json'));

        $tester->setInputs(['n']);
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame($before, file_get_contents($this->dsDir . '/config/main.json'));
    }

    public function testFailedDatasetWriteFailsTheCommandAfterTheUpgrade(): void
    {
        $this->writeRealMainJson(['origin' => 'dataset-seed cz-vat-payer']);
        $executed = [];
        $tester = $this->realConfigTester($executed, 'development');
        $ownership = $this->createMock(FileOwnership::class);
        $ownership->method('matchTo')->willThrowException(new \RuntimeException('cannot set the owner'));
        $this->command->ownership = $ownership;

        $this->assertSame(Command::FAILURE, $tester->execute(['--yes' => true]));
        $this->assertTrue($this->command->upgradeRan, 'schéma se po smazání obnoví i tak');
        $this->assertStringContainsString('config/main.json still names its dataset', $tester->getDisplay());
        $this->assertSame('dataset-seed cz-vat-payer', $this->realMainJson()['origin']);
    }

    private function rmdirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rmdirRecursive($path) : unlink($path);
        }
        rmdir($dir);
    }
}
