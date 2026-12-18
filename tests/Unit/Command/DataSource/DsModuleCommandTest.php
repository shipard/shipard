<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsModuleCommand;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleChange;
use Shipard\Core\Module\ModuleChangeLog;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModulePolicy;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Shipard\Tests\Fixtures\Core\Module\InMemoryModuleChangesDb;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDsModuleCommand extends DsModuleCommand
{
    public int $upgradeResult = Command::SUCCESS;
    public int $upgradeCalls = 0;
    /** Verbosity výstupu, se kterou byl upgrade zavolán. */
    public ?int $upgradeVerbosity = null;
    /** Seznam `modules` v main.json ve chvíli, kdy upgrade běžel. */
    public ?array $modulesAtUpgrade = null;

    /** @param list<string> $roots */
    public function __construct(private readonly string $dsDir, private readonly array $roots)
    {
        parent::__construct();
    }

    protected function getDataSourceDir(): string
    {
        return $this->dsDir;
    }

    protected function getModulePathResolver(): ModulePathResolver
    {
        return new ModulePathResolver($this->roots);
    }

    /**
     * Politika modulů serveru — nikdy ze server.json stroje. Výchozí: moduly
     * z dalšího kořene povolené všem (testy ostatních pravidel).
     *
     * @var array<string, list<string>>
     */
    public array $allow = ['custacme.reporting' => ['*'], 'custacme.addon' => ['*']];

    protected function getModulePolicy(): ModulePolicy
    {
        return ModulePolicy::fromArray(['allow' => $this->allow]);
    }

    /** Zámek zdroje dat v dočasném adresáři, ne v adresáři běhu serveru. */
    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($dsDir, dirname($this->dsDir) . '/run');
    }

    /** Evidence změn nad in-memory databází; `null` = zdroj dat tabulku nemá. */
    public ?InMemoryModuleChangesDb $changesDb = null;

    protected function createChangeLog(DataSourceConfig $config): ?ModuleChangeLog
    {
        return $this->changesDb === null ? null : new ModuleChangeLog($this->changesDb);
    }

    /** Kontext kontrol před vypnutím bez databáze; `null` = kontext nejde sestavit. */
    public ?DataSourceConnection $checksDb = null;
    public ?string $checkContextLanguage = null;

    protected function createDisableCheckContext(DataSourceConfig $config, string $dsDir): ModuleDisableCheckContext
    {
        if ($this->checksDb === null) {
            throw new \RuntimeException('database is not reachable');
        }
        $context = new ModuleDisableCheckContext($this->checksDb, $config, null, 'en');
        $this->checkContextLanguage = $context->language;
        return $context;
    }

    /** Test nesahá na log aplikace. */
    protected function configureLogging(DataSourceConfig $config, string $context): void
    {
    }

    public int $lockTimeout = 0;

    protected function lockTimeoutSeconds(): int
    {
        return $this->lockTimeout;
    }

    /** Držel příkaz zámek zdroje dat ve chvíli, kdy upgrade běžel? */
    public ?bool $lockHeldAtUpgrade = null;

    /** Zavolá se ve chvíli, kdy upgrade běží. */
    public ?\Closure $onUpgrade = null;

    protected function runUpgrade(OutputInterface $output): int
    {
        if ($this->onUpgrade !== null) {
            ($this->onUpgrade)();
        }
        $this->lockHeldAtUpgrade = $this->createUpgradeLock($this->dsDir)->heldByThisProcess();
        $this->upgradeCalls++;
        $this->upgradeVerbosity = $output->getVerbosity();
        $raw = json_decode((string) file_get_contents($this->dsDir . '/config/main.json'), true);
        $this->modulesAtUpgrade = $raw['modules'] ?? null;
        $output->writeln('[upgrade ran]');
        return $this->upgradeResult;
    }
}

/**
 * `shpd-ds ds-module` (#170 D5, U1, U2): přehled modulů, zapnutí doplňku
 * a modulu z dalšího kořene, vypnutí přímo zapnutého modulu. Moduly jsou
 * z dočasných kořenů, `ds-upgrade` je šev.
 */
class DsModuleCommandTest extends TestCase
{
    private string $tmpDir;
    private string $dsDir;
    private string $mainRoot;
    private string $extraRoot;
    private TestableDsModuleCommand $command;
    private InMemoryModuleChangesDb $changesDb;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd-ds-module-cmd-' . uniqid();
        $this->dsDir = $this->tmpDir . '/ds';
        $this->mainRoot = $this->tmpDir . '/modules';
        $this->extraRoot = $this->tmpDir . '/extra';
        $this->changesDb = InMemoryModuleChangesDb::create();
        mkdir($this->dsDir . '/config', 0755, true);
        ErrorLogger::resetForTesting();
        ErrorLogger::setLogPath($this->tmpDir . '/shipard.log');
        mkdir($this->mainRoot, 0755, true);
        mkdir($this->extraRoot, 0755, true);

        $this->makeModule($this->mainRoot, 'install.base', ['core.system'], name: 'Base installation');
        $this->makeModule($this->mainRoot, 'install.hosting', ['core.system']);
        $this->makeModule($this->mainRoot, 'core.system');
        $this->makeModule($this->mainRoot, 'core.mail', ['core.system']);
        $this->makeModule($this->mainRoot, 'facility.core', ['core.system'], addon: true, name: 'Facility management');
        $this->makeModule($this->mainRoot, 'facility.rooms', ['facility.core'], addon: true, name: 'Rooms');
        $this->makeModule($this->mainRoot, 'facility.broken', ['nope.missing'], addon: true);
        $this->makeModule($this->extraRoot, 'custacme.reporting', ['core.system'], name: 'Acme reporting');
        $this->makeModule($this->extraRoot, 'custacme.addon', [], addon: true, name: 'Acme add-on');
        $this->makeModule($this->extraRoot, 'install.acme', ['core.system']);
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        ModuleChangeLog::holdActive(null);
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
        $this->rrmdir($this->tmpDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * @param list<string> $dependencies
     * @param list<string> $checks kontroly před vypnutím — fixturové třídy
     *     z `tests/Fixtures/modules/test/disableChecks`
     */
    private function makeModule(string $root, string $id, array $dependencies = [], bool $addon = false, ?string $name = null, array $checks = [], ?string $offer = null): void
    {
        [$group, $module] = explode('.', $id);
        $dir = $root . '/' . $group . '/' . $module;
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode(
            ['id' => $id, 'name' => $name ?? $id, 'dependencies' => $dependencies]
            + ($addon ? ['kind' => 'addon'] : [])
            + ($offer === null ? [] : ['offer' => $offer])
            + ($checks === [] ? [] : ['disableChecks' => array_map(
                static fn (string $class): array => ['class' => 'Shipard\\Module\\Test\\DisableChecks\\' . $class],
                $checks,
            )]),
        ));
    }

    /** Doplňky s kontrolami před vypnutím (fixturové třídy) do hlavního kořene. */
    private function makeCheckedModules(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            dirname(__DIR__, 4) . '/modules',
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        $this->makeModule($this->mainRoot, 'facility.warned', ['core.system'], addon: true, checks: ['FixtureWarningCheck']);
        $this->makeModule($this->mainRoot, 'facility.guarded', ['core.system'], addon: true, checks: ['FixtureWarningCheck', 'FixtureBlockingCheck']);
        $this->makeModule($this->mainRoot, 'facility.suite', ['facility.warned'], addon: true);
        $this->makeModule($this->mainRoot, 'facility.fragile', ['core.system'], addon: true, checks: ['ThrowingCheck']);
    }

    /** @param list<mixed> $modules */
    private function writeMainJson(array $modules = ['install.base']): string
    {
        $json = (string) json_encode([
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created'       => '2026-03-12T10:00:00+01:00',
            'modules'       => $modules,
            'defaultLanguage' => 'cs',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        file_put_contents($this->dsDir . '/config/main.json', $json);
        return $json;
    }

    /** @return array<string, mixed> */
    private function mainJson(): array
    {
        return json_decode((string) file_get_contents($this->dsDir . '/config/main.json'), true);
    }

    private function rawMainJson(): string
    {
        return (string) file_get_contents($this->dsDir . '/config/main.json');
    }

    private function makeTester(): CommandTester
    {
        $this->command = new TestableDsModuleCommand($this->dsDir, [$this->mainRoot, $this->extraRoot]);
        $this->command->changesDb = $this->changesDb;
        $this->command->checksDb = $this->createMock(DataSourceConnection::class);
        return new CommandTester($this->command);
    }

    // ── list ────────────────────────────────────────────────────────────────

    public function testListShowsDirectActiveAndAvailableModules(): void
    {
        $this->writeMainJson(['install.base', 'facility.rooms']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();

        $this->assertMatchesRegularExpression('/Direct modules.*\n  install\.base\n  facility\.rooms\n/', $display);
        $this->assertStringContainsString('Active modules (4):', $display);
        $this->assertMatchesRegularExpression('/^  core\.system\s+core$/m', $display);
        $this->assertMatchesRegularExpression('/^  facility\.core\s+addon$/m', $display, 'doplněk aktivní jen přes závislost');
        $this->assertMatchesRegularExpression('/^  facility\.rooms\s+addon\s+direct$/m', $display);
        $this->assertMatchesRegularExpression('/^  install\.base\s+install\s+direct$/m', $display);

        $addons = substr($display, (int) strpos($display, 'Available add-ons:'), (int) strpos($display, 'Available modules from extra roots:') - (int) strpos($display, 'Available add-ons:'));
        $this->assertStringContainsString('custacme.addon', $addons, 'doplněk z dalšího kořene je mezi doplňky');
        $this->assertStringContainsString('facility.broken', $addons);
        $this->assertStringNotContainsString('facility.core', $addons, 'aktivní doplněk se nenabízí');

        $extra = substr($display, (int) strpos($display, 'Available modules from extra roots:'));
        $this->assertStringContainsString('custacme.reporting', $extra);
        $this->assertStringContainsString('Acme reporting', $extra);
        $this->assertStringNotContainsString('custacme.addon', $extra);
        $this->assertStringNotContainsString('install.acme', $extra, 'instalační modul zapnout nejde');
        $this->assertStringNotContainsString('core.mail', $display, 'neaktivní jádro se nenabízí');
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testListIsTheDefaultActionAndWarnsAboutUnresolvableModules(): void
    {
        $this->writeMainJson(['install.base', 'gone.module']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'list']));
        $this->assertStringContainsString("[WARN] Warning: module 'gone.module' not found, skipping", $tester->getDisplay());
    }

    public function testListJson(): void
    {
        $this->writeMainJson(['install.base', 'custacme.reporting']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);

        $this->assertSame(['install.base', 'custacme.reporting'], $data['direct']);
        $this->assertSame(
            [
                ['id' => 'core.system', 'name' => 'core.system', 'kind' => 'core', 'direct' => false, 'extraRoot' => false],
                ['id' => 'custacme.reporting', 'name' => 'Acme reporting', 'kind' => 'core', 'direct' => true, 'extraRoot' => true],
                ['id' => 'install.base', 'name' => 'Base installation', 'kind' => 'install', 'direct' => true, 'extraRoot' => false],
            ],
            $data['active'],
        );
        $this->assertSame(
            ['custacme.addon', 'facility.broken', 'facility.core', 'facility.rooms'],
            array_column($data['availableAddons'], 'id'),
        );
        $this->assertSame([true, false, false, false], array_column($data['availableAddons'], 'extraRoot'));
        $this->assertSame([], $data['availableExtraModules']);
        $this->assertSame([], $data['errors']);
    }

    /** #201 D4: nepovolený modul se nenabízí; tvar `--json` zůstává. */
    public function testListOffersOnlyModulesAllowedByThePolicy(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->allow = ['custacme.reporting' => ['zzzz-zzzz-zzzz-zzzz']];

        $tester->execute(['--json' => true]);
        $data = json_decode($tester->getDisplay(), true);

        $this->assertSame(['direct', 'active', 'availableAddons', 'availableExtraModules', 'errors'], array_keys($data));
        $this->assertSame(['facility.broken', 'facility.core', 'facility.rooms'], array_column($data['availableAddons'], 'id'));
        $this->assertSame([], $data['availableExtraModules']);

        $this->command->allow = ['custacme.reporting' => ['abcd-efgh-ijkl-mnop']];
        $tester->execute(['--json' => true]);
        $data = json_decode($tester->getDisplay(), true);
        $this->assertSame(['custacme.reporting'], array_column($data['availableExtraModules'], 'id'));
    }

    // ── enable ──────────────────────────────────────────────────────────────

    /** #201 D4: konzole má stejné pravidlo jako aplikace, `--force` ho neobejde. */
    public function testEnableOfAModuleNotAllowedIsRefused(): void
    {
        $before = $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->allow = [];

        foreach ([[], ['--force' => true]] as $options) {
            $exit = $tester->execute(['action' => 'enable', 'id' => 'custacme.reporting'] + $options);
            $this->assertSame(Command::FAILURE, $exit);
            $this->assertStringContainsString('not allowed for this data source by the server module policy', $tester->getDisplay());
            $this->assertStringContainsString('ask the server administrator', $tester->getDisplay());
        }
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    /** #201 D6: modul bez povolení jde vypnout, dál ale ne zapnout. */
    public function testDisableIsNotLimitedByThePolicy(): void
    {
        $this->writeMainJson(['install.base', 'custacme.reporting']);
        $tester = $this->makeTester();
        $this->command->allow = [];

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'custacme.reporting']));
        $this->assertSame(['install.base'], $this->mainJson()['modules']);
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'custacme.reporting']));
    }

    public function testEnableAddonAppendsItAndRunsUpgrade(): void
    {
        $this->writeMainJson(['install.base', 'custacme.reporting']);
        $tester = $this->makeTester();

        $exit = $tester->execute(['action' => 'enable', 'id' => 'facility.core'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $this->assertSame(Command::SUCCESS, $exit);
        $main = $this->mainJson();
        $this->assertSame(['install.base', 'custacme.reporting', 'facility.core'], $main['modules'], 'pořadí zůstává, nový na konec');
        $this->assertSame('cs', $main['defaultLanguage'], 'ostatní klíče beze změny');
        $this->assertSame('Test DS', $main['name']);
        $this->assertSame(1, $this->command->upgradeCalls);
        $this->assertSame($main['modules'], $this->command->modulesAtUpgrade, 'upgrade běží až po zápisu');
        $this->assertSame(OutputInterface::VERBOSITY_VERBOSE, $this->command->upgradeVerbosity, 'stejná verbosity');
        $this->assertStringContainsString('Module facility.core enabled', $tester->getDisplay());
        $this->assertStringContainsString('[upgrade ran]', $tester->getDisplay());
    }

    public function testEnableModuleFromExtraRoot(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', 'id' => 'custacme.reporting']));
        $this->assertSame(['install.base', 'custacme.reporting'], $this->mainJson()['modules']);
        $this->assertSame(1, $this->command->upgradeCalls);
    }

    public function testEnableCoreModuleIsRefused(): void
    {
        $before = $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'core.mail']));
        $this->assertStringContainsString("'core.mail' is a core module — core modules come with the install module", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testEnableActiveCoreModuleIsRefusedNotUnchanged(): void
    {
        $before = $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'core.system']));
        $this->assertStringContainsString('is a core module', $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
    }

    /** @param non-empty-string $id */
    #[\PHPUnit\Framework\Attributes\DataProvider('installModules')]
    public function testEnableInstallModuleIsRefused(string $id): void
    {
        $before = $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => $id]));
        $this->assertStringContainsString("'{$id}' is an install module", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    /** @return array<string, array{string}> */
    public static function installModules(): array
    {
        return ['hlavní strom' => ['install.hosting'], 'další kořen' => ['install.acme']];
    }

    public function testEnableUnknownModuleFails(): void
    {
        $before = $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'nope.missing']));
        $this->assertStringContainsString("Module 'nope.missing' not found in any module root", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
    }

    public function testEnableAlreadyEnabledIsUnchanged(): void
    {
        $before = $this->writeMainJson(['install.base', 'facility.rooms']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']));
        $this->assertStringContainsString('unchanged — module facility.rooms is already enabled', $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson(), 'main.json beze změny, ani přeformátování');
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testEnableModuleActiveThroughDependencyIsUnchanged(): void
    {
        $before = $this->writeMainJson(['install.base', 'facility.rooms']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', 'id' => 'facility.core']));
        $this->assertStringContainsString('unchanged — module facility.core is already active as a dependency of another module', $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testEnableWithMissingDependencyWritesNothing(): void
    {
        $before = $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.broken']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString("Cannot enable 'facility.broken'", $display);
        $this->assertStringContainsString("module 'nope.missing' not found", $display);
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testEnableIgnoresResolverErrorsThatWereThereBefore(): void
    {
        // Přímo uvedený modul, jehož definice už v žádném kořeni není.
        $this->writeMainJson(['install.base', 'gone.module']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', 'id' => 'facility.core']));
        $this->assertSame(['install.base', 'gone.module', 'facility.core'], $this->mainJson()['modules']);
        $this->assertSame(1, $this->command->upgradeCalls);
        $display = $tester->getDisplay();
        $this->assertStringContainsString("[WARN] Warning: module 'gone.module' not found, skipping", $display);
        $this->assertStringNotContainsString('Cannot enable', $display);
        $this->assertStringContainsString('Module facility.core enabled', $display);
    }

    public function testEnableWithNewMissingDependencyFailsDespiteEarlierErrors(): void
    {
        $before = $this->writeMainJson(['install.base', 'gone.module']);
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.broken']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString("Cannot enable 'facility.broken'", $display);
        $this->assertStringContainsString("module 'nope.missing' not found", $display);
        $this->assertStringNotContainsString("module 'gone.module' not found", $display, 'předchozí hláška mezi chybami není');
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testEnableModuleDependingOnAlreadyMissingModuleFails(): void
    {
        // Stejná hláška jako nad současným seznamem, ale podruhé — nová chyba.
        $before = $this->writeMainJson(['install.base', 'nope.missing']);
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.broken']));
        $this->assertStringContainsString("Cannot enable 'facility.broken'", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testEnableWithDependencyCycleWritesNothing(): void
    {
        $this->makeModule($this->mainRoot, 'loop.a', ['loop.b'], addon: true);
        $this->makeModule($this->mainRoot, 'loop.b', ['loop.a'], addon: true);
        $before = $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'loop.a']));
        $this->assertStringContainsString('circular dependency', $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
    }

    public function testEnableWithNoUpgradeWritesAndSaysWhatToRun(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', 'id' => 'facility.core', '--no-upgrade' => true]));
        $this->assertSame(['install.base', 'facility.core'], $this->mainJson()['modules']);
        $this->assertSame(0, $this->command->upgradeCalls);
        $this->assertStringContainsString('Run: shpd-ds ds-upgrade', $tester->getDisplay());
    }

    public function testEnableWithFailingUpgradeFailsAndKeepsMainJsonChanged(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.core']));
        $this->assertSame(['install.base', 'facility.core'], $this->mainJson()['modules'], 'main.json zůstává změněný');
        $this->assertSame(1, $this->command->upgradeCalls);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('ds-upgrade failed — config/main.json is already changed', $display);
        $this->assertStringContainsString('run: shpd-ds ds-upgrade', $display);
    }

    // ── disable ─────────────────────────────────────────────────────────────

    public function testDisableDirectModuleRemovesItAndRunsUpgrade(): void
    {
        $this->writeMainJson(['install.base', 'facility.core', 'custacme.reporting']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'facility.core']));
        $main = $this->mainJson();
        $this->assertSame(['install.base', 'custacme.reporting'], $main['modules']);
        $this->assertSame('cs', $main['defaultLanguage']);
        $this->assertSame(1, $this->command->upgradeCalls);
        $this->assertSame($main['modules'], $this->command->modulesAtUpgrade);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Module facility.core disabled', $display);
        $this->assertStringContainsString('Its database tables are kept', $display);
    }

    public function testDisableModuleStillRequiredByAnotherActiveModuleIsRefused(): void
    {
        $before = $this->writeMainJson(['install.base', 'facility.core', 'facility.rooms']);
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.core']));
        $this->assertStringContainsString("Module 'facility.core' cannot be disabled — it would stay active, it is required by: facility.rooms.", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testDisableTransitivelyActiveModuleIsRefused(): void
    {
        $before = $this->writeMainJson(['install.base', 'facility.rooms']);
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.core']));
        $this->assertStringContainsString("Module 'facility.core' is not enabled directly — it is active as a dependency of facility.rooms", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testDisableInstallModuleIsRefused(): void
    {
        $before = $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'install.base']));
        $this->assertStringContainsString("'install.base' is an install module — it defines the data source and cannot be disabled", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testDisableModuleThatIsNotEnabledFails(): void
    {
        $before = $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.core']));
        $this->assertStringContainsString("Module 'facility.core' is not enabled in this data source", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
    }

    public function testDisableDirectModuleWhoseDefinitionIsGone(): void
    {
        $this->writeMainJson(['install.base', 'gone.module']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'gone.module', '--no-upgrade' => true]));
        $this->assertSame(['install.base'], $this->mainJson()['modules']);
        $this->assertSame(0, $this->command->upgradeCalls);
    }

    public function testDisableWithFailingUpgradeFails(): void
    {
        $this->writeMainJson(['install.base', 'facility.core']);
        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.core']));
        $this->assertSame(['install.base'], $this->mainJson()['modules']);
        $this->assertStringContainsString('ds-upgrade failed', $tester->getDisplay());
    }

    // ── vstup ───────────────────────────────────────────────────────────────

    // ── zámek zdroje dat (#178 D5) ──────────────────────────────────────────

    public function testEnableAndDisableHoldTheDataSourceLockThroughTheUpgrade(): void
    {
        $this->writeMainJson();
        $lock = DataSourceUpgradeLock::forDataSource($this->dsDir, $this->tmpDir . '/run');

        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']));
        $this->assertTrue($this->command->lockHeldAtUpgrade);
        $this->assertFalse($lock->isHeld(), 'po změně je zámek volný');

        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'facility.rooms']));
        $this->assertTrue($this->command->lockHeldAtUpgrade);
        $this->assertFalse($lock->isHeld());
    }

    public function testLockIsReleasedAfterARefusedChange(): void
    {
        $this->writeMainJson();
        $lock = DataSourceUpgradeLock::forDataSource($this->dsDir, $this->tmpDir . '/run');

        $this->assertSame(Command::FAILURE, $this->makeTester()->execute(['action' => 'enable', 'id' => 'core.mail']));
        $this->assertFalse($lock->isHeld());
    }

    public function testChangeFailsWhileAnotherUpgradeHoldsTheLock(): void
    {
        $before = $this->writeMainJson();
        mkdir($this->tmpDir . '/run', 0755, true);
        $holder = fopen(DataSourceUpgradeLock::forDataSource($this->dsDir, $this->tmpDir . '/run')->path(), 'c');
        $this->assertNotFalse($holder);
        $this->assertTrue(flock($holder, LOCK_EX | LOCK_NB));

        foreach (['enable', 'disable'] as $action) {
            $tester = $this->makeTester();
            $this->assertSame(Command::FAILURE, $tester->execute(['action' => $action, 'id' => 'facility.rooms']), $action);
            $this->assertStringContainsString('is still running', $tester->getDisplay(), $action);
            $this->assertStringContainsString('nothing was changed', $tester->getDisplay(), $action);
            $this->assertSame(0, $this->command->upgradeCalls, $action);
        }
        $this->assertSame($before, $this->rawMainJson());

        // `list` zámek nepotřebuje.
        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute([]));

        fclose($holder);
    }

    public function testRulesAreEvaluatedOverMainJsonReadUnderTheLock(): void
    {
        // Jiná změna doběhne, zatímco příkaz čeká na zámek: pravidla musí
        // vidět `main.json` po ní, ne ten z doby před čekáním.
        $this->writeMainJson();
        mkdir($this->tmpDir . '/run', 0755, true);
        $lockPath = DataSourceUpgradeLock::forDataSource($this->dsDir, $this->tmpDir . '/run')->path();

        // Držitel v jiném procesu: po chvíli zapne doplněk a zámek pustí.
        $mainJson = $this->dsDir . '/config/main.json';
        $script = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; usleep(400000);'
            . ' $raw = json_decode(file_get_contents($argv[2]), true); $raw["modules"][] = "facility.rooms";'
            . ' file_put_contents($argv[2], json_encode($raw));';
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $lockPath, $mainJson],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $this->assertSame("locked\n", fgets($pipes[1]));

        $this->command = new TestableDsModuleCommand($this->dsDir, [$this->mainRoot, $this->extraRoot]);
        $this->command->changesDb = $this->changesDb;
        $this->command->lockTimeout = 10;
        $tester = new CommandTester($this->command);
        $exit = $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']);
        fclose($pipes[1]);
        proc_close($process);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('Waiting for another upgrade or module change', $tester->getDisplay());
        $this->assertStringContainsString('unchanged', $tester->getDisplay());
        $this->assertSame(0, $this->command->upgradeCalls);
        $this->assertSame(['install.base', 'facility.rooms'], $this->mainJson()['modules']);
    }

    // ── evidence změn (#178 D6, D11, U1, U3) ────────────────────────────────

    /** @return array<string, mixed> poslední řádek evidence */
    private function lastChange(): array
    {
        $rows = $this->changesDb->rows();
        $this->assertNotSame([], $rows, 'evidence změn je prázdná');
        return $rows[array_key_last($rows)];
    }

    public function testChangeFromTheConsoleIsRecorded(): void
    {
        $this->writeMainJson();
        putenv('SUDO_USER=jana');
        try {
            $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'enable', 'id' => 'facility.rooms']));
        } finally {
            putenv('SUDO_USER');
        }

        $this->assertCount(1, $this->changesDb->rows());
        $change = $this->lastChange();
        $this->assertSame('facility.rooms', $change['module']);
        $this->assertSame(ModuleChange::ACTION_ENABLE, $change['action']);
        $this->assertSame(ModuleChange::SOURCE_CLI, $change['source']);
        $this->assertSame('jana', $change['os_user']);
        $this->assertNull($change['user']);
        $this->assertSame(ModuleChange::STATE_DONE, $change['state']);
        $this->assertSame(1, $change['config_written']);
        $this->assertNull($change['output_tail'], 'úspěšná změna konec výpisu neukládá');
        $this->assertNotNull($change['finished']);
        $this->assertNull(ModuleChangeLog::activeChange());
        $this->assertFileDoesNotExist($this->tmpDir . '/shipard.log', 'změna z konzole do logu aplikace nejde');

        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'disable', 'id' => 'facility.rooms']));
        $this->assertCount(2, $this->changesDb->rows());
        $this->assertSame(ModuleChange::ACTION_DISABLE, $this->lastChange()['action']);
        $this->assertSame(ModuleChange::STATE_DONE, $this->lastChange()['state']);
    }

    public function testUpgradeRunsWithTheChangeHeldActive(): void
    {
        // ds-upgrade ve stejném procesu nesmí právě zapisovanou změnu uzavřít
        // jako nedokončenou — příkaz ji drží jako aktivní.
        $this->writeMainJson();
        $tester = $this->makeTester();
        $command = $this->command;
        $seen = null;
        $command->onUpgrade = static function () use (&$seen): void {
            $seen = ModuleChangeLog::activeChange();
        };

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']));
        $this->assertSame($this->lastChange()['id'], $seen);
    }

    public function testFailedUpgradeLeavesTheChangeIncompleteWithTheOutputTail(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']));

        $change = $this->lastChange();
        $this->assertSame(ModuleChange::STATE_INCOMPLETE, $change['state']);
        $this->assertSame(1, $change['config_written']);
        $this->assertSame('ds-upgrade failed', $change['message']);
        $this->assertStringContainsString('[upgrade ran]', $change['output_tail']);
        $this->assertStringContainsString('ds-upgrade failed — config/main.json is already changed', $change['output_tail']);
    }

    public function testNoUpgradeLeavesTheChangeIncomplete(): void
    {
        $this->writeMainJson();
        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'enable', 'id' => 'facility.rooms', '--no-upgrade' => true]));

        $change = $this->lastChange();
        $this->assertSame(ModuleChange::STATE_INCOMPLETE, $change['state']);
        $this->assertSame(1, $change['config_written']);
        $this->assertStringContainsString('--no-upgrade', $change['message']);
    }

    public function testRefusedChangeFromTheConsoleIsNotRecorded(): void
    {
        $this->writeMainJson();
        $this->assertSame(Command::FAILURE, $this->makeTester()->execute(['action' => 'enable', 'id' => 'core.mail']));
        $this->assertSame(Command::FAILURE, $this->makeTester()->execute(['action' => 'disable', 'id' => 'facility.rooms']));
        // Už aktivní modul = beze změny, žádný záznam.
        $this->writeMainJson(['install.base', 'facility.rooms']);
        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'enable', 'id' => 'facility.rooms']));

        $this->assertSame([], $this->changesDb->rows());
    }

    public function testTakeOverOfAChangeCreatedByTheApplication(): void
    {
        $this->writeMainJson();
        $log = new ModuleChangeLog($this->changesDb);
        $created = $log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 7);

        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute([
            'action' => 'enable', 'id' => 'facility.rooms', '--change' => (string) $created->id,
        ]));

        $this->assertCount(1, $this->changesDb->rows(), 'převzatá změna nezakládá druhý řádek');
        // Odpojená změna z aplikace se zapíše do logu aplikace.
        $logged = (string) file_get_contents($this->tmpDir . '/shipard.log');
        $this->assertStringContainsString('"msg":"module change finished"', $logged);
        $this->assertStringContainsString('"user":7', $logged);
        $change = $this->lastChange();
        $this->assertSame(ModuleChange::SOURCE_APP, $change['source']);
        $this->assertSame(7, $change['user']);
        $this->assertSame(ModuleChange::STATE_DONE, $change['state']);
        $this->assertSame(1, $change['config_written']);
        $this->assertSame(['install.base', 'facility.rooms'], $this->mainJson()['modules']);
    }

    public function testTakeOverOfAForeignOrFinishedChangeFailsAndChangesNothing(): void
    {
        $before = $this->writeMainJson();
        $log = new ModuleChangeLog($this->changesDb);
        $other = $log->start('facility.core', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 7);
        $finished = $log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 7);
        $log->close($finished->id, ModuleChange::STATE_DONE);

        foreach ([[(string) $other->id, 'belongs to'], [(string) $finished->id, 'is not running'], ['99', 'does not exist']] as [$id, $expected]) {
            $tester = $this->makeTester();
            $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms', '--change' => $id]), $id);
            $this->assertStringContainsString('Cannot take over the change', $tester->getDisplay(), $id);
            $this->assertStringContainsString($expected, $tester->getDisplay(), $id);
            $this->assertSame(0, $this->command->upgradeCalls, $id);
        }
        $this->assertSame($before, $this->rawMainJson());
        // Cizí běžící změna zůstala, jak byla.
        $this->assertSame(ModuleChange::STATE_RUNNING, $this->changesDb->row($other->id)['state']);

        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms', '--change' => 'abc']));
        $this->assertStringContainsString('--change expects the id of a running change', $tester->getDisplay());
    }

    public function testTakenOverChangeRefusedByTheRulesIsClosedAsFailed(): void
    {
        // Pravidla se mezi requestem a procesem změnila: řádek z aplikace
        // nesmí zůstat viset jako běžící.
        $this->writeMainJson();
        $log = new ModuleChangeLog($this->changesDb);
        $created = $log->start('facility.rooms', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_APP, user: 7);

        $this->assertSame(Command::FAILURE, $this->makeTester()->execute([
            'action' => 'disable', 'id' => 'facility.rooms', '--change' => (string) $created->id,
        ]));

        $change = $this->lastChange();
        $this->assertSame(ModuleChange::STATE_FAILED, $change['state']);
        $this->assertSame(0, $change['config_written']);
        $this->assertStringContainsString('is not enabled in this data source', $change['message']);
        $this->assertStringContainsString('is not enabled in this data source', $change['output_tail']);
    }

    public function testTakenOverEnableOfAnActiveModuleIsClosedAsDone(): void
    {
        $this->writeMainJson(['install.base', 'facility.rooms']);
        $log = new ModuleChangeLog($this->changesDb);
        $created = $log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 7);

        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute([
            'action' => 'enable', 'id' => 'facility.rooms', '--change' => (string) $created->id,
        ]));
        $this->assertSame(ModuleChange::STATE_DONE, $this->lastChange()['state']);
        $this->assertStringContainsString('unchanged', $this->lastChange()['message']);
    }

    public function testDataSourceWithoutTheChangesTableGetsAWarningAndProceeds(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->changesDb = null;

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']));
        $this->assertStringContainsString('[WARN] The change history is unavailable', $tester->getDisplay());
        $this->assertStringContainsString('this change will not be recorded', $tester->getDisplay());
        $this->assertSame(['install.base', 'facility.rooms'], $this->mainJson()['modules']);
        $this->assertSame(1, $this->command->upgradeCalls);

        // Převzetí změny ani dokončení bez evidence nejde.
        $tester = $this->makeTester();
        $this->command->changesDb = null;
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.rooms', '--change' => '1']));
        $this->assertStringContainsString('Cannot take over change 1', $tester->getDisplay());

        $tester = $this->makeTester();
        $this->command->changesDb = null;
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'finish', 'id' => 'facility.rooms']));
        $this->assertStringContainsString('run: shpd-ds ds-upgrade', $tester->getDisplay());
        $this->assertSame(['install.base', 'facility.rooms'], $this->mainJson()['modules']);
    }

    // ── kontroly před vypnutím (#178 D10, U4) ───────────────────────────────

    public function testDisableWithAWarningPrintsItAndProceeds(): void
    {
        $this->makeCheckedModules();
        $this->writeMainJson(['install.base', 'facility.warned']);

        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'facility.warned']));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Checks before disabling:', $display);
        $this->assertStringContainsString('[WARN]  Fixture warning (en) (facility.warned)', $display);
        $this->assertStringNotContainsString('[BLOCK]', $display);
        $this->assertSame('en', $this->command->checkContextLanguage, 'texty nálezů v CLI anglicky');
        $this->assertSame(['install.base'], $this->mainJson()['modules']);
        $this->assertSame(1, $this->command->upgradeCalls);

        $change = $this->lastChange();
        $this->assertSame(ModuleChange::STATE_DONE, $change['state']);
        $this->assertSame(0, $change['forced']);
        $this->assertSame(
            [['severity' => 'warning', 'message' => 'Fixture warning (en)', 'count' => 2, 'module' => 'facility.warned']],
            json_decode((string) $change['findings'], true),
        );
    }

    public function testDisableWithABlockingFindingFailsAndChangesNothing(): void
    {
        $this->makeCheckedModules();
        $before = $this->writeMainJson(['install.base', 'facility.guarded']);

        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.guarded']));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('[BLOCK] Fixture block (facility.guarded)', $display);
        $this->assertStringContainsString('[WARN]  Fixture warning (en) (facility.guarded)', $display);
        $this->assertStringContainsString("Cannot disable 'facility.guarded' — the checks above block it", $display);
        $this->assertStringContainsString('--force', $display);
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
        $this->assertSame([], $this->changesDb->rows(), 'odmítnuté vypnutí z konzole se nezapisuje');
    }

    public function testForceOverridesTheBlockAndRecordsIt(): void
    {
        $this->makeCheckedModules();
        $this->writeMainJson(['install.base', 'facility.guarded']);

        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'facility.guarded', '--force' => true]));

        $this->assertStringContainsString('[BLOCK] Fixture block', $tester->getDisplay());
        $this->assertStringContainsString('overridden by --force', $tester->getDisplay());
        $this->assertSame(['install.base'], $this->mainJson()['modules']);

        $change = $this->lastChange();
        $this->assertSame(1, $change['forced']);
        $this->assertSame(ModuleChange::STATE_DONE, $change['state']);
        $this->assertSame(
            ['warning', 'block'],
            array_column(json_decode((string) $change['findings'], true), 'severity'),
        );
    }

    public function testForceWithoutABlockIsNotRecordedAsForced(): void
    {
        $this->makeCheckedModules();
        $this->writeMainJson(['install.base', 'facility.warned']);

        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'disable', 'id' => 'facility.warned', '--force' => true]));
        $this->assertSame(0, $this->lastChange()['forced']);
    }

    public function testChecksRunForEveryModuleThatStopsBeingActive(): void
    {
        // Vypínaný doplněk kontrolu nemá, ale závislost, která s ním zhasne, ano.
        $this->makeCheckedModules();
        $this->writeMainJson(['install.base', 'facility.suite']);

        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'facility.suite']));
        $this->assertStringContainsString('[WARN]  Fixture warning (en) (facility.warned)', $tester->getDisplay());

        // Závislost, kterou drží jiný přímý modul, nezhasne — kontrola neběží.
        $this->writeMainJson(['install.base', 'facility.suite', 'facility.warned']);
        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'facility.suite']));
        $this->assertStringNotContainsString('Checks before disabling', $tester->getDisplay());
    }

    public function testFailingCheckBlocksTheDisable(): void
    {
        $this->makeCheckedModules();
        $before = $this->writeMainJson(['install.base', 'facility.fragile']);

        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.fragile']));
        $this->assertStringContainsString('[BLOCK] The check of add-on facility.fragile could not be run.', $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
    }

    public function testUnavailableCheckContextBlocksTheDisable(): void
    {
        $this->makeCheckedModules();
        $before = $this->writeMainJson(['install.base', 'facility.warned']);

        $tester = $this->makeTester();
        $this->command->checksDb = null;
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.warned']));
        $this->assertStringContainsString('[BLOCK] The check of add-on facility.warned could not be run: database is not reachable', $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());

        // Modul bez kontrol kontext nepotřebuje.
        $this->writeMainJson(['install.base', 'facility.rooms']);
        $tester = $this->makeTester();
        $this->command->checksDb = null;
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'facility.rooms']));
    }

    public function testTakenOverDisableBlockedUnderTheLockIsClosedAsFailed(): void
    {
        // Blok vznikl mezi requestem stránky a procesem: změna z aplikace
        // končí neúspěchem, `--force` z aplikace nepřichází.
        $this->makeCheckedModules();
        $before = $this->writeMainJson(['install.base', 'facility.guarded']);
        $log = new ModuleChangeLog($this->changesDb);
        $confirmed = [['severity' => 'warning', 'message' => 'Potvrzené varování', 'count' => 2, 'module' => 'facility.guarded']];
        $created = $log->start('facility.guarded', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_APP, user: 7, findings: $confirmed);

        $this->assertSame(Command::FAILURE, $this->makeTester()->execute([
            'action' => 'disable', 'id' => 'facility.guarded', '--change' => (string) $created->id,
        ]));

        $change = $this->lastChange();
        $this->assertSame(ModuleChange::STATE_FAILED, $change['state']);
        $this->assertStringContainsString('the checks above block it', $change['message']);
        $this->assertStringContainsString('[BLOCK] Fixture block', $change['output_tail']);
        $this->assertSame($confirmed, json_decode((string) $change['findings'], true), 'nálezy potvrzené uživatelem zůstávají');
        $this->assertSame($before, $this->rawMainJson());
    }

    public function testTakenOverDisableWithWarningsKeepsTheConfirmedFindings(): void
    {
        $this->makeCheckedModules();
        $this->writeMainJson(['install.base', 'facility.warned']);
        $log = new ModuleChangeLog($this->changesDb);
        $confirmed = [['severity' => 'warning', 'message' => 'Potvrzené varování', 'count' => 2, 'module' => 'facility.warned']];
        $created = $log->start('facility.warned', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_APP, user: 7, findings: $confirmed);

        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute([
            'action' => 'disable', 'id' => 'facility.warned', '--change' => (string) $created->id,
        ]));

        $change = $this->lastChange();
        $this->assertSame(ModuleChange::STATE_DONE, $change['state']);
        $this->assertSame($confirmed, json_decode((string) $change['findings'], true));
        $this->assertSame(['install.base'], $this->mainJson()['modules']);
    }

    // ── finish (#178 U3) ────────────────────────────────────────────────────

    public function testFinishRunsTheUpgradeAndRecordsIt(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']));
        $before = $this->rawMainJson();

        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'finish', 'id' => 'facility.rooms']));

        $this->assertSame(1, $this->command->upgradeCalls);
        $this->assertTrue($this->command->lockHeldAtUpgrade, 'dokončení běží pod zámkem zdroje dat');
        $this->assertSame($before, $this->rawMainJson(), 'finish main.json nemění');
        $this->assertCount(2, $this->changesDb->rows());
        $change = $this->lastChange();
        $this->assertSame(ModuleChange::ACTION_UPGRADE, $change['action']);
        $this->assertSame('facility.rooms', $change['module']);
        $this->assertSame(ModuleChange::STATE_DONE, $change['state']);
        $this->assertStringContainsString('Finishing the unfinished change', $tester->getDisplay());
    }

    public function testFinishWithFailingUpgradeStaysIncomplete(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']));

        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'finish', 'id' => 'facility.rooms']));

        $change = $this->lastChange();
        $this->assertSame(ModuleChange::ACTION_UPGRADE, $change['action']);
        $this->assertSame(ModuleChange::STATE_INCOMPLETE, $change['state']);
        $this->assertStringContainsString('stays unfinished', $tester->getDisplay());

        // Poslední změna modulu je pořád nedokončená — dokončit jde znovu.
        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'finish', 'id' => 'facility.rooms']));
    }

    public function testFinishWithoutAnUnfinishedChangeIsRefused(): void
    {
        $this->writeMainJson();
        // Žádná změna modulu.
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'finish', 'id' => 'facility.rooms']));
        $this->assertStringContainsString("Module 'facility.rooms' has no unfinished change", $tester->getDisplay());

        // Poslední změna dokončená.
        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'enable', 'id' => 'facility.rooms']));
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'finish', 'id' => 'facility.rooms']));
        $this->assertSame(0, $this->command->upgradeCalls);
        $this->assertCount(1, $this->changesDb->rows(), 'odmítnuté dokončení se nezapisuje');

        // Nedokončená změna, kterou už uzavřel pozdější upgrade.
        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;
        $tester->execute(['action' => 'disable', 'id' => 'facility.rooms']);
        (new ModuleChangeLog($this->changesDb))->closeIncomplete();
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'finish', 'id' => 'facility.rooms']));

        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'finish']));
        $this->assertStringContainsString('Usage: ds-module finish <id>', $tester->getDisplay());
    }

    public function testFinishTakesOverAChangeCreatedByTheApplication(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;
        $tester->execute(['action' => 'enable', 'id' => 'facility.rooms']);

        $log = new ModuleChangeLog($this->changesDb);
        $created = $log->start('facility.rooms', ModuleChange::ACTION_UPGRADE, ModuleChange::SOURCE_APP, user: 7);

        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute([
            'action' => 'finish', 'id' => 'facility.rooms', '--change' => (string) $created->id,
        ]));

        $this->assertCount(2, $this->changesDb->rows());
        $change = $this->lastChange();
        $this->assertSame(ModuleChange::SOURCE_APP, $change['source']);
        $this->assertSame(ModuleChange::STATE_DONE, $change['state']);
        $this->assertSame(1, $change['config_written']);
        $this->assertSame(1, $this->command->upgradeCalls);
    }

    public function testEnableWithoutIdAndUnknownActionFail(): void
    {
        $this->writeMainJson();

        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable']));
        $this->assertStringContainsString('Usage: ds-module enable <id>', $tester->getDisplay());

        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'toggle', 'id' => 'facility.core']));
        $this->assertStringContainsString("Unknown action 'toggle'", $tester->getDisplay());
    }

    public function testOutsideDataSourceDirectoryFails(): void
    {
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Not a Shipard data source directory', $tester->getDisplay());
    }

    public function testInvalidModuleDirectoryNameIsReported(): void
    {
        $this->writeMainJson();
        mkdir($this->extraRoot . '/cust_acme/reporting', 0755, true);
        file_put_contents($this->extraRoot . '/cust_acme/reporting/module.jsonc', '{}');
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString("Module definitions cannot be loaded: Invalid module group name 'cust_acme'", $tester->getDisplay());
    }

    // ── předpoklad doplňku (#216 D1–D3) ─────────────────────────────────────

    /** Doplněk nad jádrem, které instalační moduly fixtury nenesou. */
    private function makePrerequisiteModules(): void
    {
        $this->makeModule($this->mainRoot, 'docs.core', ['core.system', 'docs.ledger']);
        $this->makeModule($this->mainRoot, 'docs.ledger', ['core.system']);
        $this->makeModule($this->mainRoot, 'sales.register', ['core.system', 'docs.core'], addon: true, name: 'Sales registration');
    }

    public function testListDoesNotOfferAnAddonWithoutItsPrerequisite(): void
    {
        $this->makePrerequisiteModules();
        $this->writeMainJson(['install.hosting']);
        $tester = $this->makeTester();

        $tester->execute([]);
        $this->assertStringNotContainsString('sales.register', $tester->getDisplay());
        $this->assertStringContainsString('facility.core', $tester->getDisplay());

        $tester->execute(['--json' => true]);
        $data = json_decode($tester->getDisplay(), true);
        $this->assertSame(['direct', 'active', 'availableAddons', 'availableExtraModules', 'errors'], array_keys($data));
        $this->assertNotContains('sales.register', array_column($data['availableAddons'], 'id'));
    }

    /** D2: konzole má stejné pravidlo jako aplikace, `--force` ho neobejde. */
    public function testEnableWithoutThePrerequisiteIsRefused(): void
    {
        $this->makePrerequisiteModules();
        $before = $this->writeMainJson(['install.hosting']);
        $tester = $this->makeTester();

        foreach ([[], ['--force' => true]] as $options) {
            $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'sales.register'] + $options));
            $this->assertStringContainsString(
                "Module 'sales.register' requires modules that this data source does not have: docs.core — add-ons cannot bring core modules in.",
                $tester->getDisplay(),
            );
        }
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
        $this->assertSame([], $this->changesDb->rows(), 'odmítnutá změna z konzole se nezakládá');
    }

    /** D3: zapnutý doplněk s nesplněným předpokladem jde vypnout. */
    public function testEnabledAddonWithoutItsPrerequisiteCanBeDisabled(): void
    {
        $this->makePrerequisiteModules();
        $this->writeMainJson(['install.hosting', 'sales.register']);
        $tester = $this->makeTester();

        $tester->execute([]);
        $this->assertMatchesRegularExpression('/^  sales\.register\s+addon\s+direct$/m', $tester->getDisplay());

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'disable', 'id' => 'sales.register']));
        $this->assertSame(['install.hosting'], $this->mainJson()['modules']);
    }

    // ── pole `offer`: jen konzole (#216 D5) ─────────────────────────────────

    private function makeManagedModule(): void
    {
        $this->makeModule($this->mainRoot, 'facility.managed', ['core.system'], addon: true, name: 'Managed add-on', offer: 'none');
    }

    public function testListMarksModulesWithOfferNone(): void
    {
        $this->makeManagedModule();
        $this->writeMainJson();
        $tester = $this->makeTester();

        $tester->execute([]);
        $this->assertMatchesRegularExpression(
            '/^  facility\.managed\s+Managed add-on \(managed by the server operator, not offered in the application\)$/m',
            $tester->getDisplay(),
        );
        $this->assertMatchesRegularExpression('/^  facility\.core\s+Facility management$/m', $tester->getDisplay());

        $tester->execute(['--json' => true]);
        $data = json_decode($tester->getDisplay(), true);
        $this->assertSame(['direct', 'active', 'availableAddons', 'availableExtraModules', 'errors'], array_keys($data));
        $offers = array_column($data['availableAddons'], 'offer', 'id');
        $this->assertSame('none', $offers['facility.managed']);
        $this->assertSame('enable', $offers['facility.core']);
        $this->assertSame(['enable'], array_column($data['availableExtraModules'], 'offer'));

        // Zapnutý nese poznámku mezi aktivními.
        $this->writeMainJson(['install.base', 'facility.managed']);
        $tester = $this->makeTester();
        $tester->execute([]);
        $this->assertMatchesRegularExpression(
            '/^  facility\.managed\s+addon\s+direct, managed by the server operator, not offered in the application$/m',
            $tester->getDisplay(),
        );
    }

    public function testConsoleEnablesDisablesAndFinishesAModuleWithOfferNone(): void
    {
        $this->makeManagedModule();
        $this->writeMainJson();

        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'enable', 'id' => 'facility.managed']));
        $this->assertSame(['install.base', 'facility.managed'], $this->mainJson()['modules']);

        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'disable', 'id' => 'facility.managed']));
        $this->assertSame(['install.base'], $this->mainJson()['modules']);

        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.managed']));
        $this->assertSame(Command::SUCCESS, $this->makeTester()->execute(['action' => 'finish', 'id' => 'facility.managed']));
        $this->assertSame(ModuleChange::STATE_DONE, $this->lastChange()['state']);
    }

    /** Změna převzatá ze stránky Doplňky (`--change`) jde kanálem aplikace. */
    public function testChangeTakenOverFromTheApplicationIsRefusedForAModuleWithOfferNone(): void
    {
        $this->makeManagedModule();
        $log = new ModuleChangeLog($this->changesDb);

        // enable
        $before = $this->writeMainJson();
        $created = $log->start('facility.managed', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 7);
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'enable', 'id' => 'facility.managed', '--change' => (string) $created->id]));
        $this->assertStringContainsString("Module 'facility.managed' is managed by the server operator — it cannot be changed from the application.", $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(0, $this->command->upgradeCalls);
        $this->assertSame(ModuleChange::STATE_FAILED, $this->changesDb->row($created->id)['state']);

        // disable
        $before = $this->writeMainJson(['install.base', 'facility.managed']);
        $created = $log->start('facility.managed', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_APP, user: 7);
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'disable', 'id' => 'facility.managed', '--change' => (string) $created->id]));
        $this->assertStringContainsString('managed by the server operator', $tester->getDisplay());
        $this->assertSame($before, $this->rawMainJson());
        $this->assertSame(ModuleChange::STATE_FAILED, $this->changesDb->row($created->id)['state']);

        // finish — nedokončenou změnu nechala konzole
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->command->upgradeResult = Command::FAILURE;
        $tester->execute(['action' => 'enable', 'id' => 'facility.managed']);
        $created = $log->start('facility.managed', ModuleChange::ACTION_UPGRADE, ModuleChange::SOURCE_APP, user: 7);
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'finish', 'id' => 'facility.managed', '--change' => (string) $created->id]));
        $this->assertStringContainsString('managed by the server operator', $tester->getDisplay());
        $this->assertSame(0, $this->command->upgradeCalls);
        $this->assertSame(ModuleChange::STATE_FAILED, $this->changesDb->row($created->id)['state']);
    }
}
