<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsUpgradeCommand;
use Shipard\Core\Ai\AiFunctionRegistry;
use Shipard\Core\Ai\ModelCatalog;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleChangeLog;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Settings\AccountChartParameters;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Test\Provisioners\FixtureKindsProvisioner;
use Shipard\Module\Test\Provisioners\FixtureLateProvisioner;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDsUpgradeCommand extends DsUpgradeCommand
{
    /** true = simuluje DS bez katalogu modelů (compiled config bez core.ai.models). */
    public bool $emptyModelCatalog = false;

    /** Režim serveru pro varování vázaná na vývoj (#126 D9). */
    public string $serverMode = 'development';

    public function __construct(
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        private readonly string $modulesPath,
        private readonly string $dsDir,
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

    /** Jak dlouho test čeká na zámek zdroje dat (sekundy). */
    public int $lockTimeout = 0;

    /** Zámek zdroje dat v dočasném adresáři, ne v adresáři běhu serveru. */
    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($dsDir, dirname($this->dsDir) . '/run');
    }

    protected function lockTimeoutSeconds(): int
    {
        return $this->lockTimeout;
    }

    public bool $emptyAiFunctions = false;

    /** Fixture moduly funkce nedeklarují — dvě funkce napevno. */
    protected function loadAiFunctionRegistry(string $dsDir, DataSourceConfig $dsConfig): AiFunctionRegistry
    {
        if ($this->emptyAiFunctions) {
            return AiFunctionRegistry::empty();
        }
        return AiFunctionRegistry::fromArray([
            'mail.extraction' => ['name' => 'Vytěžení', 'tier' => 'balanced', 'defaults' => ['maxTokens' => 32768]],
            'chat.default' => ['name' => 'Chat', 'tier' => 'balanced', 'defaults' => ['maxTokens' => 4096], 'requires' => ['tools']],
        ]);
    }

    /** Fixture moduly typy míst nemají — dva typy napevno. */
    protected function loadPlaceTypes(string $dsDir, DataSourceConfig $dsConfig): array
    {
        return [
            'building' => ['name' => 'Budova', 'level' => 20],
            'room'     => ['name' => 'Místnost', 'level' => 50],
        ];
    }

    /** Fixture moduly katalog nemají — bere se skutečný soubor z repozitáře. */
    protected function loadModelCatalog(string $dsDir, DataSourceConfig $dsConfig): ModelCatalog
    {
        if ($this->emptyModelCatalog) {
            return ModelCatalog::empty();
        }
        $configDir = dirname(__DIR__, 4) . '/modules/core/ai/config';
        return ModelCatalog::fromArray(
            JsoncParser::parseFile($configDir . '/models.jsonc'),
            JsoncParser::parseFile($configDir . '/tiers.jsonc'),
        );
    }
}

class DsUpgradeCommandTest extends TestCase
{
    private string $tempDir;
    private MockObject $dsConfig;
    private MockObject $dsConnection;
    private string $modulesPath;
    private string $dsDir;

    /** @var array<string, string> nastavení zdroje dat jako JSON (mockSettings) */
    private array $settingsKv = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/shpd_upgrade_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);

        $this->modulesPath = $this->tempDir . '/modules';
        $this->dsDir = $this->tempDir . '/ds';

        $this->createFixtures();

        $this->dsConfig = $this->createMock(DataSourceConfig::class);
        $this->dsConfig->method('getModules')->willReturn(['test.unit']);
        $this->dsConfig->method('getName')->willReturn('Test DS');
        $this->dsConfig->method('getId')->willReturn('test-0001-test-0001');
        $this->dsConfig->method('getDatabaseName')->willReturn('test_db');
        $this->dsConfig->method('getDatabaseUser')->willReturn('shpd_test0001');
        $this->dsConfig->method('getDatabasePassword')->willReturn('secret');
        $this->dsConfig->method('getDataSourceDir')->willReturn($this->dsDir);
        $this->dsConfig->method('shouldSkipProvisioning')->willReturn(false);
        $this->dsConfig->method('provisioningMode')->willReturn(ProvisioningMode::Standard);

        $this->dsConnection = $this->createMock(DataSourceConnection::class);

        DsSecretCipher::resetCache();
    }

    protected function tearDown(): void
    {
        DsSecretCipher::resetCache();
        // Fixturová třída je načtená jen v testech provisionerů modulů.
        if (class_exists(FixtureKindsProvisioner::class, false)) {
            FixtureKindsProvisioner::$calls = [];
            FixtureKindsProvisioner::$failWith = null;
        }
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
        $this->rmdirRecursive($this->tempDir);
    }

    private function createFixtures(): void
    {
        // Create module structure
        $moduleDir = $this->modulesPath . '/test/unit';
        mkdir($moduleDir . '/tables', 0755, true);
        mkdir($this->dsDir . '/config/configuration', 0755, true);
        // Krok 0 (migrace tajemství, #126 D4) čte skutečný main.json i když je
        // DataSourceConfig injektovaný — bez tajemství je no-op.
        $this->writeMainJson();

        // module.jsonc
        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id'           => 'test.unit',
            'name'         => 'Test Unit Module',
            'dependencies' => [],
            'tables'       => ['test_unit_items'],
            'extensions'   => [],
            'config'       => [],
        ]));

        // table definition
        file_put_contents($moduleDir . '/tables/test_unit_items.jsonc', json_encode([
            'tableId' => 1,
            'name'    => 'test_unit_items',
            'columns' => [
                [
                    'id'            => 'id',
                    'name'          => 'ID',
                    'type'          => 'int',
                    'primaryKey'    => true,
                    'autoIncrement' => true,
                    'nullable'      => false,
                ],
                [
                    'id'       => 'label',
                    'name'     => 'Label',
                    'type'     => 'varchar',
                    'length'   => 100,
                    'nullable' => false,
                ],
            ],
            'indexes' => [
                [
                    'id'      => 'idx_label',
                    'type'    => 'index',
                    'columns' => [['column' => 'label', 'order' => 'ASC']],
                ],
            ],
        ]));
    }

    /** @param array<string, mixed> $extra */
    private function writeMainJson(array $extra = []): void
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id'            => 'test-0001-test-0001',
            'name'          => 'Test DS',
            'modules'       => ['test.unit'],
            'database_name' => 'test_db',
            'database_user' => 'shpd_test0001',
            'created'       => '2026-10-16T10:00:00+02:00',
        ] + $extra, JSON_PRETTY_PRINT));
    }

    /**
     * Minimal core.mail + core.ai fixture modules (empty tables) — enough
     * to pass the module guard in provisionMailAi(). The real modules
     * are not used so the test doesn't depend on their table definitions.
     */
    private function createAiFixtureModules(): void
    {
        foreach ([
            'core/ai'   => ['id' => 'core.ai', 'dependencies' => []],
            'core/mail' => ['id' => 'core.mail', 'dependencies' => ['core.ai']],
        ] as $dir => $def) {
            $moduleDir = $this->modulesPath . '/' . $dir;
            mkdir($moduleDir, 0755, true);
            file_put_contents($moduleDir . '/module.jsonc', json_encode($def + [
                'name'       => $def['id'],
                'tables'     => [],
                'extensions' => [],
                'config'     => [],
            ]));
        }
    }

    /**
     * Minimal economy.accounting fixture module (empty tables) — enough to
     * pass the module guard in provisionAccountChart() and to gate the
     * [TODO] block of undecided layer C parameters.
     */
    private function createEconomyAccountingFixtureModule(): void
    {
        $moduleDir = $this->modulesPath . '/economy/accounting';
        mkdir($moduleDir, 0755, true);
        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id'           => 'economy.accounting',
            'name'         => 'economy.accounting',
            'dependencies' => [],
            'tables'       => [],
            'extensions'   => [],
            'config'       => [],
        ]));
    }

    private function createProvisioningConfig(array $modules): DataSourceConfig&MockObject
    {
        $dsConfig = $this->createMock(DataSourceConfig::class);
        $dsConfig->method('getModules')->willReturn($modules);
        $dsConfig->method('getName')->willReturn('Test DS');
        $dsConfig->method('getId')->willReturn('test-0001-test-0001');
        $dsConfig->method('getDatabaseName')->willReturn('test_db');
        $dsConfig->method('getDatabaseUser')->willReturn('shpd_test0001');
        $dsConfig->method('getDatabasePassword')->willReturn('secret');
        $dsConfig->method('getDataSourceDir')->willReturn($this->dsDir);
        $dsConfig->method('shouldSkipProvisioning')->willReturn(false);
        $dsConfig->method('provisioningMode')->willReturn(ProvisioningMode::Standard);

        return $dsConfig;
    }

    private function createSkipProvisioningConfig(
        array $modules,
        ProvisioningMode $mode = ProvisioningMode::LegacyImport,
        ?bool $skipFlag = null,
    ): DataSourceConfig&MockObject
    {
        $dsConfig = $this->createMock(DataSourceConfig::class);
        $dsConfig->method('getModules')->willReturn($modules);
        $dsConfig->method('getName')->willReturn('Test DS');
        $dsConfig->method('getId')->willReturn('test-0001-test-0001');
        $dsConfig->method('getDatabaseName')->willReturn('test_db');
        $dsConfig->method('getDatabaseUser')->willReturn('shpd_test0001');
        $dsConfig->method('getDatabasePassword')->willReturn('secret');
        $dsConfig->method('getDataSourceDir')->willReturn($this->dsDir);
        $dsConfig->method('shouldSkipProvisioning')->willReturn(true);
        $dsConfig->method('hasSkipProvisioningFlag')->willReturn($skipFlag ?? $mode === ProvisioningMode::LegacyImport);
        $dsConfig->method('isConversion')->willReturn($mode === ProvisioningMode::Conversion);
        $dsConfig->method('provisioningMode')->willReturn($mode);

        return $dsConfig;
    }

    /** Zdroj dat v režimu převodu (#185 D65). */
    private function createConversionConfig(array $modules, bool $skipFlag = false): DataSourceConfig&MockObject
    {
        return $this->createSkipProvisioningConfig($modules, ProvisioningMode::Conversion, $skipFlag);
    }

    private function createCommandTester(string $serverMode = 'development'): CommandTester
    {
        $command = new TestableDsUpgradeCommand(
            $this->dsConfig,
            $this->dsConnection,
            $this->modulesPath,
            $this->dsDir,
        );
        $command->serverMode = $serverMode;

        $app = new Application();
        $app->add($command);

        return new CommandTester($command);
    }

    // ── Zámek zdroje dat (#178 D5, U2) ──────────────────────────────────────

    private function upgradeLock(): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($this->dsDir, $this->tempDir . '/run');
    }

    public function testUpgradeHoldsTheDataSourceLockAndReleasesIt(): void
    {
        $lock = $this->upgradeLock();
        $heldDuringUpgrade = null;
        $this->dsConnection->method('getTableColumns')->willReturnCallback(
            static function () use ($lock, &$heldDuringUpgrade): array {
                $heldDuringUpgrade = $lock->isHeld();
                return [];
            },
        );
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $this->assertTrue($heldDuringUpgrade, 'upgrade musí běžet pod zámkem zdroje dat');
        $this->assertFalse($lock->isHeld(), 'po upgradu je zámek volný');
        $this->assertStringNotContainsString('Waiting for another upgrade', $tester->getDisplay());
    }

    public function testUpgradeFailsWhenTheLockIsNotReleasedInTime(): void
    {
        // Cizí držitel (jiné otevření souboru = jiný proces): upgrade počká
        // a po vypršení lhůty skončí chybou — databáze se nedotkne.
        mkdir($this->tempDir . '/run', 0755, true);
        $holder = fopen($this->upgradeLock()->path(), 'c');
        $this->assertNotFalse($holder);
        $this->assertTrue(flock($holder, LOCK_EX | LOCK_NB));

        $this->dsConnection->expects($this->never())->method('getTableColumns');
        $this->dsConnection->expects($this->never())->method('executeSQL');

        $command = new TestableDsUpgradeCommand($this->dsConfig, $this->dsConnection, $this->modulesPath, $this->dsDir);
        $command->lockTimeout = 1;
        $tester = new CommandTester($command);
        $startedAt = microtime(true);

        $this->assertSame(Command::FAILURE, $tester->execute([]));

        $this->assertGreaterThanOrEqual(0.9, microtime(true) - $startedAt, 'upgrade na zámek čeká');
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Waiting for another upgrade or module change of this data source to finish', $display);
        $this->assertStringContainsString('is still running', $display);
        $this->assertStringContainsString('Nothing was upgraded', $display);

        fclose($holder);
    }

    public function testUpgradeRunsInsideALockAlreadyHeldByTheProcess(): void
    {
        // `ds-module` drží zámek a volá ds-upgrade ve stejném procesu.
        $outer = $this->upgradeLock();
        $this->assertTrue($outer->tryAcquire());

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        try {
            $this->assertSame(Command::SUCCESS, $this->createCommandTester()->execute([]));
            $this->assertTrue($outer->heldByThisProcess(), 'vnitřní upgrade nesmí zámek vnějšímu držiteli pustit');
        } finally {
            $outer->release();
        }
        $this->assertFalse($outer->isHeld());
    }

    public function testUpgradeWithoutAUsableLockFileFails(): void
    {
        // Adresář běhu nejde založit — bez zámku se neběží.
        file_put_contents($this->tempDir . '/run', '');
        $this->dsConnection->expects($this->never())->method('executeSQL');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::FAILURE, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Cannot take the data source upgrade lock', $display);
        $this->assertStringContainsString('shpd-server fix-permissions', $display);
    }

    // ── Evidence změn modulů (#178 U3) ──────────────────────────────────────

    public function testSuccessfulUpgradeClosesUnfinishedModuleChanges(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturnCallback(
            static fn (string $table): array => $table === ModuleChangeLog::TABLE ? ['id' => 'int(11)'] : [],
        );
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->method('fetchAll')->willReturnCallback(
            static fn (mixed ...$args): array => str_contains((string) $args[0], 'FROM ' . ModuleChangeLog::TABLE)
                ? [['id' => 4, 'state' => 'incomplete'], ['id' => 5, 'state' => 'running']]
                : [],
        );
        $updates = [];
        $this->dsConnection->method('updateWhere')->willReturnCallback(
            static function (string $table, array $data, string $where, mixed ...$params) use (&$updates): void {
                if ($table === ModuleChangeLog::TABLE) {
                    $updates[(int) $params[0]] = $data;
                }
            },
        );

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $this->assertSame([4, 5], array_keys($updates));
        $this->assertArrayHasKey('completed_later', $updates[4]);
        $this->assertArrayNotHasKey('state', $updates[4]);
        // Přerušená změna po zápisu main.json se uzavře jako nedokončená.
        $this->assertSame('incomplete', $updates[5]['state']);
        $this->assertArrayHasKey('completed_later', $updates[5]);
        $this->assertStringContainsString('Closed 2 unfinished module change(s)', $tester->getDisplay());
    }

    public function testUpgradeInsideAModuleChangeDoesNotCloseThatChange(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturnCallback(
            static fn (string $table): array => $table === ModuleChangeLog::TABLE ? ['id' => 'int(11)'] : [],
        );
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->method('fetchAll')->willReturnCallback(
            static fn (mixed ...$args): array => str_contains((string) $args[0], 'FROM ' . ModuleChangeLog::TABLE)
                ? [['id' => 5, 'state' => 'running']]
                : [],
        );
        $this->dsConnection->expects($this->never())->method('updateWhere');

        ModuleChangeLog::holdActive(5);
        try {
            $tester = $this->createCommandTester();
            $this->assertSame(Command::SUCCESS, $tester->execute([]));
        } finally {
            ModuleChangeLog::holdActive(null);
        }
        $this->assertStringNotContainsString('unfinished module change', $tester->getDisplay());
    }

    public function testDataSourceWithoutTheChangesTableUpgradesQuietly(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->expects($this->never())->method('updateWhere');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringNotContainsString('module change', $tester->getDisplay());
    }

    private const string LEGACY_AI_WARNING = '[WARN] main.json ai.useServerConnection is no longer used';

    public function testLegacyServerAiFlagWithoutADataClassWarnsOnADevelopmentServer(): void
    {
        // #126 D9/U8: zaniklý příznak bez explicitní třídy → varování i bez -v;
        // klíč se neodebírá a třída nenastavuje (příznak mohl mít i cíl importu).
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConfig->method('hasLegacyServerAiFlag')->willReturn(true);
        $this->dsConfig->method('hasExplicitDataClass')->willReturn(false);

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString(self::LEGACY_AI_WARNING, $display);
        $this->assertStringContainsString('counts as realCopy (no server AI)', $display);
        $this->assertStringContainsString('shpd-ds ds-class set free', $display);
    }

    public function testLegacyServerAiFlagIsSilentInProduction(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConfig->method('hasLegacyServerAiFlag')->willReturn(true);
        $this->dsConfig->method('hasExplicitDataClass')->willReturn(false);

        $tester = $this->createCommandTester('production');
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringNotContainsString(self::LEGACY_AI_WARNING, $tester->getDisplay());
    }

    public function testLegacyServerAiFlagIsSilentOnceTheDataClassIsExplicit(): void
    {
        // Explicitní třída = vlastník už rozhodl; příznak zmizí s prvním zápisem třídy.
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConfig->method('hasLegacyServerAiFlag')->willReturn(true);
        $this->dsConfig->method('hasExplicitDataClass')->willReturn(true);

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringNotContainsString(self::LEGACY_AI_WARNING, $tester->getDisplay());
    }

    public function testUpgradeCreatesNewTable(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);

        $executedSQLs = [];
        $this->dsConnection->method('executeSQL')
            ->willReturnCallback(function (string $sql) use (&$executedSQLs): void {
                $executedSQLs[] = $sql;
            });

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('[CREATE]', $tester->getDisplay());

        $hasCREATETABLE = false;
        foreach ($executedSQLs as $sql) {
            if (str_contains(strtoupper($sql), 'CREATE TABLE')) {
                $hasCREATETABLE = true;
                break;
            }
        }
        $this->assertTrue($hasCREATETABLE, 'Expected CREATE TABLE SQL to be executed');
    }

    public function testUpgradeAltersExistingTable(): void
    {
        // Simulate table exists with only 'id' column — 'label' is missing
        $this->dsConnection->method('getTableColumns')->willReturn([
            'id' => 'int(11)',
        ]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);

        $executedSQLs = [];
        $this->dsConnection->method('executeSQL')
            ->willReturnCallback(function (string $sql) use (&$executedSQLs): void {
                $executedSQLs[] = $sql;
            });

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('[ALTER]', $tester->getDisplay());
    }

    public function testUpgradeNoChanges(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([
            'id'    => 'int(11)',
            'label' => 'varchar(100)',
        ]);
        $this->dsConnection->method('getTableIndexes')->willReturn(['idx_label']);
        $this->dsConnection->expects($this->never())->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    public function testUpgradeRelaxesUniqueIndexToPlainIndex(): void
    {
        // Definice fixture má `idx_label` jako obyčejný index; DB ho drží
        // jako unikátní → jeden ALTER, který unikátnost uvolní.
        $this->dsConnection->method('getTableColumns')->willReturn([
            'id'    => 'int(11)',
            'label' => 'varchar(100)',
        ]);
        $this->dsConnection->method('getTableIndexes')->willReturn(['idx_label']);
        $this->dsConnection->method('getTableUniqueIndexes')->willReturn(['idx_label']);
        $executed = [];
        $this->dsConnection->method('executeSQL')->willReturnCallback(static function (string $sql) use (&$executed): void {
            $executed[] = $sql;
        });

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('relaxed index: idx_label', $tester->getDisplay());
        $relax = array_values(array_filter($executed, static fn (string $sql): bool => str_contains($sql, 'DROP INDEX')));
        $this->assertCount(1, $relax);
        $this->assertStringContainsString('DROP INDEX `idx_label`, ADD INDEX `idx_label`', $relax[0]);
    }

    public function testUpgradeCreatesWritableDirsWithSpecMode(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([
            'id'    => 'int(11)',
            'label' => 'varchar(100)',
        ]);
        $this->dsConnection->method('getTableIndexes')->willReturn(['idx_label']);

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        clearstatcache();
        foreach (['att', 'branding', 'cache', 'cache/thumbnails', 'cache/oidc'] as $subdir) {
            $dir = $this->dsDir . '/' . $subdir;
            $this->assertDirectoryExists($dir);
            $this->assertSame(0750, fileperms($dir) & 0777, "mode of {$subdir}");
        }
    }

    public function testUpgradeValidationErrorAborts(): void
    {
        // Create a second module with duplicate tableId=1 to trigger validation error
        $moduleDir2 = $this->modulesPath . '/test/extra';
        mkdir($moduleDir2 . '/tables', 0755, true);

        file_put_contents($moduleDir2 . '/module.jsonc', json_encode([
            'id'           => 'test.extra',
            'name'         => 'Test Extra Module',
            'dependencies' => [],
            'tables'       => ['test_extra_things'],
            'extensions'   => [],
            'config'       => [],
        ]));

        file_put_contents($moduleDir2 . '/tables/test_extra_things.jsonc', json_encode([
            'tableId' => 1, // duplicate!
            'name'    => 'test_extra_things',
            'columns' => [
                [
                    'id'            => 'id',
                    'name'          => 'ID',
                    'type'          => 'int',
                    'primaryKey'    => true,
                    'autoIncrement' => true,
                    'nullable'      => false,
                ],
            ],
            'indexes' => [],
        ]));

        // Both modules activated
        $this->dsConfig = $this->createMock(DataSourceConfig::class);
        $this->dsConfig->method('getModules')->willReturn(['test.unit', 'test.extra']);
        $this->dsConfig->method('getName')->willReturn('Test DS');
        $this->dsConfig->method('getId')->willReturn('test-0001-test-0001');
        $this->dsConfig->method('getDatabaseName')->willReturn('test_db');
        $this->dsConfig->method('getDatabaseUser')->willReturn('shpd_test0001');
        $this->dsConfig->method('getDatabasePassword')->willReturn('secret');
        $this->dsConfig->method('getDataSourceDir')->willReturn($this->dsDir);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Duplicate tableId', $tester->getDisplay());
    }

    public function testUpgradeSummaryLine(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression(
            '/Upgrade complete\. \d+ tables? created, \d+ tables? altered, \d+ tables? unchanged\./',
            $display
        );
    }

    public function testUpgradeGeneratesMissingSecretsKey(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $keyFile = $this->dsDir . '/secrets/secrets.key';
        $this->assertFileDoesNotExist($keyFile);

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileExists($keyFile);
        $this->assertSame(0600, fileperms($keyFile) & 0777);
        $this->assertSame(0700, fileperms($this->dsDir . '/secrets') & 0777);
        $this->assertStringContainsString('Created secrets/secrets.key', $tester->getDisplay());
    }

    public function testUpgradeLeavesExistingSecretsKeyAlone(): void
    {
        // Pre-create a key
        DsSecretCipher::generateKey($this->dsDir);
        $keyFile = $this->dsDir . '/secrets/secrets.key';
        $original = file_get_contents($keyFile);
        $originalMtime = filemtime($keyFile);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        clearstatcache();
        sleep(1); // ensure mtime would change if rewritten

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame($original, file_get_contents($keyFile));
        $this->assertSame($originalMtime, filemtime($keyFile));
        $this->assertStringNotContainsString('Created secrets/secrets.key', $tester->getDisplay());
    }

    public function testUpgradeLogsInfoForEncryptedColumnAdd(): void
    {
        // Override the fixture: drop the existing module and create one with an encrypted_text column
        $this->rmdirRecursive($this->modulesPath);
        $moduleDir = $this->modulesPath . '/test/unit';
        mkdir($moduleDir . '/tables', 0755, true);

        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id'           => 'test.unit',
            'name'         => 'Test Unit Module',
            'dependencies' => [],
            'tables'       => ['test_unit_secret'],
            'extensions'   => [],
            'config'       => [],
        ]));

        file_put_contents($moduleDir . '/tables/test_unit_secret.jsonc', json_encode([
            'tableId' => 1,
            'name'    => 'test_unit_secret',
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'primaryKey' => true, 'autoIncrement' => true, 'nullable' => false],
                ['id' => 'api_key', 'name' => 'API key', 'type' => 'encrypted_text', 'nullable' => true],
            ],
            'indexes' => [],
        ]));

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString("[INFO] Adding encrypted_text column 'test_unit_secret.api_key'", $display);
        $this->assertStringContainsString('Application layer must use DsSecretCipher', $display);
    }

    public function testUpgradeWritesCompiledConfig(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $tester->execute([]);

        $this->assertFileExists($this->dsDir . '/config/configuration/compiled.cs.json');
        $this->assertFileExists($this->dsDir . '/config/configuration/compiled.en.json');
        $this->assertFileDoesNotExist($this->dsDir . '/config/configuration/compiled.sk.json');
    }

    public function testUpgradeCompilesConfigForDocumentLanguages(): void
    {
        // Jazyky dokumentů (#90 D29) — tisk čte konfiguraci v jazyce dokladu.
        $moduleDir = $this->modulesPath . '/world/base';
        mkdir($moduleDir . '/config', 0755, true);
        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id'           => 'world.base',
            'name'         => 'world.base',
            'dependencies' => [],
            'tables'       => [],
            'extensions'   => [],
            'config'       => [['id' => 'world.base.documentLanguages', 'file' => 'config/documentLanguages.jsonc']],
        ]));
        file_put_contents($moduleDir . '/config/documentLanguages.jsonc', json_encode([
            'cs' => ['name' => 'Czech', 'name:cs' => 'čeština', 'name:sk' => 'čeština (sk)'],
            'en' => ['name' => 'English'],
            'sk' => ['name' => 'Slovak'],
        ]));
        $this->dsConfig = $this->createProvisioningConfig(['test.unit', 'world.base']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $this->assertStringContainsString('Languages: cs, en, sk', $tester->getDisplay());
        $compiled = json_decode(
            (string) file_get_contents($this->dsDir . '/config/configuration/compiled.sk.json'),
            true,
        );
        $this->assertSame('sk', $compiled['_meta']['language']);
        $this->assertSame('čeština (sk)', $compiled['items']['world.base.documentLanguages']['cs']['name']);
    }

    public function testUpgradeRunsProvisioningByDefault(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringNotContainsString('Provisioning disabled via config', $tester->getDisplay());
    }

    public function testUpgradeSkipsProvisioningWhenConfigured(): void
    {
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Provisioning disabled via config', $display);
        $this->assertStringContainsString('Upgrade complete.', $display);
        // AI pošty už není součástí gatovaného provisioningu — hláška
        // ho nesmí uvádět mezi přeskočenými položkami.
        $this->assertStringNotContainsString('AI analyzer', $display);
        $this->assertStringNotContainsString('mail AI', $display);
    }

    // ── Režim převodu (#185 D65) ────────────────────────────────────────────

    public function testConversionModeReportsItselfInsteadOfTheSkipLine(): void
    {
        $this->dsConfig = $this->createConversionConfig(['test.unit']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('[CONVERSION] Data source is in conversion mode', $display);
        $this->assertStringContainsString('shpd-ds ds-conversion off', $display);
        $this->assertStringNotContainsString('Provisioning disabled via config', $display);
        $this->assertStringNotContainsString('skipProvisioning has no effect', $display);
        $this->assertStringContainsString('Upgrade complete.', $display);
    }

    public function testConversionModeWinsOverSkipProvisioningAndWarns(): void
    {
        $this->dsConfig = $this->createConversionConfig(['test.unit'], skipFlag: true);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('[CONVERSION]', $display);
        $this->assertStringContainsString('[WARN] main.json has both conversion and skipProvisioning', $display);
        $this->assertStringNotContainsString('Provisioning disabled via config', $display);
    }

    public function testImportExceptionsRunUnderSkipProvisioning(): void
    {
        // Protějšek testu níže: pod skipProvisioning účty zakládané natvrdo
        // vznikají (fetchRow → null = žádný neexistuje).
        $this->createEconomyAccountingFixtureModule();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'economy.accounting']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('[CREATE] transit accounts', $display);
        $this->assertStringContainsString('[CREATE] off-balance accounts', $display);
    }

    public function testConversionModeCreatesNoHardWiredAccounts(): void
    {
        // Výjimky importu 1:1 (tranzitní a podrozvahové účty) v režimu
        // převodu neběží — rozvrh včetně systémových účtů založí převod.
        $this->createEconomyAccountingFixtureModule();
        $this->dsConfig = $this->createConversionConfig(['test.unit', 'economy.accounting']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->expects($this->never())->method('insertRow');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('[CONVERSION]', $display);
        $this->assertStringNotContainsString('transit accounts', $display);
        $this->assertStringNotContainsString('off-balance accounts', $display);
        $this->assertStringNotContainsString('clearing', $display);
        $this->assertStringNotContainsString('bound number series', $display);
        $this->assertStringNotContainsString('Provisioning units', $display);
    }

    public function testConversionModeStillProvisionsSystemThings(): void
    {
        // AI, pošta, druhy míst a provisionery modulů nejsou referenční data
        // převodu — běží i v režimu převodu.
        $this->createAiFixtureModules();
        $this->createProvisionersFixtureModule();
        $moduleDir = $this->modulesPath . '/base/places';
        mkdir($moduleDir, 0755, true);
        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id' => 'base.places', 'name' => 'base.places', 'dependencies' => [],
            'tables' => [], 'extensions' => [], 'config' => [],
        ]));
        $this->dsConfig = $this->createConversionConfig(['test.unit', 'core.mail', 'base.places', 'test.provisioners']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('[CONVERSION]', $display);
        $this->assertStringContainsString("[CREATE] AI function 'mail.extraction'", $display);
        $this->assertStringContainsString("[CREATE] connection 'default'", $display);
        $this->assertStringContainsString('[CREATE] place kinds — created: 2, existing: 0', $display);
        $this->assertStringContainsString('[CREATE] fixture kinds — created: 2, existing: 1', $display);
    }

    public function testRecordCodesAreFilledInConversionMode(): void
    {
        $this->createRecordCodeFixtureModules();
        $this->dsConfig = $this->createConversionConfig(['test.unit', 'docs.core', 'economy.codebooks']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $written = new \ArrayObject();
        $this->dsConnection->method('getDibiConnection')->willReturn($this->recordCodeDibi([
            'docs_core_number_series' => [
                ['id' => 1, 'docState' => 40, 'doc_type' => 'invno', 'doc_number_code' => null, 'cash_desk' => null, 'warehouse' => null],
            ],
            'economy_codebooks_vat_registrations' => [],
        ], $written));

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('[CONVERSION]', $display);
        $this->assertStringContainsString('[FILL]   number series codes — filled: 1', $display);
    }

    public function testPlaceKindsProvisionedUnderSkipProvisioning(): void
    {
        // #169 D19: druhy míst nejsou migrovaná data — seed běží i na
        // migrovaném zdroji dat, jinak by na něm nešlo založit žádné místo.
        $moduleDir = $this->modulesPath . '/base/places';
        mkdir($moduleDir, 0755, true);
        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id'           => 'base.places',
            'name'         => 'base.places',
            'dependencies' => [],
            'tables'       => [],
            'extensions'   => [],
            'config'       => [],
        ]));
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'base.places']);

        // fetchRow → null (mock default) = žádný seedový druh neexistuje.
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->expects($this->exactly(2))->method('insertRow');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Provisioning disabled via config', $display);
        $this->assertStringContainsString('[CREATE] place kinds — created: 2, existing: 0', $display);
    }

    /**
     * Modul `test.provisioners` ve stromu testu — třídy jeho provisionerů
     * leží ve fixturách (`tests/Fixtures/modules/test/provisioners`).
     */
    private function createProvisionersFixtureModule(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            dirname(__DIR__, 4) . '/modules',
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        FixtureKindsProvisioner::$calls = [];

        $moduleDir = $this->modulesPath . '/test/provisioners';
        mkdir($moduleDir, 0755, true);
        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id'           => 'test.provisioners',
            'name'         => 'test.provisioners',
            'dependencies' => [],
            'provisioners' => [
                ['class' => FixtureLateProvisioner::class],
                ['class' => FixtureKindsProvisioner::class, 'order' => 10],
            ],
        ]));
    }

    public function testModuleProvisionersRunUnderSkipProvisioning(): void
    {
        // #174 D28: výchozí data modulu nejsou migrovaná data — provisionery
        // deklarované v module.jsonc běží i na migrovaném zdroji dat.
        $this->createProvisionersFixtureModule();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'test.provisioners']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Provisioning disabled via config', $display);
        $this->assertStringContainsString('[CREATE] fixture kinds — created: 2, existing: 1', $display);
        $this->assertStringContainsString('[CREATE] fixture late — created: 1, existing: 0', $display);
        $this->assertStringNotContainsString('fixture extras', $display, 'skupina bez nových záznamů je jen ve verbose výpisu');

        $this->assertSame(
            [FixtureKindsProvisioner::class, FixtureLateProvisioner::class],
            array_column(FixtureKindsProvisioner::$calls, 'class'),
            'pořadí v modulu řídí order, ne pořadí deklarace',
        );
        $context = FixtureKindsProvisioner::$calls[0]['context'];
        $this->assertSame($this->dsConnection, $context->db);
        $this->assertSame($this->dsConfig, $context->dsConfig);
    }

    public function testProvisionerOfInactiveModuleIsNotCalled(): void
    {
        // Modul je ve stromu, ale zdroj dat ho nemá zapnutý.
        $this->createProvisionersFixtureModule();

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([], FixtureKindsProvisioner::$calls);
        $this->assertStringNotContainsString('fixture kinds', $tester->getDisplay());
    }

    public function testFailingModuleProvisionerFailsTheUpgrade(): void
    {
        $this->createProvisionersFixtureModule();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'test.provisioners']);
        FixtureKindsProvisioner::$failWith = 'seed table is missing';

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Module 'test.provisioners': provisioner '" . FixtureKindsProvisioner::class
            . "' failed: seed table is missing",
        );

        $this->createCommandTester()->execute([]);
    }

    public function testMailAiProvisionedUnderSkipProvisioning(): void
    {
        $this->createAiFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'core.mail']);

        // fetchRow → null (mock default) = nic neexistuje, provisioner jde
        // do CREATE větví přes mocked insertRow.
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString("[CREATE] connection 'default'", $display);
        $this->assertStringContainsString('ai-backend-set-key', $display);
        $this->assertStringContainsString("[CREATE] profile 'czech_general'", $display);
        $this->assertStringContainsString('Provisioning disabled via config', $display);
        // Uživatel _ai_analyzer se nezakládá (#85 D21); čistý DS — nikdo
        // k deaktivaci (getAffectedRows → 0), legacy profil neexistuje.
        $this->assertStringNotContainsString("user '_ai_analyzer'", $display);
        $this->assertStringNotContainsString('[DEACTIVATE]', $display);
        $this->assertStringNotContainsString('[RENAME]', $display);
    }

    public function testAiFunctionsProvisionedUnderSkipProvisioning(): void
    {
        $this->createAiFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'core.mail']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        // fetchAll → [] (mock default) = žádný řádek funkce, oba se založí.

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString("[CREATE] AI function 'mail.extraction'", $display);
        $this->assertStringContainsString("[CREATE] AI function 'chat.default'", $display);
        // AI funkce před AI poštou (převod ladění je potřebuje).
        $this->assertLessThan(strpos($display, "[CREATE] connection 'default'"), strpos($display, "[CREATE] AI function 'mail.extraction'"));
    }

    public function testAiFunctionsWithoutDeclarationsWarnAndSkip(): void
    {
        $this->createAiFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'core.mail']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $command = new TestableDsUpgradeCommand($this->dsConfig, $this->dsConnection, $this->modulesPath, $this->dsDir);
        $command->emptyAiFunctions = true;
        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('[WARN]   AI function declarations unavailable (cfgItem core.ai.functions)', $display);
        $this->assertStringNotContainsString('[CREATE] AI function', $display);
    }

    public function testMailAiWithoutModelCatalogWarnsButStillCreatesConnectionAndProfile(): void
    {
        $this->createAiFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'core.mail']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $command = new TestableDsUpgradeCommand($this->dsConfig, $this->dsConnection, $this->modulesPath, $this->dsDir);
        $command->emptyModelCatalog = true;
        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        // Připojení model nenese (D39) a profil ho nepotřebuje — bez katalogu
        // se jen nepřepisují vyřazené modely, [WARN] ukáže na cfgItem.
        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('[WARN]   model catalog unavailable (cfgItem core.ai.models)', $display);
        $this->assertStringContainsString("[CREATE] connection 'default'", $display);
        $this->assertStringContainsString("[CREATE] profile 'czech_general'", $display);
        $this->assertStringNotContainsString('[SKIP]   connection', $display);
    }

    public function testAiLegacyConversionIsReportedAndFinishedAfterMailAi(): void
    {
        $this->createAiFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'core.mail']);
        $this->dsConnection->method('getTableColumns')->willReturnCallback(static fn (string $table): array => $table === 'core_ai_backends'
            ? ['model' => 'varchar(100)', 'thinking' => 'char(15)', 'effort' => 'char(10)', 'max_tokens' => 'int', 'temperature' => 'decimal']
            : []);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        // fetchRow: připojení 'default' existuje (id 1), profil existuje (id 3);
        // výchozí připojení se značkou a thinking adaptive (pravidlo 3).
        $this->dsConnection->method('fetchRow')->willReturnCallback(static fn (string $sql, mixed ...$args): ?array => match (true) {
            str_contains($sql, 'is_default = %i AND model IS NOT NULL') => ['id' => 1, 'backend_id' => 'default', 'thinking' => 'adaptive', 'effort' => 'auto'],
            str_contains($sql, 'WHERE backend_id = %s') => ['id' => 1],
            str_contains($sql, 'WHERE profile_id = %s') => ['id' => 3, 'prompt_version' => 'v9.9.9'],
            default => null,
        });
        $this->dsConnection->method('fetchAll')->willReturnCallback(static fn (string $sql): array => match (true) {
            str_contains($sql, 'JOIN core_ai_backends') => [[
                'id' => 3, 'profile_id' => 'czech_general', 'backend' => 1, 'model' => null, 'thinking' => 'default', 'effort' => 'default',
                'max_tokens' => 0, 'backend_id' => 'default', 'is_default' => 1, 'backend_model' => 'claude-sonnet-4-6',
                'backend_thinking' => 'adaptive', 'backend_effort' => 'auto', 'backend_max_tokens' => 4096,
            ]],
            str_contains($sql, 'SELECT id, function_id, thinking, effort FROM') => [
                ['id' => 1, 'function_id' => 'mail.extraction', 'thinking' => 'default', 'effort' => 'default'],
                ['id' => 2, 'function_id' => 'chat.default', 'thinking' => 'default', 'effort' => 'default'],
            ],
            str_contains($sql, 'SELECT id, backend_id FROM core_ai_backends WHERE model IS NOT NULL') => [['id' => 1, 'backend_id' => 'default']],
            str_contains($sql, 'SELECT function_id FROM') => [['function_id' => 'mail.extraction'], ['function_id' => 'chat.default']],
            default => [],
        });

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString("[CONVERT] AI function 'mail.extraction': thinking adaptive (from default connection 'default')", $display);
        $this->assertStringContainsString("[CONVERT] AI function 'chat.default': thinking adaptive (from default connection 'default')", $display);
        $this->assertStringContainsString("[CONVERT] profile 'czech_general': model claude-sonnet-4-6 (from connection 'default'); thinking adaptive (from connection 'default'); connection 'default' is the default → by function", $display);
        $this->assertStringContainsString("[NOTE]   profile 'czech_general': extraction max_tokens 4096 (connection 'default') → 32768", $display);
        $this->assertStringContainsString("[CONVERT] connection 'default': legacy model and tuning cleared", $display);
        // Značka až po převodu profilů.
        $this->assertLessThan(strpos($display, "[CONVERT] connection 'default'"), strpos($display, "[CONVERT] profile 'czech_general'"));
    }

    public function testMailAiDeactivatesLegacyAnalyzerUserOnlyWhenSomethingChanged(): void
    {
        $this->createAiFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'core.mail']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        // getAffectedRows: 1. rename, 2. queue fix, 3. API klíče, 4. uživatel
        $this->dsConnection->method('getAffectedRows')->willReturnOnConsecutiveCalls(0, 0, 2, 1);

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString(
            "[DEACTIVATE] user '_ai_analyzer' (1 user, 2 API key(s)) — external analyzer retired",
            $tester->getDisplay(),
        );
    }

    public function testPreprocessRulesProvisionedUnderSkipProvisioning(): void
    {
        $this->createAiFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'core.mail']);

        // fetchRow → null = katalog se zakládá celý; běží i pod skipProvisioning.
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString("[CREATE] preprocess rule 'bolt-invoice-link'", $display);
        $this->assertStringContainsString("[CREATE] preprocess rule 'apple-invoice-body'", $display);
        $this->assertStringContainsString('Provisioning disabled via config', $display);
    }

    public function testMailAiRenamesLegacyProfile(): void
    {
        $this->createAiFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'core.mail']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        // getAffectedRows: 1. rename legacy profilu, 2. queue fix, 3.–4. deaktivace _ai_analyzer
        $this->dsConnection->method('getAffectedRows')->willReturnOnConsecutiveCalls(1, 0, 0, 0);

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString(
            "[RENAME] profile 'czech_invoices' → 'czech_general'",
            $tester->getDisplay(),
        );
    }

    public function testMailAiSkippedWithoutMailModule(): void
    {
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit']);

        // Bez fixture core.mail/core.ai — guard musí vrátit před prvním
        // SQL na mail/ai tabulky.
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->expects($this->never())->method('fetchRow');
        $this->dsConnection->expects($this->never())->method('insertRow');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringNotContainsString('_ai_analyzer', $tester->getDisplay());
        $this->assertStringNotContainsString('preprocess rule', $tester->getDisplay());
    }

    public function testUndecidedAccountChartSkipsSeedAndReportsTodo(): void
    {
        $this->createEconomyAccountingFixtureModule();
        $this->dsConfig = $this->createProvisioningConfig(['test.unit', 'economy.accounting']);

        // fetchSingle → null (mock default) = žádný settings klíč = nerozhodnuto.
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('economy.accountChart není rozhodnuto', $display);
        $this->assertStringContainsString('[TODO] Nerozhodnuté parametry', $display);
        $this->assertStringContainsString('ds-setting set economy.accountChart default', $display);
        // Druh a doplňování jsou dva parametry (#185 D90) — ptá se na oba.
        $this->assertStringContainsString('ds-setting set economy.accountChartSeed true', $display);
        $this->assertStringNotContainsString('[CONVERT] account chart settings', $display);
        // economy.codebooks není aktivní — jeho parametr do [TODO] nepatří.
        $this->assertStringNotContainsString('economy.fiscalYearStartMonth', $display);
    }

    /**
     * Minimal economy.codebooks fixture module (empty tables) — enough to
     * pass the module guards in provisionFiscalYears()/provisionVatPeriods()
     * and to gate its layer C parameters in the [TODO] block.
     */
    private function createEconomyCodebooksFixtureModule(): void
    {
        $moduleDir = $this->modulesPath . '/economy/codebooks';
        mkdir($moduleDir, 0755, true);
        file_put_contents($moduleDir . '/module.jsonc', json_encode([
            'id'           => 'economy.codebooks',
            'name'         => 'economy.codebooks',
            'dependencies' => [],
            'tables'       => [],
            'extensions'   => [],
            'config'       => [],
        ]));
    }

    public function testUndecidedCodebooksParamsReportedAsTodo(): void
    {
        // Fixture modul s id economy.codebooks — gate pro fiscalYearStartMonth,
        // vatAgenda a homeCurrency v [TODO] výpisu (SPECS se iterují celé).
        $this->createEconomyCodebooksFixtureModule();
        $this->dsConfig = $this->createProvisioningConfig(['test.unit', 'economy.codebooks']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('[TODO] Nerozhodnuté parametry', $display);
        $this->assertStringContainsString('ds-setting set economy.fiscalYearStartMonth 1', $display);
        $this->assertStringContainsString('ds-setting set economy.vatAgenda true', $display);
        $this->assertStringContainsString('ds-setting set economy.homeCurrency czk', $display);
        // economy.accounting není aktivní — jeho parametr do [TODO] nepatří.
        $this->assertStringNotContainsString('economy.accountChart', $display);
    }

    // ── Gate fiskálních roků — oba klíče (ds-setup Task 04) ──────────────────

    public function testFiscalYearsSkippedWhenHomeCurrencyUndecided(): void
    {
        $this->createEconomyCodebooksFixtureModule();
        $this->dsConfig = $this->createProvisioningConfig(['test.unit', 'economy.codebooks']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->method('fetchSingle')->willReturnCallback(
            static fn(mixed ...$args): mixed => ($args[1] ?? null) === 'economy.fiscalYearStartMonth' ? '1' : null,
        );
        $insertedYears = $this->captureFiscalYearInserts();

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        // [SKIP] jmenuje právě chybějící klíč — rozhodnutý měsíc v něm není.
        $this->assertStringContainsString('[SKIP] economy.homeCurrency není rozhodnuto', $display);
        $this->assertStringNotContainsString('economy.fiscalYearStartMonth není rozhodnuto', $display);
        $this->assertSame([], $insertedYears->rows);
    }

    public function testFiscalYearsSkippedWhenStartMonthUndecided(): void
    {
        $this->createEconomyCodebooksFixtureModule();
        $this->dsConfig = $this->createProvisioningConfig(['test.unit', 'economy.codebooks']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->method('fetchSingle')->willReturnCallback(
            static fn(mixed ...$args): mixed => ($args[1] ?? null) === 'economy.homeCurrency' ? '"eur"' : null,
        );
        $insertedYears = $this->captureFiscalYearInserts();

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString(
            '[SKIP] economy.fiscalYearStartMonth není rozhodnuto',
            $tester->getDisplay(),
        );
        $this->assertSame([], $insertedYears->rows);
    }

    public function testFiscalYearsSeededWithDecidedCurrency(): void
    {
        $this->createEconomyCodebooksFixtureModule();
        $this->dsConfig = $this->createProvisioningConfig(['test.unit', 'economy.codebooks']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->method('fetchSingle')->willReturnCallback(
            static fn(mixed ...$args): mixed => match ($args[1] ?? null) {
                'economy.fiscalYearStartMonth' => '1',
                'economy.homeCurrency'         => '"eur"',
                default                        => null,
            },
        );
        $insertedYears = $this->captureFiscalYearInserts();

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringNotContainsString('fiskální roky se neseedují', $tester->getDisplay());
        // Čerstvý zdroj dat dostane běžný i následující rok hned prvním během.
        $this->assertCount(2, $insertedYears->rows);
        foreach ($insertedYears->rows as $row) {
            $this->assertSame('eur', $row['currency']);
        }
    }

    /**
     * Zachytí insertRow do economy_codebooks_fiscal_years (ostatní tabulky
     * ignoruje — ReportPeriodsProvisioner apod. běží ve stejném průchodu).
     *
     * @return object{rows: list<array<string, mixed>>}
     */
    private function captureFiscalYearInserts(): object
    {
        $captured = new class {
            /** @var list<array<string, mixed>> */
            public array $rows = [];
        };
        $this->dsConnection->method('insertRow')->willReturnCallback(
            static function (string $table, array $row) use ($captured): int {
                if ($table === 'economy_codebooks_fiscal_years') {
                    $captured->rows[] = $row;
                }
                return 1;
            },
        );
        return $captured;
    }

    public function testDecidedAccountChartDoesNotReportTodo(): void
    {
        $this->createEconomyAccountingFixtureModule();
        $this->dsConfig = $this->createProvisioningConfig(['test.unit', 'economy.accounting']);

        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->dsConnection->method('fetchSingle')->willReturnCallback(
            fn(mixed ...$args): mixed => ($args[1] ?? null) === 'economy.accountChart' ? '"default"' : null,
        );

        $tester = $this->createCommandTester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringNotContainsString('není rozhodnuto', $display);
        $this->assertStringNotContainsString('[TODO]', $display);
        // Seed drží provisioner vedle sebe v modulu (#185 D84) — fixture modul
        // ho mít nemusí a osnova se doplní.
        $this->assertStringContainsString('[CREATE] account chart — created:', $display);
        // Zdroj dat z doby před rozdělením (#185 D90): druh bez doplňování
        // dostane doplňování Ano — chová se jako dosud.
        $this->assertStringContainsString('[CONVERT] account chart settings: economy.accountChartSeed = true', $display);
    }

    // ── Druh osnovy × doplňování výchozí osnovy (#185 D90) ──────────────────

    /**
     * Nastavení zdroje dat v paměti — čtení i zápis `SettingsStore`.
     *
     * @param array<string, mixed> $settings
     */
    private function mockSettings(array $settings): void
    {
        $this->settingsKv = array_map(static fn(mixed $value): string => (string) json_encode($value), $settings);
        $this->dsConnection->method('fetchSingle')->willReturnCallback(
            fn(mixed ...$args): mixed => str_contains((string) $args[0], 'core_system_settings')
                ? ($this->settingsKv[(string) ($args[1] ?? '')] ?? null)
                : null,
        );
        $this->dsConnection->method('execute')->willReturnCallback(function (mixed ...$args): void {
            if (str_contains((string) $args[0], 'core_system_settings')) {
                $this->settingsKv[(string) $args[1]] = (string) $args[2];
            }
        });
    }

    private function runUpgradeWithAccounting(array $settings, ?DataSourceConfig $dsConfig = null): string
    {
        $this->createEconomyAccountingFixtureModule();
        $this->dsConfig = $dsConfig ?? $this->createProvisioningConfig(['test.unit', 'economy.accounting']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->mockSettings($settings);

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));
        return $tester->getDisplay();
    }

    public function testLegacyNoneBecomesDefaultWithoutSeeding(): void
    {
        $display = $this->runUpgradeWithAccounting(['economy.accountChart' => 'none']);

        $this->assertStringContainsString(
            '[CONVERT] account chart settings: economy.accountChart = default, economy.accountChartSeed = false',
            $display,
        );
        $this->assertSame('"default"', $this->settingsKv['economy.accountChart']);
        $this->assertSame('false', $this->settingsKv['economy.accountChartSeed']);
        // Vlastní rozvrh zůstává vlastní — výchozí osnova se nedoplní.
        $this->assertStringContainsString('economy.accountChartSeed=false', $display);
        $this->assertStringNotContainsString('Account chart seed file not found', $display);
        $this->assertStringNotContainsString('[TODO]', $display);
    }

    public function testSeedingSwitchedOffSeedsNothing(): void
    {
        $display = $this->runUpgradeWithAccounting([
            'economy.accountChart'     => 'npo',
            'economy.accountChartSeed' => false,
        ]);

        $this->assertStringNotContainsString('[CONVERT] account chart settings', $display);
        $this->assertStringContainsString('economy.accountChartSeed=false', $display);
        $this->assertStringNotContainsString('Account chart seed file not found', $display);
        $this->assertStringNotContainsString('[TODO]', $display);
    }

    public function testUndecidedSeedingOnAConvertedSourceSeedsNothingAndReportsTodo(): void
    {
        // Zdroj dat už převodem prošel (značka) a druh padl až potom:
        // chybějící doplňování je nerozhodnuto, ne „ano“ (D2, D6).
        $display = $this->runUpgradeWithAccounting([
            'economy.accountChart'                   => 'default',
            AccountChartParameters::CONVERTED_MARKER => true,
        ]);

        $this->assertStringNotContainsString('[CONVERT] account chart settings', $display);
        $this->assertArrayNotHasKey('economy.accountChartSeed', $this->settingsKv);
        $this->assertStringContainsString('economy.accountChartSeed není rozhodnuto', $display);
        $this->assertStringNotContainsString('Account chart seed file not found', $display);
        $this->assertStringContainsString('ds-setting set economy.accountChartSeed true', $display);
        $this->assertStringNotContainsString('ds-setting set economy.accountChart default', $display);
    }

    public function testSecondRunConvertsNothing(): void
    {
        $this->runUpgradeWithAccounting(['economy.accountChart' => 'none']);
        $stored = $this->settingsKv;

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $this->assertStringNotContainsString('[CONVERT] account chart settings', $tester->getDisplay());
        $this->assertSame($stored, $this->settingsKv);
    }

    /** @return array<string, array{ProvisioningMode}> */
    public static function modesWithoutProvisioning(): array
    {
        return [
            'skipProvisioning' => [ProvisioningMode::LegacyImport],
            'režim převodu'    => [ProvisioningMode::Conversion],
        ];
    }

    #[DataProvider('modesWithoutProvisioning')]
    public function testAccountChartSettingsAreConvertedInEveryMode(ProvisioningMode $mode): void
    {
        // Jsou to nastavení, ne výchozí data — krok běží v každém režimu.
        $display = $this->runUpgradeWithAccounting(
            ['economy.accountChart' => 'none'],
            $this->createSkipProvisioningConfig(['test.unit', 'economy.accounting'], $mode),
        );

        $this->assertStringContainsString('[CONVERT] account chart settings', $display);
        $this->assertSame('"default"', $this->settingsKv['economy.accountChart']);
        $this->assertSame('false', $this->settingsKv['economy.accountChartSeed']);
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

    // ── krok 0: tajemství z main.json do secrets/ (#126 D4) ────────────────

    public function testStepZeroMovesSecretsBeforeAnythingElse(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->writeMainJson([
            'database_password' => 'db-pw-fake',
            'mail' => ['relay' => ['host' => 'smtp.example', 'username' => 'u', 'password' => 'relay-pw-fake']],
            'auth' => ['providers' => [['id' => 'shipard-id', 'issuer' => 'https://idp.example', 'clientId' => 'c', 'clientSecret' => 'oidc-fake']]],
        ]);

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $info = '[INFO] Moved 3 secret(s) from config/main.json to secrets/: db.password, mail-relay.password, oidc-shipard-id.client-secret';
        $this->assertStringContainsString($info, $display);
        // Před krokem 1.5 (secrets.key) i vším ostatním.
        $this->assertLessThan(strpos($display, 'Created secrets/secrets.key'), strpos($display, $info));
        $this->assertStringNotContainsString('fake', $display);

        $this->assertSame('db-pw-fake', file_get_contents($this->dsDir . '/secrets/db.password'));
        $this->assertSame('relay-pw-fake', file_get_contents($this->dsDir . '/secrets/mail-relay.password'));
        $this->assertSame('oidc-fake', file_get_contents($this->dsDir . '/secrets/oidc-shipard-id.client-secret'));
        $config = json_decode((string) file_get_contents($this->dsDir . '/config/main.json'), true);
        $this->assertArrayNotHasKey('database_password', $config);
        $this->assertArrayNotHasKey('password', $config['mail']['relay']);
        $this->assertArrayNotHasKey('clientSecret', $config['auth']['providers'][0]);
    }

    public function testStepZeroIsSilentWithoutSecretsInMainJson(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringNotContainsString('Moved', $tester->getDisplay());
        $this->assertFileDoesNotExist($this->dsDir . '/secrets/db.password');
    }

    public function testStepZeroWarningsAreShownWithoutVerbose(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->writeMainJson(['database_password' => 'db-pw-fake']);
        mkdir($this->dsDir . '/secrets', 0700);
        file_put_contents($this->dsDir . '/secrets/db.password', 'older-fake');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('[WARN] secrets/db.password had a different value', $tester->getDisplay());
        $this->assertSame('db-pw-fake', file_get_contents($this->dsDir . '/secrets/db.password'));
    }

    public function testStepZeroFailureStopsTheUpgradeBeforeTheDatabase(): void
    {
        $this->dsConnection->expects($this->never())->method('executeSQL');
        file_put_contents($this->dsDir . '/config/main.json', '{not json');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('[ERROR] Secrets migration failed: invalid JSON', $tester->getDisplay());
        $this->assertSame('{not json', file_get_contents($this->dsDir . '/config/main.json'));
    }

    // ── krok 0: starší zápis režimu převodu (#56 D11, U3) ───────────────────

    public function testStepZeroRewritesTheLegacyConversionKeyOnce(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        $this->writeMainJson(['conversion' => true, 'enableReset' => true]);
        $info = '[INFO] config/main.json: "conversion": true rewritten to "operatingMode": "conversion"';

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString($info, $tester->getDisplay());

        $config = json_decode((string) file_get_contents($this->dsDir . '/config/main.json'), true);
        $this->assertSame('conversion', $config['operatingMode']);
        $this->assertArrayNotHasKey('conversion', $config);
        $this->assertArrayNotHasKey('enableReset', $config);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $config['operatingModeChanged']);

        // Podruhé nic nemění — ani čas změny, ani soubor.
        $before = (string) file_get_contents($this->dsDir . '/config/main.json');
        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringNotContainsString('rewritten to', $tester->getDisplay());
        $this->assertSame($before, file_get_contents($this->dsDir . '/config/main.json'));
    }

    public function testStepZeroLeavesEnableResetWithoutTheConversionModeAlone(): void
    {
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $this->dsConnection->method('executeSQL');
        // enableReset se na zkušební režim nepřevádí (U7).
        $this->writeMainJson(['enableReset' => true]);
        $before = (string) file_get_contents($this->dsDir . '/config/main.json');

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringNotContainsString('rewritten to', $tester->getDisplay());
        $this->assertSame($before, file_get_contents($this->dsDir . '/config/main.json'));
    }

    // ── kódy řad a registrací DPH (#166 D16, D17) ───────────────────────────

    /** Fixture moduly docs.core a economy.codebooks bez tabulek — stačí na aktivní modul. */
    private function createRecordCodeFixtureModules(): void
    {
        foreach (['docs/core' => 'docs.core', 'economy/codebooks' => 'economy.codebooks'] as $dir => $id) {
            $moduleDir = $this->modulesPath . '/' . $dir;
            mkdir($moduleDir, 0755, true);
            file_put_contents($moduleDir . '/module.jsonc', json_encode([
                'id' => $id, 'name' => $id, 'dependencies' => [], 'tables' => [], 'extensions' => [], 'config' => [],
            ]));
        }
    }

    /**
     * Dibi spojení pro doplnění kódů: `$missing` = řádky bez kódu per tabulka.
     *
     * @param array<string, list<array<string, mixed>>> $missing
     * @param \ArrayObject<int, array{0: string, 1: string}> $written tabulka + zapsaný kód
     */
    private function recordCodeDibi(array $missing, \ArrayObject $written): \Dibi\Connection
    {
        $dibi = $this->createMock(\Dibi\Connection::class);
        $dibi->method('fetchAll')->willReturnCallback(static function (string $sql, mixed ...$args) use ($missing): array {
            if (!str_contains($sql, '[code] IS NULL OR')) {
                return [];
            }
            return array_map(static fn(array $row): \Dibi\Row => new \Dibi\Row($row), $missing[(string) $args[0]] ?? []);
        });
        $dibi->method('fetch')->willReturn(new \Dibi\Row(['first_id' => 1]));
        $dibi->method('update')->willReturnCallback(function (string $table, iterable $values) use ($written): \Dibi\Fluent {
            $written[] = [$table, (string) [...$values]['code']];
            $fluent = $this->createMock(\Dibi\Fluent::class);
            $fluent->method('__call')->willReturnSelf();
            return $fluent;
        });
        $dibi->method('getAffectedRows')->willReturn(1);
        return $dibi;
    }

    public function testRecordCodesAreFilledUnderSkipProvisioning(): void
    {
        $this->createRecordCodeFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'docs.core', 'economy.codebooks']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $written = new \ArrayObject();
        $this->dsConnection->method('getDibiConnection')->willReturn($this->recordCodeDibi([
            'docs_core_number_series' => [
                ['id' => 1, 'docState' => 40, 'doc_type' => 'invno', 'doc_number_code' => null, 'cash_desk' => null, 'warehouse' => null],
            ],
            'economy_codebooks_vat_registrations' => [
                ['id' => 1, 'docState' => 40, 'country' => 'cz'],
            ],
        ], $written));

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Provisioning disabled via config', $display);
        $this->assertStringContainsString('[FILL]   number series codes — filled: 1', $display);
        $this->assertStringContainsString('[FILL]   VAT registration codes — filled: 1', $display);
        $this->assertSame([
            ['docs_core_number_series', 'invno'],
            ['economy_codebooks_vat_registrations', 'cz'],
        ], $written->getArrayCopy());
    }

    public function testRecordCodesAreSilentWhenNothingIsMissing(): void
    {
        $this->createRecordCodeFixtureModules();
        $this->dsConfig = $this->createSkipProvisioningConfig(['test.unit', 'docs.core', 'economy.codebooks']);
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $written = new \ArrayObject();
        $this->dsConnection->method('getDibiConnection')->willReturn($this->recordCodeDibi([], $written));

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $this->assertStringNotContainsString('[FILL]', $tester->getDisplay());
        $this->assertCount(0, $written);
    }

    public function testRecordCodesAreSkippedWithoutTheirModules(): void
    {
        // Bez docs.core a economy.codebooks tabulky nejsou — žádný dotaz.
        $this->dsConnection->method('getTableColumns')->willReturn([]);
        $this->dsConnection->method('getTableIndexes')->willReturn([]);
        $dibi = $this->createMock(\Dibi\Connection::class);
        $dibi->expects($this->never())->method('fetchAll');
        $this->dsConnection->method('getDibiConnection')->willReturn($dibi);

        $tester = $this->createCommandTester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
    }
}
