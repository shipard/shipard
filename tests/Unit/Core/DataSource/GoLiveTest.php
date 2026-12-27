<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\DataSource\GoLive;
use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveData;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandlers;
use Shipard\Core\DataSource\GoLivePlan;
use Shipard\Core\DataSource\GoLiveRefusal;
use Shipard\Core\DataSource\GoLiveResult;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Module\Test\GoLiveHandlers\ScriptedHandler;

/**
 * Služba přechodu do ostrého provozu (#56 D13, U10–U17): tabulka voleb dat,
 * plán a jeho nálezy, postup pod zámkem a stav `main.json` a `state.json`
 * po selhání v každém kroku. Zdroj dat je skutečný adresář, okolí
 * ({@see FakeGoLiveEnvironment}) a `ds-upgrade` dává test.
 */
class GoLiveTest extends TestCase
{
    private const DS_ID = 'abcd-efgh-ijkl-mnop';

    private string $tmp;
    private string $dsDir;
    private string $logPath;
    private FakeGoLiveEnvironment $env;
    private GoLive $goLive;
    /** @var list<string> co provedl reset nad databází */
    private array $dbEvents = [];
    /** @var list<string> kroky, které služba ohlásila */
    private array $steps = [];
    /** @var list<array<string, mixed>> stav zdroje dat při každém volání `ds-upgrade` */
    private array $upgrades = [];
    private int $upgradeExit = 0;

    protected function setUp(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            dirname(__DIR__, 4) . '/modules',
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        ScriptedHandler::reset();
        ErrorLogger::resetForTesting();
        $this->logPath = sys_get_temp_dir() . '/shpd-go-live-service-' . uniqid() . '.log';
        ErrorLogger::setLogPath($this->logPath);

        $this->tmp = sys_get_temp_dir() . '/shpd_go_live_' . uniqid();
        $this->dsDir = $this->tmp . '/data-sources/' . self::DS_ID;
        mkdir($this->dsDir . '/config', 0755, true);

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getAllTableNames')->willReturn(['core_system_settings', 'core_system_users', 'docs_core_heads', 'base_persons_persons']);
        $db->method('fetchAll')->willReturnCallback(static fn (mixed ...$args): array => str_contains((string) $args[0], 'information_schema')
            ? [['table_name' => 'docs_core_heads', 'table_rows' => 120], ['table_name' => 'base_persons_persons', 'table_rows' => 30], ['table_name' => 'core_system_users', 'table_rows' => 2]]
            : [['key' => 'app.name'], ['key' => 'app.theme'], ['key' => 'economy.accountChart']]);
        $db->method('executeSQL')->willReturnCallback(function (string $sql): void {
            $this->dbEvents[] = $sql;
        });
        $db->method('deleteWhere')->willReturnCallback(function (string $table, string $where, mixed ...$params): void {
            $this->dbEvents[] = 'delete setting ' . implode(',', array_map('strval', $params));
        });
        $keep = ModuleDefinition::fromArray([
            'id' => 'test.keep', 'name' => 'x',
            'tables' => ['core_system_settings', 'core_system_users'],
            'keepOnReset' => ['core_system_settings', 'core_system_users'],
        ]);

        $this->env = new FakeGoLiveEnvironment($this->dsDir, $this->tmp . '/run', $db, new DataSourceReset($db, [$keep], $this->dsDir));
        $this->env->modules = [ModuleDefinition::fromArray([
            'id' => 'test.goLiveHandlers',
            'name' => 'Scripted',
            'goLiveHandlers' => [['class' => ScriptedHandler::class]],
        ])];
        $this->goLive = new GoLive($this->dsDir, $this->env);
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
        ErrorLogger::resetForTesting();
        @unlink($this->logPath);
        exec('chmod -R u+w ' . escapeshellarg($this->tmp) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->tmp));
    }

    // ── pomůcky ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $extra */
    private function writeMain(array $extra): void
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode($extra + [
            'id' => self::DS_ID, 'name' => 'Test DS', 'database_name' => 'd', 'database_user' => 'u', 'created' => '2026-12-01',
        ]));
    }

    /** @return array<string, mixed> */
    private function main(): array
    {
        return json_decode((string) file_get_contents($this->dsDir . '/config/main.json'), true);
    }

    /** @param array<string, mixed> $state */
    private function writeState(array $state): void
    {
        file_put_contents($this->dsDir . '/config/state.json', json_encode($state + ['version' => 1, 'state' => 'active']));
    }

    private function state(): DataSourceState
    {
        return DataSourceState::load($this->dsDir);
    }

    private function conversion(array $extra = []): void
    {
        $this->writeMain(['operatingMode' => 'conversion'] + $extra);
        // Zdroj dat v převodu vzniká bez cronu.
        $this->writeState(['cron' => false]);
    }

    private function trial(array $extra = []): void
    {
        $this->writeMain(['operatingMode' => 'trial'] + $extra);
    }

    /** `ds-upgrade` z testu: zapíše si, v jakém stavu zdroj dat při něm byl. */
    private function upgrade(): \Closure
    {
        return function (): int {
            $state = $this->state();
            $this->upgrades[] = [
                'mode' => $this->main()['operatingMode'] ?? 'live',
                'maintenance' => $state->getMaintenanceReason(),
                'cron' => $state->isCronEnabled(),
                'locked' => DataSourceUpgradeLock::forDataSource($this->dsDir, $this->tmp . '/run')->heldByThisProcess(),
            ];
            return $this->upgradeExit;
        };
    }

    private function go(GoLivePlan $plan): GoLiveResult
    {
        $this->steps = [];
        return $this->goLive->execute($plan, $this->upgrade(), function (string $step): void {
            $this->steps[] = $step;
        }, lockTimeoutSeconds: 0);
    }

    /** `main.json` a `state.json`, jak jsou na disku — pro „nic se nezměnilo“. */
    private function files(): string
    {
        return file_get_contents($this->dsDir . '/config/main.json') . '|' . @file_get_contents($this->dsDir . '/config/state.json');
    }

    // ── tabulka voleb dat (U10) ─────────────────────────────────────────────

    public function testConversionAlwaysKeepsItsData(): void
    {
        $this->conversion();

        $this->assertSame(GoLiveData::Keep, $this->goLive->plan()->data);
        $this->assertSame(GoLiveData::Keep, $this->goLive->plan(GoLiveData::Keep)->data);
        $this->assertFalse($this->goLive->plan()->needsDataChoice);

        try {
            $this->goLive->plan(GoLiveData::Empty);
            $this->fail('expected GoLiveRefusal');
        } catch (GoLiveRefusal $e) {
            $this->assertSame(GoLiveRefusal::EMPTY_IN_CONVERSION, $e->rule);
            $this->assertStringContainsString('import-start-over', $e->getMessage());
        }
    }

    public function testTrialWithoutSampleDataLetsTheUserChoose(): void
    {
        $this->trial();

        $undecided = $this->goLive->plan();
        $this->assertSame(GoLivePlan::TRANSITION, $undecided->action);
        $this->assertNull($undecided->data);
        $this->assertTrue($undecided->needsDataChoice);
        $this->assertFalse($undecided->isExecutable(), 'bez volby dat přechod provést nejde');
        $this->assertNull($undecided->reset);

        $keep = $this->goLive->plan(GoLiveData::Keep);
        $this->assertSame(GoLiveData::Keep, $keep->data);
        $this->assertTrue($keep->isExecutable());
        $this->assertNull($keep->reset);

        $empty = $this->goLive->plan(GoLiveData::Empty);
        $this->assertSame(GoLiveData::Empty, $empty->data);
        $this->assertTrue($empty->isExecutable());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function sampleData(): array
    {
        return [
            'seeded dataset' => [['dataset' => ['name' => 'it-servis', 'hash' => 'abc', 'seededAt' => '2026-12-20T10:00:00Z'], 'origin' => 'dataset-seed it-servis']],
            // Nahrání, které skončilo chybou: sada se nezapsala, původ ano.
            'seed that failed' => [['origin' => 'dataset-seed it-servis']],
        ];
    }

    /** @param array<string, mixed> $main */
    #[\PHPUnit\Framework\Attributes\DataProvider('sampleData')]
    public function testTrialWithSampleDataGoesLiveOnlyEmpty(array $main): void
    {
        $this->trial($main);

        foreach ([[GoLiveData::Keep, GoLiveRefusal::KEEP_WITH_DATASET], [null, GoLiveRefusal::DATASET_NEEDS_EMPTY]] as [$data, $rule]) {
            try {
                $this->goLive->plan($data);
                $this->fail('expected GoLiveRefusal');
            } catch (GoLiveRefusal $e) {
                $this->assertSame($rule, $e->rule);
                $this->assertStringContainsString("'it-servis'", $e->getMessage());
                $this->assertStringContainsString('--empty', $e->getMessage());
            }
        }

        $plan = $this->goLive->plan(GoLiveData::Empty);
        $this->assertSame('it-servis', $plan->heldDataset);
        $this->assertSame(GoLiveData::Empty, $plan->data);
        $this->assertTrue($plan->isExecutable());
    }

    public function testLiveDataSourceHasNothingToDo(): void
    {
        $this->writeMain([]);

        $plan = $this->goLive->plan(GoLiveData::Empty);

        $this->assertSame(GoLivePlan::NOTHING, $plan->action);
        $this->assertSame(OperatingMode::Live, $plan->from);
        $this->assertNull($plan->data, 'volba dat se ostrého zdroje dat netýká — nic se nemaže');
        $this->assertFalse($plan->isExecutable());
        $this->assertSame([], ScriptedHandler::$calls, 'handlery se ostrého zdroje dat neptají');

        $before = $this->files();
        $result = $this->go($plan);
        $this->assertSame(GoLiveResult::NOTHING, $result->status);
        $this->assertSame($before, $this->files());
        $this->assertSame([], $this->upgrades);
    }

    public function testLiveDataSourceWithCronOffIsLeftAlone(): void
    {
        // Cron mohl vypnout správce schválně — přechod ho sám nezapne, jen to řekne volajícímu.
        $this->writeMain([]);
        $this->writeState(['cron' => false, 'changedBy' => 'cli']);

        $plan = $this->goLive->plan();

        $this->assertSame(GoLivePlan::NOTHING, $plan->action);
        $this->assertFalse($plan->state->isCronEnabled());
        $this->assertFalse($plan->turnsCronOn());
    }

    public function testLiveDataSourceInForeignMaintenanceIsNotResumed(): void
    {
        $this->writeMain([]);
        $this->writeState(['maintenance' => ['reason' => 'manual', 'since' => '2027-01-01T00:00:00Z'], 'changedBy' => 'cli']);

        $this->assertSame(GoLivePlan::NOTHING, $this->goLive->plan()->action);
    }

    // ── plán (U11, U12) ─────────────────────────────────────────────────────

    public function testPlanOfAConversionSaysWhatHappens(): void
    {
        $this->conversion();
        ScriptedHandler::$check = [GoLiveFinding::info('Messages waiting: 3', 3), GoLiveFinding::warning('Rebuild ends')];

        $plan = $this->goLive->plan();

        $this->assertSame(GoLivePlan::TRANSITION, $plan->action);
        $this->assertSame(OperatingMode::Conversion, $plan->from);
        $this->assertSame(GoLiveData::Keep, $plan->data);
        $this->assertNull($plan->heldDataset);
        $this->assertSame(ProvisioningMode::Standard, $plan->provisioningAfter, 'po převodu ds-upgrade doplní výchozí data');
        $this->assertTrue($plan->turnsCronOn());
        $this->assertFalse($plan->production);
        $this->assertSame([
            ['severity' => 'info', 'message' => 'Messages waiting: 3', 'count' => 3, 'module' => 'test.goLiveHandlers'],
            ['severity' => 'warning', 'message' => 'Rebuild ends', 'count' => null, 'module' => 'test.goLiveHandlers'],
        ], GoLiveHandlers::toArrays($plan->findings));
        $this->assertTrue($plan->isExecutable(), 'informace a varování přechod nezastaví');
        // Handlery dostaly konfiguraci v režimu, který končí.
        $this->assertSame([['mode' => 'conversion', 'empty' => false]], $this->env->contexts);
    }

    public function testPlanChangesNothing(): void
    {
        $this->trial(['dataset' => ['name' => 'it-servis', 'hash' => 'abc', 'seededAt' => '2026-12-20T10:00:00Z']]);
        $before = $this->files();

        $this->goLive->plan(GoLiveData::Empty);

        $this->assertSame($before, $this->files());
        $this->assertSame([], $this->dbEvents);
        $this->assertFileDoesNotExist($this->dsDir . '/config/state.json');
        $this->assertSame([], glob($this->tmp . '/run/*') ?: [], 'plán zámek nebere');
    }

    public function testPlanOfAnEmptyStartCarriesTheResetWithCompanySettings(): void
    {
        $this->trial();

        $plan = $this->goLive->plan(GoLiveData::Empty);

        $this->assertNotNull($plan->reset);
        $this->assertSame(['base_persons_persons', 'docs_core_heads'], $plan->reset->drop);
        $this->assertSame(['core_system_settings', 'core_system_users'], $plan->reset->keep, 'uživatelé zůstávají');
        $this->assertSame(['app.name', 'economy.accountChart'], $plan->reset->companySettings, 'vzhled zůstává');
        $this->assertSame(150, $plan->resetRows);
        // Moduly vědí, že data zmizí.
        $this->assertSame([['mode' => 'trial', 'empty' => true]], $this->env->contexts);
    }

    public function testImportOneToOneKeepsItsProvisioningAfterTheTransition(): void
    {
        $this->trial(['skipProvisioning' => true]);

        $this->assertSame(ProvisioningMode::LegacyImport, $this->goLive->plan(GoLiveData::Keep)->provisioningAfter);
    }

    public function testBlockOfAModuleMakesThePlanNotExecutable(): void
    {
        $this->conversion();
        ScriptedHandler::$check = [GoLiveFinding::block('Conversion job running', 1)];

        $plan = $this->goLive->plan();

        $this->assertTrue($plan->hasBlock());
        $this->assertFalse($plan->isExecutable());

        $before = $this->files();
        $result = $this->go($plan);
        $this->assertSame(GoLiveResult::BLOCKED, $result->status);
        $this->assertSame([], $this->steps, 'neproveditelný plán se ani nezamyká');
        $this->assertSame($before, $this->files());
    }

    public function testChecksThatCannotRunAreABlock(): void
    {
        $this->conversion();

        ScriptedHandler::$checkFails = new \RuntimeException('table missing');
        $handler = $this->goLive->plan();
        $this->assertSame('The go-live check of module Scripted could not be run.', $handler->findings[0]->message);
        $this->assertTrue($handler->hasBlock());

        $this->env->contextFails = new \RuntimeException('cannot connect');
        $context = $this->goLive->plan();
        $this->assertSame('The checks of the modules could not be run: cannot connect', $context->findings[0]->message);
        $this->assertTrue($context->hasBlock());
    }

    public function testResetThatCannotBePlannedIsABlock(): void
    {
        $this->trial();
        $this->env->resetFails = new \RuntimeException('no database');

        $plan = $this->goLive->plan(GoLiveData::Empty);

        $this->assertNull($plan->reset);
        $this->assertSame('The reset of the data source could not be planned: no database', $plan->findings[0]->message);
        $this->assertTrue($plan->hasBlock());
    }

    /** @return array<string, array{array<string, mixed>|string, string}> */
    public static function closedStates(): array
    {
        return [
            'damaged state file' => ['{not json', 'config/state.json is damaged'],
            'read only' => [['state' => 'read_only'], 'in the state read_only'],
            'suspended' => [['state' => 'suspended'], 'in the state suspended'],
            'maintenance of somebody else' => [
                ['maintenance' => ['reason' => 'import', 'since' => '2027-01-01T00:00:00Z'], 'changedBy' => 'cli'],
                'in maintenance (import) that somebody else switched on',
            ],
            'manual maintenance of somebody else' => [
                ['maintenance' => ['reason' => 'manual', 'since' => '2027-01-01T00:00:00Z'], 'changedBy' => 'cli'],
                'in maintenance (manual) that somebody else switched on',
            ],
        ];
    }

    /** @param array<string, mixed>|string $state */
    #[\PHPUnit\Framework\Attributes\DataProvider('closedStates')]
    public function testDataSourceThatIsNotOpenCannotGoLive(array|string $state, string $expected): void
    {
        $this->trial();
        is_string($state)
            ? file_put_contents($this->dsDir . '/config/state.json', $state)
            : $this->writeState($state);

        $plan = $this->goLive->plan(GoLiveData::Keep);

        $this->assertSame('block', $plan->findings[0]->severity);
        $this->assertStringContainsString($expected, $plan->findings[0]->message);
        $this->assertNull($plan->findings[0]->module, 'nález jádra, ne modulu');
        $this->assertFalse($plan->isExecutable());
    }

    // ── pojistka pošty po přechodu (U11) ────────────────────────────────────

    public function testMailSafetyAfterTheTransitionIsTheOneOfTheLiveMode(): void
    {
        // Server bez pojistky: převod teď zadržuje vše, po přechodu pošta odchází.
        $this->conversion();
        $plan = $this->goLive->plan();
        $this->assertSame(MailSafetyConfig::MODE_OFF, $plan->mailSafetyAfter->mode);
        $this->assertFalse($plan->dataSourceHoldsMailAfter());
    }

    public function testOwnMailSafetySectionKeepsHoldingMailAfterTheTransition(): void
    {
        $this->conversion(['mail' => ['safety' => ['mode' => 'redirect', 'redirectTo' => 'testy@firma.cz']]]);

        $plan = $this->goLive->plan();

        $this->assertSame(MailSafetyConfig::MODE_REDIRECT, $plan->mailSafetyAfter->mode);
        $this->assertSame('redirect → testy@firma.cz', $plan->mailSafetyAfter->summary());
        $this->assertTrue($plan->dataSourceHoldsMailAfter(), 'ostrý zdroj dat by neposílal skutečným příjemcům');
        $this->assertTrue($plan->isExecutable(), 'je to varování, ne blok');
    }

    public function testMailSafetyOfTheServerIsNotTheDataSourceHoldingMail(): void
    {
        $this->conversion();
        $this->env->serverSafety = MailSafetyConfig::fromServerData(['mode' => 'development']);

        $plan = $this->goLive->plan();

        $this->assertSame(MailSafetyConfig::MODE_DROP, $plan->mailSafetyAfter->mode);
        $this->assertFalse($plan->dataSourceHoldsMailAfter(), 'ds-mail-safety unset by nepomohl — zadržuje server');
    }

    // ── postup (U13–U15) ────────────────────────────────────────────────────

    public function testConversionGoesLiveStepByStep(): void
    {
        $this->conversion(['mail' => ['relay' => ['host' => 'smtp.example.com']]]);
        $seen = [];
        ScriptedHandler::$observer = function (string $phase, GoLiveContext $context) use (&$seen): void {
            $state = $this->state();
            $seen[] = [$phase, $this->main()['operatingMode'] ?? 'live', $context->from()->value, $state->getMaintenanceReason(), $state->getChangedBy()];
        };

        $plan = $this->goLive->plan();
        $result = $this->go($plan);

        $this->assertSame(GoLiveResult::DONE, $result->status, (string) $result->error);
        $this->assertTrue($result->isDone());
        $this->assertTrue($result->modeChanged);
        $this->assertFalse($result->maintenanceOn);
        $this->assertFalse($result->dataDeleted);
        $this->assertSame(['lock', 'check', 'maintenance', 'finishPrevious', 'config', 'upgrade', 'state'], $this->steps);

        // Kontrola při plánu a pod zámkem bez údržby; uzavírání starého režimu
        // dvakrát, v údržbě od přechodu a ještě v převodu.
        $this->assertSame([
            ['check', 'conversion', 'conversion', null, null],
            ['check', 'conversion', 'conversion', null, null],
            ['finish', 'conversion', 'conversion', 'manual', 'ds-mode'],
            ['finish', 'conversion', 'conversion', 'manual', 'ds-mode'],
        ], $seen);

        // `ds-upgrade` běží už v ostrém režimu, pod zámkem, v údržbě a bez cronu.
        $this->assertSame([['mode' => 'live', 'maintenance' => 'manual', 'cron' => false, 'locked' => true]], $this->upgrades);

        $main = $this->main();
        $this->assertArrayNotHasKey('operatingMode', $main);
        $this->assertSame('2027-01-04T10:00:00Z', $main['operatingModeChanged']);
        $this->assertArrayNotHasKey('dataClass', $main, 'mimo produkci se třída dat nemění');
        $this->assertSame(['relay' => ['host' => 'smtp.example.com']], $main['mail'], 'ostatní klíče zůstávají');

        $state = $this->state();
        $this->assertTrue($state->isCronEnabled(), 'periodické úlohy zapnuté');
        $this->assertFalse($state->isMaintenanceActive());
        $this->assertSame(DataSourceState::ACTIVE, $state->getState());
        $this->assertSame('ds-mode', $state->getChangedBy());
        $this->assertSame([], $this->dbEvents, 'data zůstala');
        $this->assertFalse(DataSourceUpgradeLock::forDataSource($this->dsDir, $this->tmp . '/run')->isHeld(), 'zámek je volný');

        // Druhé spuštění už nemá co dělat.
        $this->assertSame(GoLivePlan::NOTHING, $this->goLive->plan()->action);
    }

    public function testProductionServerMarksTheDataAsReal(): void
    {
        // `dataset-seed` nastavil třídu dat na free i na produkci.
        $this->trial(['dataClass' => 'free', 'origin' => 'ds-create', 'purpose' => 'zkouška']);
        $this->env->production = true;

        $result = $this->go($this->goLive->plan(GoLiveData::Keep));

        $this->assertTrue($result->isDone(), (string) $result->error);
        $main = $this->main();
        $this->assertSame('realCopy', $main['dataClass']);
        $this->assertSame('ds-mode live', $main['origin']);
        $this->assertSame('2027-01-04T10:00:00Z', $main['dataClassChanged']);
        $this->assertSame('zkouška', $main['purpose'], 'účel bez ukázkové sady zůstává');
    }

    public function testTrialQueuesAreNotTouchedButHandlersAreStillAsked(): void
    {
        // Ze zkušebního režimu fronty zůstávají (U15) — to je věc handlerů; služba je volá vždy.
        $this->trial();

        $result = $this->go($this->goLive->plan(GoLiveData::Keep));

        $this->assertTrue($result->isDone(), (string) $result->error);
        $this->assertSame(['check', 'check', 'finish', 'finish'], ScriptedHandler::$calls);
        $this->assertSame([], $this->dbEvents);
    }

    /** @return array<string, array{bool, string}> */
    public static function servers(): array
    {
        return ['development' => [false, 'ds-reset'], 'production' => [true, 'ds-mode live']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('servers')]
    public function testSampleDataSourceStartsEmpty(bool $production, string $origin): void
    {
        $this->trial([
            'dataset' => ['name' => 'it-servis', 'hash' => 'abc', 'seededAt' => '2026-12-20T10:00:00Z'],
            'origin' => 'dataset-seed it-servis',
            'dataClass' => 'free',
            'purpose' => 'datová sada it-servis',
            'modules' => ['install.base', 'economy.pos'],
        ]);
        $this->env->production = $production;
        $modeAtReset = null;
        ScriptedHandler::$observer = function (string $phase) use (&$modeAtReset): void {
            if ($phase === 'finish') {
                $modeAtReset = [$this->dbEvents, $this->main()['operatingMode'] ?? 'live'];
            }
        };

        $result = $this->go($this->goLive->plan(GoLiveData::Empty));

        $this->assertTrue($result->isDone(), (string) $result->error);
        $this->assertTrue($result->dataDeleted);
        $this->assertSame(['lock', 'check', 'maintenance', 'finishPrevious', 'reset', 'config', 'upgrade', 'state'], $this->steps);
        $this->assertSame([[], 'trial'], $modeAtReset, 'moduly uzavírají dřív, než data zmizí');
        // Reset včetně nastavení firmy; uživatelé a vzhled zůstávají.
        $this->assertSame([
            'DROP TABLE IF EXISTS `base_persons_persons`, `docs_core_heads`',
            'delete setting app.name',
            'delete setting economy.accountChart',
        ], $this->dbEvents);

        $main = $this->main();
        $this->assertArrayNotHasKey('operatingMode', $main);
        $this->assertArrayNotHasKey('dataset', $main, 'zdroj dat už sadu nedrží');
        $this->assertArrayNotHasKey('purpose', $main, 'účel „datová sada …“ už neplatí');
        $this->assertSame($origin, $main['origin']);
        $this->assertSame($production ? 'realCopy' : 'free', $main['dataClass']);
        $this->assertSame(['install.base', 'economy.pos'], $main['modules'], 'doplňky zapnuté sadou zůstávají zapnuté');
        // `ds-upgrade` po resetu založí schéma znovu — už v ostrém režimu.
        $this->assertSame('live', $this->upgrades[0]['mode']);
    }

    public function testEmptyStartWithoutSampleDataKeepsThePurpose(): void
    {
        $this->trial(['purpose' => 'zkouška účetní']);

        $this->assertTrue($this->go($this->goLive->plan(GoLiveData::Empty))->isDone());

        $this->assertSame('zkouška účetní', $this->main()['purpose']);
        $this->assertNotSame([], $this->dbEvents);
    }

    // ── nic se nezmění ──────────────────────────────────────────────────────

    public function testHeldLockMeansBusyAndNoChange(): void
    {
        $this->conversion();
        $plan = $this->goLive->plan();
        mkdir($this->tmp . '/run', 0755, true);
        $other = fopen($this->tmp . '/run/' . DataSourceUpgradeLock::FILE_PREFIX . self::DS_ID . '.lock', 'c');
        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));
        $before = $this->files();

        try {
            $result = $this->go($plan);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }

        $this->assertSame(GoLiveResult::BUSY, $result->status);
        $this->assertSame(GoLive::STEP_LOCK, $result->step);
        $this->assertSame($before, $this->files());
        $this->assertSame([], $this->upgrades);
    }

    /** @return array<string, array{\Closure(self): void}> */
    public static function changesAfterThePlan(): array
    {
        return [
            'mode' => [static fn (self $t) => $t->writeMain(['operatingMode' => 'conversion'])],
            'already live' => [static fn (self $t) => $t->writeMain([])],
            'sample dataset appeared' => [static fn (self $t) => $t->writeMain(['operatingMode' => 'trial', 'origin' => 'dataset-seed it-servis'])],
            'state' => [static fn (self $t) => $t->writeState(['state' => 'read_only'])],
            'maintenance' => [static fn (self $t) => $t->writeState(['maintenance' => ['reason' => 'restore', 'since' => '2027-01-01T00:00:00Z'], 'changedBy' => 'cli'])],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changesAfterThePlan')]
    public function testDataSourceThatChangedSinceThePlanIsNotTouched(\Closure $change): void
    {
        $this->trial();
        $plan = $this->goLive->plan(GoLiveData::Keep);
        $change($this);
        $before = $this->files();

        $result = $this->go($plan);

        $this->assertSame(GoLiveResult::CHANGED, $result->status);
        $this->assertSame(GoLive::STEP_CHECK, $result->step);
        $this->assertSame(['lock', 'check'], $this->steps);
        $this->assertSame($before, $this->files(), 'změna proti plánu = konec bez zápisu');
        $this->assertSame([], $this->upgrades);
        $this->assertNotContains('finish', ScriptedHandler::$calls);
    }

    public function testCountsMayMoveBetweenThePlanAndTheLock(): void
    {
        // Fronta se mezi potvrzením a zámkem pohnula — plán je pořád týž.
        $this->conversion();
        ScriptedHandler::$check = [GoLiveFinding::info('Messages waiting: 3', 3)];
        $plan = $this->goLive->plan();
        ScriptedHandler::$check = [GoLiveFinding::info('Messages waiting: 5', 5), GoLiveFinding::warning('Something new')];

        $this->assertTrue($this->go($plan)->isDone());
    }

    public function testBlockFoundUnderTheLockStopsBeforeAnyWrite(): void
    {
        $this->conversion();
        $plan = $this->goLive->plan();
        ScriptedHandler::$check = [GoLiveFinding::block('Conversion job running', 1)];
        $before = $this->files();

        $result = $this->go($plan);

        $this->assertSame(GoLiveResult::BLOCKED, $result->status);
        $this->assertSame(GoLive::STEP_CHECK, $result->step);
        $this->assertSame('Conversion job running', $result->findings[0]->message);
        $this->assertSame($before, $this->files());
        $this->assertFalse($this->state()->isMaintenanceActive());
    }

    // ── co zbylo starému režimu (U14) ───────────────────────────────────────

    /** @return array<string, array{list<list<GoLiveFinding>>}> */
    public static function leftovers(): array
    {
        return [
            'first pass' => [[[GoLiveFinding::block('Unsettled messages: 1', 1)]]],
            // Zpráva doběhla do fronty až během prvního průchodu a vyřídit nejde.
            'second pass' => [[[], [GoLiveFinding::block('Unsettled messages: 1', 1)]]],
        ];
    }

    /** @param list<list<GoLiveFinding>> $finish */
    #[\PHPUnit\Framework\Attributes\DataProvider('leftovers')]
    public function testUnsettledQueueEndsTheTransitionBeforeTheModeChanges(array $finish): void
    {
        $this->conversion();
        ScriptedHandler::$finish = $finish;

        $result = $this->go($this->goLive->plan());

        $this->assertSame(GoLiveResult::BLOCKED, $result->status);
        $this->assertSame(GoLive::STEP_FINISH, $result->step);
        $this->assertSame('Unsettled messages: 1', $result->findings[0]->message);
        $this->assertFalse($result->modeChanged);
        $this->assertFalse($result->maintenanceOn);
        $this->assertSame('conversion', $this->main()['operatingMode'], 'režim se nezměnil');
        $this->assertArrayNotHasKey('operatingModeChanged', $this->main());
        $this->assertFalse($this->state()->isMaintenanceActive(), 'údržba vypnutá — zdroj dat běží dál v převodu');
        $this->assertFalse($this->state()->isCronEnabled(), 'cron zůstal, jak byl');
        $this->assertSame([], $this->upgrades);

        // Po odstranění příčiny druhé spuštění přechod dokončí.
        ScriptedHandler::$finish = [];
        $this->assertTrue($this->go($this->goLive->plan())->isDone());
    }

    // ── selhání před změnou režimu (U16) ────────────────────────────────────

    public function testFailureOfTheMaintenanceWriteLeavesEverythingAsItWas(): void
    {
        $this->conversion();
        $plan = $this->goLive->plan();
        // Dočasný soubor zápisu stavu nejde vytvořit.
        mkdir($this->dsDir . '/config/state.json.tmp');
        $before = $this->files();

        $result = $this->go($plan);

        $this->assertSame(GoLiveResult::FAILED, $result->status);
        $this->assertSame(GoLive::STEP_MAINTENANCE, $result->step);
        $this->assertFalse($result->modeChanged);
        $this->assertFalse($result->maintenanceOn);
        $this->assertSame($before, $this->files());
        $this->assertNotContains('finish', ScriptedHandler::$calls);

        rmdir($this->dsDir . '/config/state.json.tmp');
        $this->assertTrue($this->go($this->goLive->plan())->isDone(), 'opakování přechod dokončí');
    }

    public function testFailureWhileFinishingThePreviousModeSwitchesMaintenanceOff(): void
    {
        $this->conversion();
        $plan = $this->goLive->plan();
        // Kontrola pod zámkem ještě projde, pak spojení spadne.
        ScriptedHandler::$observer = function (string $phase): void {
            if ($phase === 'check') {
                $this->env->contextFails = new \RuntimeException('connection lost');
            }
        };

        $result = $this->go($plan);

        $this->assertSame(GoLiveResult::FAILED, $result->status);
        $this->assertSame(GoLive::STEP_FINISH, $result->step);
        $this->assertSame('connection lost', $result->error);
        $this->assertFalse($result->modeChanged);
        $this->assertFalse($result->maintenanceOn);
        $this->assertFalse($result->dataDeleted);
        $this->assertSame('conversion', $this->main()['operatingMode']);
        $this->assertFalse($this->state()->isMaintenanceActive());
        $this->assertSame([], $this->upgrades);

        ScriptedHandler::$observer = null;
        $this->env->contextFails = null;
        $this->assertTrue($this->go($this->goLive->plan())->isDone(), 'opakování přechod dokončí');
    }

    public function testFailureOfTheResetSaysTheDataMayBeGone(): void
    {
        $this->trial(['origin' => 'dataset-seed it-servis']);
        $plan = $this->goLive->plan(GoLiveData::Empty);
        // Reset selže až pod zámkem (plán ho ještě spočítal).
        ScriptedHandler::$observer = function (string $phase): void {
            if ($phase === 'finish') {
                $this->env->resetFails = new \RuntimeException('DROP TABLE failed');
            }
        };

        $result = $this->go($plan);

        $this->assertSame(GoLiveResult::FAILED, $result->status);
        $this->assertSame(GoLive::STEP_RESET, $result->step);
        $this->assertFalse($result->modeChanged);
        $this->assertFalse($result->maintenanceOn);
        $this->assertSame('trial', $this->main()['operatingMode'], 'starý režim zůstává');
        $this->assertSame('dataset-seed it-servis', $this->main()['origin']);
        $this->assertFalse($this->state()->isMaintenanceActive());

        ScriptedHandler::$observer = null;
        $this->env->resetFails = null;
        $this->assertTrue($this->go($this->goLive->plan(GoLiveData::Empty))->isDone(), 'opakování přechod dokončí');
    }

    public function testFailureOfTheConfigWriteAfterTheResetLeavesAnEmptyDataSourceInTheOldMode(): void
    {
        $this->trial(['origin' => 'dataset-seed it-servis']);
        $plan = $this->goLive->plan(GoLiveData::Empty);
        // Dočasný soubor zápisu `main.json` nejde vytvořit.
        mkdir($this->dsDir . '/config/main.json.tmp');

        $result = $this->go($plan);

        $this->assertSame(GoLiveResult::FAILED, $result->status);
        $this->assertSame(GoLive::STEP_CONFIG, $result->step);
        $this->assertTrue($result->dataDeleted, 'reset už proběhl — volající řekne, že zdroj dat je prázdný');
        $this->assertFalse($result->modeChanged);
        $this->assertFalse($result->maintenanceOn);
        $this->assertSame('trial', $this->main()['operatingMode']);
        $this->assertFalse($this->state()->isMaintenanceActive());
        $this->assertSame([], $this->upgrades);
        $this->assertNotSame([], $this->dbEvents);

        rmdir($this->dsDir . '/config/main.json.tmp');
        $this->assertTrue($this->go($this->goLive->plan(GoLiveData::Empty))->isDone(), 'opakování přechod dokončí');
    }

    // ── selhání od změny režimu dál (U17) ───────────────────────────────────

    /** @return array<string, array{int|\Throwable}> */
    public static function upgradeFailures(): array
    {
        return ['exit code' => [1], 'exception' => [new \RuntimeException('provisioner blew up')]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('upgradeFailures')]
    public function testFailedUpgradeLeavesALiveDataSourceInMaintenanceAndTheNextRunFinishesIt(int|\Throwable $failure): void
    {
        $this->conversion();
        $plan = $this->goLive->plan();
        $upgrade = $failure instanceof \Throwable
            ? static fn (): int => throw $failure
            : static fn (): int => $failure;

        $result = $this->goLive->execute($plan, $upgrade, lockTimeoutSeconds: 0);

        $this->assertSame(GoLiveResult::FAILED, $result->status);
        $this->assertSame(GoLive::STEP_UPGRADE, $result->step);
        $this->assertTrue($result->modeChanged);
        $this->assertTrue($result->maintenanceOn);
        $this->assertArrayNotHasKey('operatingMode', $this->main(), 'zdroj dat už je ostrý');
        $state = $this->state();
        $this->assertTrue($state->isMaintenanceActive(), 'ale zavřený — nic neposílá');
        $this->assertTrue(GoLive::isOwnMaintenance($state));
        $this->assertFalse($state->isCronEnabled(), 'cron se zapíná až nakonec');

        // Nové spuštění nad ostrým zdrojem dat dokončí kroky 6 a 7 — nic dalšího.
        ScriptedHandler::$calls = [];
        $resume = $this->goLive->plan();
        $this->assertSame(GoLivePlan::RESUME, $resume->action);
        $this->assertTrue($resume->isExecutable());
        $this->assertTrue($resume->turnsCronOn());

        $second = $this->go($resume);

        $this->assertTrue($second->isDone(), (string) $second->error);
        $this->assertSame(['lock', 'check', 'upgrade', 'state'], $this->steps);
        $this->assertSame([], ScriptedHandler::$calls, 'fronty starého režimu se podruhé neuzavírají');
        $this->assertSame([], $this->dbEvents);
        $this->assertTrue($this->state()->isCronEnabled());
        $this->assertFalse($this->state()->isMaintenanceActive());
    }

    public function testFailureOfTheLastStateWriteLeavesMaintenanceOnAndTheNextRunFinishesIt(): void
    {
        $this->conversion();
        $plan = $this->goLive->plan();
        // Stav jde zapsat při zapnutí údržby, při závěrečném zápisu už ne.
        $upgrade = function (): int {
            mkdir($this->dsDir . '/config/state.json.tmp');
            return 0;
        };

        $result = $this->goLive->execute($plan, $upgrade, lockTimeoutSeconds: 0);

        $this->assertSame(GoLiveResult::FAILED, $result->status);
        $this->assertSame(GoLive::STEP_STATE, $result->step);
        $this->assertTrue($result->modeChanged);
        $this->assertTrue($result->maintenanceOn);
        $this->assertTrue($this->state()->isMaintenanceActive());
        $this->assertFalse($this->state()->isCronEnabled());

        rmdir($this->dsDir . '/config/state.json.tmp');
        $this->assertTrue($this->go($this->goLive->plan())->isDone());
        $this->assertSame([['mode' => 'live', 'maintenance' => 'manual', 'cron' => false, 'locked' => true]], $this->upgrades, 'ds-upgrade běží znovu — je idempotentní');
        $this->assertTrue($this->state()->isCronEnabled());
        $this->assertFalse($this->state()->isMaintenanceActive());
    }

    public function testTransitionInterruptedInTheOldModeIsRepeatedFromTheStart(): void
    {
        // Proces skončil mezi zapnutím údržby a změnou režimu: údržba je od přechodu, režim starý.
        $this->conversion();
        $this->writeState(['cron' => false, 'maintenance' => ['reason' => 'manual', 'since' => '2027-01-04T09:00:00Z'], 'changedBy' => 'ds-mode']);

        $plan = $this->goLive->plan();

        $this->assertSame(GoLivePlan::TRANSITION, $plan->action);
        $this->assertTrue($plan->ownMaintenance);
        $this->assertFalse($plan->hasBlock(), 'vlastní údržba neblokuje');

        $this->assertTrue($this->go($plan)->isDone());
        $this->assertSame(['check', 'check', 'finish', 'finish'], ScriptedHandler::$calls);
        $this->assertFalse($this->state()->isMaintenanceActive());
    }

    public function testOwnMaintenanceIsManualAndWrittenByTheTransition(): void
    {
        $this->writeMain([]);
        $cases = [
            [['maintenance' => ['reason' => 'manual', 'since' => 'x'], 'changedBy' => 'ds-mode'], true],
            [['maintenance' => ['reason' => 'manual', 'since' => 'x'], 'changedBy' => 'cli'], false],
            [['maintenance' => ['reason' => 'import', 'since' => 'x'], 'changedBy' => 'ds-mode'], false],
            [['changedBy' => 'ds-mode'], false],
        ];
        foreach ($cases as [$state, $own]) {
            $this->writeState($state);
            $this->assertSame($own, GoLive::isOwnMaintenance($this->state()), json_encode($state));
        }
    }
}
