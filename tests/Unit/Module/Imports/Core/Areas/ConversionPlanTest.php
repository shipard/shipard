<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConversionPlanRules;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\PlanChild;
use Shipard\Module\Imports\Core\Areas\PlanStep;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewColumn;
use Shipard\Module\Imports\Core\Areas\Records\Format\DocumentRecordFormat;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Plán kroků převodu (#185 D66, D67, tasks/import-areas.md U1): čtení
 * cfgItemu, pravidla mezi kroky a oblastmi a skutečný plán doplňku proti
 * definicím tabulek.
 */
class ConversionPlanTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../../..';
    private const MODULES = self::ROOT . '/modules';
    private const PLAN_FILE = self::MODULES . '/imports/core/config/conversionPlan.jsonc';

    /** @return array<string, mixed> */
    private static function step(string $id, array $requires = [], array $areas = [], int $order = 0): array
    {
        return ['id' => $id, 'order' => $order, 'name' => ucfirst($id), 'requires' => $requires, 'areas' => $areas];
    }

    /** @return array<string, mixed> */
    private static function area(string $id, string $table = 'economy_codebooks_cost_centers', array $extra = []): array
    {
        return ['id' => $id, 'name' => ucfirst($id), 'table' => $table] + $extra;
    }

    /** @return array<string, TableDefinition> všechny tabulky stromu modulů */
    private static function tables(): array
    {
        $tables = [];
        foreach (glob(self::MODULES . '/*/*/tables/*.jsonc') ?: [] as $path) {
            $tables[basename($path, '.jsonc')] = TableDefinition::fromArray(JsoncParser::parseFile($path));
        }
        return $tables;
    }

    public function testPlanIsReadInTheOrderOfSteps(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('codebooks', ['chart'], [self::area('bankAccounts'), self::area('costCenters', extra: ['optional' => true])], 30),
            self::step('setup', [], [self::area('fiscalYears')], 10),
            self::step('chart', ['setup'], [self::area('accounts', extra: ['requiresModules' => ['economy.accounting']])], 20),
        ]]);

        $this->assertSame(['setup', 'chart', 'codebooks'], array_map(static fn (PlanStep $s): string => $s->id, $plan->steps()));
        $this->assertSame(
            ['fiscalYears', 'accounts', 'bankAccounts', 'costCenters'],
            array_map(static fn (PlanArea $a): string => $a->id, $plan->areas()),
        );
        $this->assertSame('codebooks', $plan->stepOf('costCenters')?->id);
        $this->assertTrue($plan->area('costCenters')?->optional);
        $this->assertFalse($plan->area('bankAccounts')?->optional);
        $this->assertSame(['economy.accounting'], $plan->area('accounts')?->requiresModules);
        $this->assertNull($plan->area('persons'));
        $this->assertNull($plan->stepOf('persons'));
        $this->assertSame([], ConversionPlanRules::structure($plan));
    }

    public function testStepsWithTheSameOrderKeepTheirWrittenOrder(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [self::step('b'), self::step('a'), self::step('c')]]);

        $this->assertSame(['b', 'a', 'c'], array_map(static fn (PlanStep $s): string => $s->id, $plan->steps()));
    }

    public function testDependentStepsAreTransitive(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('setup', [], [], 10),
            self::step('chart', ['setup'], [], 20),
            self::step('codebooks', ['chart'], [], 30),
            self::step('persons', [], [], 40),
        ]]);

        $ids = static fn (array $steps): array => array_map(static fn (PlanStep $s): string => $s->id, $steps);
        $this->assertSame(['chart', 'codebooks'], $ids($plan->dependentSteps('setup')));
        $this->assertSame(['codebooks'], $ids($plan->dependentSteps('chart')));
        $this->assertSame([], $ids($plan->dependentSteps('codebooks')));
        $this->assertSame([], $ids($plan->dependentSteps('persons')));
    }

    public function testAreaWithoutItsModuleIsHiddenAndSoIsAStepLeftEmpty(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('setup', [], [self::area('fiscalYears', extra: ['requiresModules' => ['economy.codebooks']])], 10),
            self::step('chart', ['setup'], [self::area('accounts', extra: ['requiresModules' => ['economy.accounting']])], 20),
            self::step('codebooks', ['chart'], [
                self::area('bankAccounts', extra: ['requiresModules' => ['economy.codebooks']]),
                self::area('assets', extra: ['requiresModules' => ['economy.codebooks', 'economy.assets']]),
            ], 30),
        ]]);

        $visible = $plan->visibleFor(['core.system', 'economy.codebooks']);

        $this->assertSame(['setup', 'codebooks'], array_map(static fn (PlanStep $s): string => $s->id, $visible->steps()));
        $this->assertSame(['fiscalYears', 'bankAccounts'], array_map(static fn (PlanArea $a): string => $a->id, $visible->areas()));
        // Krok, který zmizel, už nikoho neblokuje.
        $this->assertSame([], $visible->step('codebooks')?->requires);
        $this->assertSame([], ConversionPlanRules::structure($visible));

        // Moduly nejde určit → plán zůstává celý.
        $this->assertSame($plan, $plan->visibleFor(null));
        $this->assertCount(4, $plan->visibleFor(['economy.codebooks', 'economy.accounting', 'economy.assets'])->areas());
    }

    public function testShapeErrorsAreRefused(): void
    {
        foreach ([
            [['steps' => [['name' => 'No id']]], "step id ''"],
            [['steps' => [self::step('Setup')]], "step id 'Setup'"],
            [['steps' => [self::step('setup', [], [['id' => 'cost-centers', 'table' => 't']])]], "area id 'cost-centers'"],
            [['steps' => [self::step('setup', [], [['id' => 'costCenters']])]], "area 'costCenters' has no table"],
            [['steps' => ['setup']], 'a step must be an object'],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['children' => 'months'])])]], "children of the area 'years' must be a list"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['children' => [['table' => 'months']]])])]], "a child of the area 'years' needs a table and a foreignKey"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['children' => [['table' => 'months', 'foreignKey' => 'year', 'requiresModules' => 'economy.accounting']]])])]], "requiresModules of the child table 'months' of the area 'years' must be a list of module ids"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['children' => [['table' => 'months', 'foreignKey' => 'year', 'requiresModules' => [1]]]])])]], "requiresModules of the child table 'months' of the area 'years' must be a list of module ids"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['decisions' => true])])]], "decisions of the area 'years' must be a non-empty string"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['kind' => 'view'])])]], "area 'years' has an unknown kind"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['kind' => 1])])]], "area 'years' has an unknown kind"],
            [['steps' => [self::step('setup', [], [self::settings('parameters', ['a' => 'economy.vatAgenda'])])]], "parameters of the area 'parameters' must be a list"],
            [['steps' => [self::step('setup', [], [self::settings('parameters', [''])])]], "parameters of the area 'parameters' must be non-empty strings"],
            [['steps' => [self::step('setup', [], [['id' => 'parameters', 'kind' => 'table', 'parameters' => ['economy.vatAgenda']]])]], "area 'parameters' has no table"],
            [['steps' => [self::step('setup', [], [self::area('accounts', extra: ['standard' => ''])])]], "standard of the area 'accounts' must be a non-empty string"],
            [['steps' => [self::step('setup', [], [self::area('accounts', extra: ['ensure' => 'systemAccounts'])])]], "ensure of the area 'accounts' must be a list"],
            [['steps' => [self::step('setup', [], [self::area('accounts', extra: ['ensure' => [1]])])]], "ensure of the area 'accounts' must be non-empty strings"],
            [['steps' => [self::step('setup', [], [self::area('accounts', extra: ['modeParameters' => ['source']])])]], "modeParameters of the area 'accounts' must be an object"],
            [['steps' => [self::step('setup', [], [self::area('accounts', extra: ['modeParameters' => ['source' => []]])])]], "must name parameters for the mode 'source'"],
            [['steps' => [self::step('setup', [], [self::area('accounts', extra: ['modeParameters' => ['source' => ['economy.accountChartSeed' => null]]])])]], "parameter 'economy.accountChartSeed' of the area 'accounts' (mode 'source') must be a text, a number or a boolean"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['preview' => 'table'])])]], "preview of the area 'years' must be an object with a kind"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['preview' => ['kind' => 'table', 'columns' => ['a' => 1]]])])]], "preview columns of the area 'years' must be a list"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['preview' => ['kind' => 'table', 'columns' => ['name']]])])]], "a preview column of the area 'years' must be an object"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['preview' => ['kind' => 'table', 'columns' => [['label' => 'Name']]]])])]], "needs one of column, count, list or origin"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['preview' => ['kind' => 'table', 'columns' => [['count' => 'months']]]])])]], "a 'count' preview column of the area 'years' needs a table, a foreignKey"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['preview' => ['kind' => 'table', 'columns' => [['list' => 'months', 'foreignKey' => 'year']]]])])]], "a 'list' preview column of the area 'years' needs a table, a foreignKey and a column"],
            [['steps' => [self::step('setup', [], [self::area('years', extra: ['preview' => ['kind' => 'table', 'viewer' => 1]])])]], "preview viewer of the area 'years' must be a non-empty string"],
        ] as [$data, $message]) {
            try {
                ConversionPlan::fromArray($data);
                $this->fail("plan should be refused: {$message}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testWithoutCompiledConfigurationThePlanComesFromTheAddonFile(): void
    {
        $plan = ConversionPlan::fromConfig(null);

        $this->assertSame(['setup', 'chart', 'codebooks', 'persons', 'items', 'places', 'docsPrep', 'documents'], array_map(static fn (PlanStep $s): string => $s->id, $plan->steps()));
        $this->assertSame('Initial setup', $plan->step('setup')?->name);
        $this->assertSame([], ConversionPlan::fromArray(null)->steps());
        $this->assertSame([], ConversionPlan::empty()->areas());
    }

    // ── Kroky z modulů (`importPlanSteps`, #185 D125) ─────────────────────

    /** Konfigurace zdroje dat: plán převodníku a kroky přidané moduly. */
    private static function configWith(array $moduleSteps, ?array $ownSteps = null, ?array $recordFormats = null): ConfigRuntime
    {
        return ConfigRuntimeFactory::fromItems([
            ConversionPlan::CFG_ITEM => $ownSteps === null
                ? ConfigLocalizer::localize(JsoncParser::parseFile(self::PLAN_FILE), 'cs')
                : ['steps' => $ownSteps],
            ConversionPlan::PLAN_STEPS_ITEM => $moduleSteps,
        ] + ($recordFormats === null ? [] : [RecordFormats::CFG_ITEM => $recordFormats]));
    }

    public function testRegistryOfModuleStepsIsTheCompilerItem(): void
    {
        $this->assertSame(ConfigCompiler::IMPORT_PLAN_STEPS_ITEM, ConversionPlan::PLAN_STEPS_ITEM);
    }

    public function testStepsOfModulesJoinThePlanOfTheConverter(): void
    {
        $tmp = sys_get_temp_dir() . '/shpd_plan_' . uniqid();
        mkdir($tmp . '/config/configuration', 0755, true);
        try {
            // Krok projde kompilací konfigurace tak, jak ho uvidí zdroj dat
            // (jméno modulu, překlad) — plán převodníku je vedle něj.
            $resolver = new ModulePathResolver([self::MODULES, self::ROOT . '/tests/Fixtures/modules']);
            $modules = [ModuleLoader::loadModule($resolver->getPath('test.importPlanSteps'))];
            ConfigCompiler::compile($modules, $resolver, ['cs'], $tmp . '/config/configuration');
            $runtime = ConfigRuntime::load($tmp, 'cs');
            $compiled = $runtime->cfgItem(ConversionPlan::PLAN_STEPS_ITEM);
            $formats = $runtime->cfgItem(RecordFormats::CFG_ITEM);
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
        $this->assertIsArray($compiled);
        // Formát záznamů modulu jde stejnou cestou — vedle formátu převodníku.
        $this->assertSame(['shpd.test.record.v1' => ['class' => 'Shipard\\Module\\Test\\ImportPlanSteps\\TestRecordFormat']], $formats);
        $plan = ConversionPlan::fromConfig(self::configWith(
            $compiled,
            null,
            $formats + [DocumentRecordFormat::FORMAT => ['class' => DocumentRecordFormat::class]],
        ));

        // Kroky modulu jsou v plánu podle svého `order`, se jménem modulu a přeložené.
        $ids = array_map(static fn (PlanStep $s): string => $s->id, $plan->steps());
        $this->assertSame(['testProjects', 'testRecords'], array_slice($ids, -2));
        $this->assertSame('setup', $ids[0]);
        $step = $plan->step('testProjects');
        $this->assertSame('test.importPlanSteps', $step?->module);
        $this->assertSame('Testovací projekty', $step?->name);
        $this->assertSame(['setup'], $step?->requires);
        $this->assertSame('Testovací projekty', $plan->area('testProjects')?->name);
        $this->assertSame('testProjects', $plan->area('testProjects')?->step);
        // Oblast záznamů kroku z modulu nese formát modulu.
        $this->assertTrue($plan->area('testRecords')?->isRecords());
        $this->assertSame('shpd.test.record.v1', $plan->area('testRecords')?->format);
        // Vlastní kroky převodníku modul nenesou.
        $this->assertNull($plan->step('setup')?->module);
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables(), null, RecordFormats::fromConfig(self::configWith($compiled, null, $formats + [DocumentRecordFormat::FORMAT => ['class' => DocumentRecordFormat::class]]))));
    }

    public function testDataSourceBeforeUpgradeHasOnlyThePlanOfTheConverter(): void
    {
        // Zkompilovaná konfigurace bez cfgItemu kroků modulů (před `ds-upgrade`).
        $config = ConfigRuntimeFactory::fromItems([
            ConversionPlan::CFG_ITEM => ['steps' => [self::step('setup', [], [self::area('fiscalYears')], 10)]],
        ]);
        $this->assertSame(['setup'], array_map(static fn (PlanStep $s): string => $s->id, ConversionPlan::fromConfig($config)->steps()));

        // Hodnota, která není seznam, se nečte — plán se kvůli ní nerozbije.
        $config = ConfigRuntimeFactory::fromItems([
            ConversionPlan::CFG_ITEM => ['steps' => [self::step('setup', [], [self::area('fiscalYears')], 10)]],
            ConversionPlan::PLAN_STEPS_ITEM => 'contracts',
        ]);
        $this->assertCount(1, ConversionPlan::fromConfig($config)->steps());
    }

    public function testModuleKeyOfTheConvertersOwnStepIsIgnored(): void
    {
        $own = self::step('setup', [], [self::area('fiscalYears')], 10) + ['module' => 'facility.buildings'];
        $plan = ConversionPlan::fromConfig(self::configWith([], [$own]));
        $this->assertNull($plan->step('setup')?->module);
    }

    public function testViolationsOverAStepOfAModuleNameTheModule(): void
    {
        $own = [self::step('setup', [], [self::area('fiscalYears')], 10)];
        $load = static fn (array $moduleSteps): ConversionPlan => ConversionPlan::fromConfig(self::configWith($moduleSteps, $own));
        $refused = function (array $moduleSteps) use ($load): string {
            try {
                $load($moduleSteps);
                $this->fail('plan should be refused');
            } catch (\LogicException $e) {
                return $e->getMessage();
            }
        };
        $contracts = static fn (array $requires = ['setup'], array $areas = [], string $id = 'contracts'): array
            => self::step($id, $requires, $areas, 90) + ['module' => 'facility.buildings'];

        // Krok modulu, který pravidla splňuje.
        $plan = $load([$contracts(areas: [self::area('contracts')])]);
        $this->assertSame(['setup', 'contracts'], array_map(static fn (PlanStep $s): string => $s->id, $plan->steps()));
        $this->assertSame('facility.buildings', $plan->step('contracts')?->module);

        // `requires` na krok, který plán nemá.
        $this->assertSame(
            "Conversion plan: step 'contracts' requires unknown step 'places' (step 'contracts' of module 'facility.buildings')",
            $refused([$contracts(['places'], [self::area('contracts')])]),
        );
        // Kolize id kroku s plánem převodníku.
        $this->assertSame(
            "Conversion plan: step 'setup' is defined twice (step 'setup' of module 'facility.buildings')",
            $refused([$contracts([], [self::area('contracts')], 'setup')]),
        );
        // Kolize id oblasti s oblastí plánu převodníku.
        $this->assertSame(
            "Conversion plan: area 'fiscalYears' is defined twice (steps 'setup' and 'contracts') (step 'contracts' of module 'facility.buildings')",
            $refused([$contracts(areas: [self::area('fiscalYears')])]),
        );
        // Dva moduly se stejným krokem (kompilátor to chytá dřív — tady pojistka pravidel).
        $this->assertStringContainsString(
            "step 'contracts' is defined twice (step 'contracts' of module 'facility.buildings')",
            $refused([$contracts(areas: [self::area('contracts')]), $contracts(areas: [self::area('leases')])]),
        );
    }

    public function testViolationsAgainstTablesNameTheModuleOfTheStep(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('setup', [], [self::area('costCenters')], 10),
            self::step('contracts', ['setup'], [self::area('contracts', 'facility_buildings_ghosts')], 90) + ['module' => 'facility.buildings'],
        ]]);

        $violations = ConversionPlanRules::violations($plan, self::tables());
        $this->assertCount(1, $violations);
        $this->assertStringContainsString("area 'contracts'", $violations[0]);
        $this->assertStringEndsWith("(step 'contracts' of module 'facility.buildings')", $violations[0]);
    }

    public function testShapeErrorOfAStepOfAModuleNamesTheModule(): void
    {
        $bad = ['id' => 'contracts', 'module' => 'facility.buildings', 'areas' => [['id' => 'contracts']]];
        try {
            ConversionPlan::fromConfig(self::configWith([$bad], [self::step('setup', [], [self::area('fiscalYears')], 10)]));
            $this->fail('plan should be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame("Conversion plan: area 'contracts' has no table (a step of the module 'facility.buildings')", $e->getMessage());
        }
    }

    /** Formát oblasti záznamů registruje modul — bez registrace plán neplatí (#185 D126). */
    public function testRecordsAreaOfAModuleNeedsItsFormatRegistered(): void
    {
        $own = [self::step('setup', [], [self::area('fiscalYears')], 10)];
        $step = self::step('contracts', ['setup'], [
            self::records('contracts', ['format' => 'shpd.buildings.contract.v1', 'table' => 'facility_buildings_contracts']),
        ], 90) + ['module' => 'facility.buildings'];
        $config = static fn (array $formats): ConfigRuntime => ConfigRuntimeFactory::fromItems([
            ConversionPlan::CFG_ITEM => ['steps' => $own],
            ConversionPlan::PLAN_STEPS_ITEM => [$step],
            RecordFormats::CFG_ITEM => $formats,
        ]);

        $plan = ConversionPlan::fromConfig($config(['shpd.buildings.contract.v1' => ['class' => 'Any\\Format']]));
        $this->assertSame('shpd.buildings.contract.v1', $plan->area('contracts')?->format);

        try {
            ConversionPlan::fromConfig($config([DocumentRecordFormat::FORMAT => ['class' => DocumentRecordFormat::class]]));
            $this->fail('plan should be refused');
        } catch (\LogicException $e) {
            $this->assertSame(
                "Conversion plan: records area 'contracts' has unknown format 'shpd.buildings.contract.v1' (step 'contracts' of module 'facility.buildings')",
                $e->getMessage(),
            );
        }

        // Zdroj dat před `ds-upgrade`: registr chybí, plán se kvůli němu nerozbije.
        $before = ConfigRuntimeFactory::fromItems([ConversionPlan::CFG_ITEM => ['steps' => $own], ConversionPlan::PLAN_STEPS_ITEM => [$step]]);
        $this->assertNotNull(ConversionPlan::fromConfig($before)->area('contracts'));
    }

    public function testModuleFilterKeepsTheModuleOfAStep(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('setup', [], [self::area('fiscalYears')], 10),
            self::step('contracts', ['setup'], [
                self::area('contracts', extra: ['requiresModules' => ['facility.buildings']]),
                self::area('leases', extra: ['requiresModules' => ['facility.leases']]),
            ], 90) + ['module' => 'facility.buildings'],
        ]]);

        $visible = $plan->visibleFor(['facility.buildings']);
        $this->assertSame('facility.buildings', $visible->step('contracts')?->module);
        $this->assertSame(['fiscalYears', 'contracts'], array_map(static fn (PlanArea $a): string => $a->id, $visible->areas()));
        // Krok, kterému nezbyla oblast, zmizí i s modulem.
        $this->assertNull($plan->visibleFor([])->step('contracts'));
    }

    public function testDuplicateIdsAreViolations(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('setup', [], [self::area('fiscalYears')], 10),
            self::step('setup', [], [], 20),
            self::step('chart', [], [self::area('fiscalYears')], 30),
        ]]);

        $this->assertSame([
            "Conversion plan: step 'setup' is defined twice",
            "Conversion plan: area 'fiscalYears' is defined twice (steps 'setup' and 'chart')",
        ], ConversionPlanRules::structure($plan));
    }

    public function testRequiresMustNameExistingStepsWithoutACycle(): void
    {
        $unknown = ConversionPlan::fromArray(['steps' => [self::step('chart', ['setup'])]]);
        $this->assertSame(
            ["Conversion plan: step 'chart' requires unknown step 'setup'"],
            ConversionPlanRules::structure($unknown),
        );

        $cycle = ConversionPlan::fromArray(['steps' => [
            self::step('a', ['c'], [], 10),
            self::step('b', ['a'], [], 20),
            self::step('c', ['b'], [], 30),
            self::step('d', ['c'], [], 40),
        ]]);
        $this->assertSame([
            "Conversion plan: step 'a' requires itself through a cycle",
            "Conversion plan: step 'b' requires itself through a cycle",
            "Conversion plan: step 'c' requires itself through a cycle",
        ], ConversionPlanRules::structure($cycle));

        $self = ConversionPlan::fromArray(['steps' => [self::step('a', ['a'])]]);
        $this->assertSame(["Conversion plan: step 'a' requires itself through a cycle"], ConversionPlanRules::structure($self));
        // Závislé kroky se v cyklu nezacyklí.
        $this->assertCount(3, $cycle->dependentSteps('a'));
    }

    /** Odkazované oblasti (#185 D104, tasks/import-map-references.md U2). */
    public function testReferencesAreReadAndSurviveTheModuleFilter(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('chart', [], [
                self::area('accounts', 'economy_accounting_accounts', ['requiresModules' => ['economy.accounting']]),
                self::area('kinds', extra: ['requiresModules' => ['economy.codebooks']]),
            ], 10),
            self::step('codebooks', ['chart'], [
                self::area('bankAccounts', extra: ['references' => ['accounts', 'kinds'], 'requiresModules' => ['economy.codebooks']]),
            ], 20),
        ]]);

        $this->assertSame(['accounts', 'kinds'], $plan->area('bankAccounts')?->references);
        $this->assertSame([], $plan->area('accounts')?->references);
        $this->assertSame([], ConversionPlanRules::structure($plan));

        // Oblast, která zmizela s modulem, z odkazů ostatních vypadne — jako krok z `requires`.
        $visible = $plan->visibleFor(['economy.codebooks']);
        $this->assertSame(['kinds'], $visible->area('bankAccounts')?->references);
        $this->assertSame(['economy.codebooks'], $visible->area('bankAccounts')?->requiresModules);
        $this->assertSame([], ConversionPlanRules::structure($visible));
        // Nic nezmizelo → táž oblast.
        $this->assertSame($plan->area('bankAccounts'), $plan->visibleFor(['economy.codebooks', 'economy.accounting'])->area('bankAccounts'));

        foreach ([
            [['references' => 'accounts'], "references of the area 'bankAccounts' must be a list"],
            [['references' => ['a' => 'accounts']], "references of the area 'bankAccounts' must be a list"],
            [['references' => ['']], "references of the area 'bankAccounts' must be non-empty strings"],
            [['references' => [7]], "references of the area 'bankAccounts' must be non-empty strings"],
        ] as [$extra, $message]) {
            try {
                ConversionPlan::fromArray(['steps' => [self::step('codebooks', [], [self::area('bankAccounts', extra: $extra)])]]);
                $this->fail('references should be refused: ' . json_encode($extra));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /** Role oblasti v rozsahu převodu (#225 D2, tasks/import-scope-rules.md U1). */
    public function testScopeIsReadAndSurvivesTheModuleFilter(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('chart', [], [
                self::area('accounts', 'economy_accounting_accounts', ['scope' => ['with' => ['kinds']]]),
                self::area('kinds', extra: ['requiresModules' => ['economy.codebooks']]),
                self::area('always', extra: ['scope' => ['always' => true]]),
            ], 10),
            self::step('documents', ['chart'], [
                self::area('centers', extra: ['optional' => true, 'scope' => ['extraOf' => 'documents']]),
                self::area('documents', extra: [
                    'scope' => ['choice' => true, 'with' => ['accounts', 'kinds']],
                    'requiresModules' => ['docs.core'],
                ]),
            ], 20),
        ]]);
        $this->assertSame([], ConversionPlanRules::structure($plan));

        // Bez klíče je oblast podklad.
        $kinds = $plan->area('kinds')?->scope;
        $this->assertTrue($kinds?->isUnderlay());
        $this->assertFalse($kinds?->isSelectable());
        $this->assertSame([], $kinds?->with);
        // Podklad smí mít `with`.
        $this->assertTrue($plan->area('accounts')?->scope->isUnderlay());
        $this->assertSame(['kinds'], $plan->area('accounts')?->scope->with);
        $this->assertTrue($plan->area('always')?->scope->always);
        $this->assertFalse($plan->area('always')?->scope->isUnderlay());
        $documents = $plan->area('documents')?->scope;
        $this->assertTrue($documents?->choice);
        $this->assertTrue($documents?->isSelectable());
        $this->assertSame(['accounts', 'kinds'], $documents?->with);
        $centers = $plan->area('centers')?->scope;
        $this->assertSame('documents', $centers?->extraOf);
        $this->assertTrue($centers?->isExtra());
        $this->assertTrue($centers?->isSelectable());

        // Oblast, která zmizela s modulem, vypadne i z `with`…
        $visible = $plan->visibleFor(['docs.core']);
        $this->assertSame(['accounts'], $visible->area('documents')?->scope->with);
        $this->assertTrue($visible->area('documents')?->scope->choice);
        $this->assertSame([], $visible->area('accounts')?->scope->with);
        $this->assertSame([], ConversionPlanRules::structure($visible));
        // …a doplněk, jehož volba zmizela, je podklad.
        $withoutChoice = $plan->visibleFor(['economy.codebooks']);
        $this->assertNull($withoutChoice->area('centers')?->scope->extraOf);
        $this->assertTrue($withoutChoice->area('centers')?->scope->isUnderlay());
        $this->assertSame([], ConversionPlanRules::structure($withoutChoice));
        // Nic nezmizelo → táž oblast.
        $this->assertSame($plan->area('documents'), $plan->visibleFor(['docs.core', 'economy.codebooks'])->area('documents'));
        // Role přežije i zúžení odkazů.
        $this->assertTrue($plan->area('documents')?->withReferences([])->scope->choice);

        foreach ([
            [['scope' => 'choice'], "scope of the area 'bankAccounts' must be an object"],
            [['scope' => ['choice']], "scope of the area 'bankAccounts' must be an object"],
            [['scope' => ['chosen' => true]], "scope of the area 'bankAccounts' has an unknown key 'chosen'"],
            [['scope' => ['choice' => 1]], "scope.choice of the area 'bankAccounts' must be a boolean"],
            [['scope' => ['always' => 'yes']], "scope.always of the area 'bankAccounts' must be a boolean"],
            [['scope' => ['extraOf' => '']], "scope.extraOf of the area 'bankAccounts' must be a non-empty string"],
            [['scope' => ['with' => 'accounts']], "scope.with of the area 'bankAccounts' must be a list"],
            [['scope' => ['with' => [7]]], "scope.with of the area 'bankAccounts' must be non-empty strings"],
            [['scope' => ['description' => ' ']], "scope.description of the area 'bankAccounts' must be a non-empty string"],
            [['scope' => ['preselected' => 'yes']], "scope.preselected of the area 'bankAccounts' must be a boolean"],
        ] as [$extra, $message]) {
            try {
                ConversionPlan::fromArray(['steps' => [self::step('codebooks', [], [self::area('bankAccounts', extra: $extra)])]]);
                $this->fail('scope should be refused: ' . json_encode($extra));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /** Pravidla role v rozsahu (#225 D2): role se vylučují, doplněk míří na volbu a je volitelný. */
    public function testScopeRules(): void
    {
        $violationsOf = static function (array $scope, array $extra = []): array {
            return ConversionPlanRules::structure(ConversionPlan::fromArray(['steps' => [
                self::step('chart', [], [
                    self::area('accounts', 'economy_accounting_accounts'),
                    self::area('persons', 'base_persons_persons', ['scope' => ['choice' => true]]),
                    self::area('centers', extra: ['scope' => $scope] + $extra),
                ]),
            ]]));
        };
        $this->assertSame([], $violationsOf(['extraOf' => 'persons'], ['optional' => true]));
        $this->assertSame([], $violationsOf(['choice' => true, 'with' => ['accounts', 'persons']]));
        // Věta pod volbou a předvybraný doplněk — jen pro průvodce rozsahem.
        $this->assertSame([], $violationsOf(['extraOf' => 'persons', 'preselected' => true, 'description' => 'Centers on documents.'], ['optional' => true]));
        $this->assertSame([], $violationsOf(['choice' => true, 'description' => 'Centers.']));

        foreach ([
            [['choice' => true, 'always' => true], [], "scope of the area 'centers' may be only one of choice, always and extraOf"],
            [['choice' => true, 'extraOf' => 'persons'], ['optional' => true], "scope of the area 'centers' may be only one of choice, always and extraOf"],
            [['always' => true, 'extraOf' => 'persons'], ['optional' => true], "scope of the area 'centers' may be only one of choice, always and extraOf"],
            [['extraOf' => 'centers'], ['optional' => true], "area 'centers' is an extra of itself"],
            [['extraOf' => 'nonsense'], ['optional' => true], "area 'centers' is an extra of the unknown area 'nonsense'"],
            [['extraOf' => 'accounts'], ['optional' => true], "area 'centers' is an extra of the area 'accounts', which is not a choice"],
            [['extraOf' => 'persons'], [], "area 'centers' is an extra of a choice, so it must be optional"],
            [['with' => ['centers']], [], "area 'centers' names itself in scope.with"],
            [['with' => ['nonsense']], [], "area 'centers' names the unknown area 'nonsense' in scope.with"],
            [['with' => ['accounts', 'accounts']], [], "area 'centers' names 'accounts' in scope.with twice"],
            [['description' => 'Centers.'], [], "area 'centers' has scope.description, but it is neither a choice nor an extra"],
            [['choice' => true, 'preselected' => true], [], "area 'centers' has scope.preselected, but it is not an extra of a choice"],
        ] as [$scope, $extra, $message]) {
            $this->assertSame(["Conversion plan: {$message}"], $violationsOf($scope, $extra), json_encode($scope));
        }
    }

    public function testReferencedAreaIsConvertedEarlier(): void
    {
        $plan = static fn (array $references, string $area = 'bankAccounts'): ConversionPlan => ConversionPlan::fromArray(['steps' => [
            self::step('setup', [], [
                self::settings('parameters', ['economy.vatAgenda']),
                self::area('fiscalYears', 'economy_codebooks_fiscal_years', $area === 'fiscalYears' ? ['references' => $references] : []),
            ], 10),
            self::step('chart', ['setup'], [self::area('accounts', 'economy_accounting_accounts')], 20),
            self::step('codebooks', ['chart'], [
                self::area('units'),
                self::area('bankAccounts', extra: $area === 'bankAccounts' ? ['references' => $references] : []),
                self::area('costCenters'),
            ], 30),
            self::step('persons', ['chart'], [self::area('persons', 'base_persons_persons')], 40),
            self::step('items', ['codebooks'], [self::area('items', extra: $area === 'items' ? ['references' => $references] : [])], 50),
        ]]);

        // Krok z `requires`, krok jen tranzitivně a dřívější oblast téhož kroku.
        $this->assertSame([], ConversionPlanRules::structure($plan(['accounts', 'fiscalYears', 'units'])));
        $this->assertSame([], ConversionPlanRules::structure($plan(['accounts', 'units', 'fiscalYears', 'bankAccounts'], 'items')));

        foreach ([
            'neexistující oblast' => [['currencies'], "area 'bankAccounts' references unknown area 'currencies'"],
            'sama na sebe' => [['bankAccounts'], "area 'bankAccounts' references itself"],
            'oblast settings' => [['parameters'], "area 'bankAccounts' references the settings area 'parameters', which has no rows"],
            'pozdější krok' => [['items'], "area 'bankAccounts' references the area 'items' of the step 'items', which the step 'codebooks' does not require"],
            'souběžný krok' => [['persons'], "area 'bankAccounts' references the area 'persons' of the step 'persons', which the step 'codebooks' does not require"],
            'pozdější oblast téhož kroku' => [['costCenters'], "area 'bankAccounts' references the area 'costCenters', which comes later in the same step"],
            'dvakrát totéž' => [['accounts', 'accounts'], "area 'bankAccounts' names the referenced area 'accounts' twice"],
        ] as $case => [$references, $violation]) {
            $this->assertSame(["Conversion plan: {$violation}"], ConversionPlanRules::structure($plan($references)), $case);
        }

        // Krok bez `requires` neodkazuje ani na dřívější krok podle pořadí.
        $this->assertSame(
            ["Conversion plan: area 'fiscalYears' references the area 'accounts' of the step 'chart', which the step 'setup' does not require"],
            ConversionPlanRules::structure($plan(['accounts'], 'fiscalYears')),
        );

        $settings = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('fiscalYears', 'economy_codebooks_fiscal_years'),
            self::settings('parameters', ['economy.vatAgenda'], ['references' => ['fiscalYears']]),
        ])]]);
        $this->assertSame(
            ["Conversion plan: settings area 'parameters' must not have references"],
            ConversionPlanRules::structure($settings),
        );
    }

    public function testTargetTableMustExistWithAKeyAndLineage(): void
    {
        $tables = self::tables();
        $plan = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('costCenters', 'economy_codebooks_cost_centers'),
            self::area('unknown', 'economy_codebooks_nothing'),
            // Tabulka s přirozeným klíčem bez původu záznamu.
            self::area('workOrderKinds', 'economy_work_orders_kinds'),
            // Tabulka bez přirozeného klíče.
            self::area('sources', 'imports_core_snapshots'),
        ])]]);

        $this->assertNotNull($tables['economy_work_orders_kinds']->exchangeKey);
        $this->assertNull($tables['imports_core_snapshots']->exchangeKey);
        $this->assertSame([
            "Conversion plan: area 'unknown' targets unknown table 'economy_codebooks_nothing'",
            "Conversion plan: target table 'economy_work_orders_kinds' of area 'workOrderKinds' has no record lineage (source_kind + source_ref)",
            "Conversion plan: target table 'imports_core_snapshots' of area 'sources' has no exchangeKey",
        ], ConversionPlanRules::violations($plan, $tables));
    }

    /** @return list<string> tabulky s registrovanou Document třídou */
    private static function documentTables(): array
    {
        $tables = [];
        foreach (ModuleLoader::loadAllModules(new ModulePathResolver([self::MODULES])) as $module) {
            foreach ($module->documentClasses as $registration) {
                $tables[] = (string) ($registration['table'] ?? '');
            }
        }
        return array_values(array_unique($tables));
    }

    public function testChildrenAndDecisionsAreReadAndSurviveTheModuleFilter(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('setup', [], [self::area('fiscalYears', 'economy_codebooks_fiscal_years', [
                'children' => [['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year']],
                'decisions' => 'firstYear',
                'requiresModules' => ['economy.codebooks'],
            ])]),
            self::step('codebooks', ['setup'], [self::area('costCenters')]),
        ]]);

        foreach ([$plan, $plan->visibleFor(['economy.codebooks'])] as $read) {
            $area = $read->area('fiscalYears');
            $this->assertNotNull($area);
            $this->assertCount(1, $area->children);
            $this->assertInstanceOf(PlanChild::class, $area->children[0]);
            $this->assertSame('fiscal_year', $area->child('economy_codebooks_fiscal_months')?->foreignKey);
            $this->assertNull($area->child('economy_codebooks_cost_centers'));
            $this->assertSame(PlanArea::DECISIONS_FIRST_YEAR, $area->decisions);
            $this->assertTrue($area->hasDerivedDecisions());
            $this->assertSame('fiscalYears', $read->firstYearArea()?->id);
            $this->assertSame([true, false, false, false], [
                $read->hasDerivedDecisions('fiscalYears'),
                $read->hasDerivedDecisions('costCenters'),
                $read->hasDerivedDecisions('unknown'),
                $read->hasDerivedDecisions(null),
            ]);
        }
        // Bez modulu oblasti plán žádnou oblast s odvozenými rozhodnutími nemá.
        $this->assertNull($plan->visibleFor([])->firstYearArea());
        $plain = $plan->area('costCenters');
        $this->assertSame([], $plain?->children);
        $this->assertNull($plain?->decisions);
        $this->assertFalse($plain?->hasDerivedDecisions());
        $this->assertSame([], ConversionPlanRules::structure($plan));
    }

    public function testChildTableOncePerAreaAndDecisionsOncePerPlan(): void
    {
        $months = ['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year'];
        $plan = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('fiscalYears', 'economy_codebooks_fiscal_years', ['children' => [$months, $months], 'decisions' => 'firstYear']),
            self::area('years', 'economy_codebooks_fiscal_years', [
                'children' => [['table' => 'economy_codebooks_fiscal_years', 'foreignKey' => 'id']],
                'decisions' => 'firstYear',
            ]),
            self::area('costCenters', extra: ['decisions' => 'lastYear']),
        ])]]);

        $this->assertSame([
            "Conversion plan: area 'fiscalYears' names the child table 'economy_codebooks_fiscal_months' twice",
            "Conversion plan: area 'years' names its own table 'economy_codebooks_fiscal_years' as a child",
            "Conversion plan: decisions are derived in two areas ('fiscalYears' and 'years') — at most one may have them",
            "Conversion plan: area 'costCenters' has unknown decisions 'lastYear'",
            "Conversion plan: decisions are derived in two areas ('fiscalYears' and 'costCenters') — at most one may have them",
        ], ConversionPlanRules::structure($plan));
    }

    public function testChildTableNeedsLineageADocumentClassAndAReferenceToTheAreaTable(): void
    {
        $tables = self::tables();
        $plan = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('fiscalYears', 'economy_codebooks_fiscal_years', ['children' => [
                ['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year'],
                ['table' => 'economy_codebooks_nothing', 'foreignKey' => 'fiscal_year'],
            ]]),
            self::area('costCenters', 'economy_codebooks_cost_centers', ['children' => [
                // Sloupec odkazuje na jinou tabulku než na tabulku oblasti.
                ['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year'],
            ]]),
            self::area('accounts', 'economy_accounting_accounts', ['children' => [
                // Sloupec bez reference a sloupec, který tabulka nemá.
                ['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'date_begin'],
                // Tabulka bez původu záznamu.
                ['table' => 'economy_work_orders_kinds', 'foreignKey' => 'account'],
            ]]),
        ])]]);

        $this->assertSame('economy_codebooks_fiscal_years', self::reference($tables['economy_codebooks_fiscal_months'], 'fiscal_year'));
        $this->assertSame([
            "Conversion plan: area 'fiscalYears' names unknown child table 'economy_codebooks_nothing'",
            "Conversion plan: column 'fiscal_year' of child table 'economy_codebooks_fiscal_months' does not reference 'economy_codebooks_cost_centers', the table of area 'costCenters'",
            "Conversion plan: column 'date_begin' of child table 'economy_codebooks_fiscal_months' does not reference 'economy_accounting_accounts', the table of area 'accounts'",
            "Conversion plan: child table 'economy_work_orders_kinds' of area 'accounts' has no record lineage (source_kind + source_ref)",
            "Conversion plan: child table 'economy_work_orders_kinds' of area 'accounts' has no column 'account'",
        ], ConversionPlanRules::violations($plan, $tables));

        // Document třídu jde hlídat jen tam, kde jsou registrace po ruce.
        $single = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('fiscalYears', 'economy_codebooks_fiscal_years', ['children' => [
                ['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year'],
            ]]),
        ])]]);
        $this->assertSame([], ConversionPlanRules::violations($single, $tables, ['economy_codebooks_fiscal_months']));
        $this->assertSame(
            ["Conversion plan: child table 'economy_codebooks_fiscal_months' of area 'fiscalYears' has no Document class"],
            ConversionPlanRules::violations($single, $tables, ['economy_codebooks_fiscal_years']),
        );
    }

    public function testChildTableWithoutItsModuleIsHiddenWithItsPreviewColumns(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('fiscalYears', 'economy_codebooks_fiscal_years', [
                'children' => [
                    ['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year', 'requiresModules' => ['economy.accounting']],
                ],
                'preview' => ['kind' => 'table', 'columns' => [
                    ['column' => 'name'],
                    ['count' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year', 'label' => 'Months'],
                    ['list' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year', 'column' => 'date_begin', 'label' => 'Starts'],
                ]],
                'requiresModules' => ['economy.codebooks'],
            ]),
        ])]]);

        $read = $plan->area('fiscalYears');
        $this->assertSame(['economy.accounting'], $read?->children[0]->requiresModules);
        $this->assertSame([], $read?->hiddenChildren);
        $this->assertSame([], ConversionPlanRules::structure($plan));
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));

        // S modulem zůstává tabulka i sloupce náhledu.
        $full = $plan->visibleFor(['economy.codebooks', 'economy.accounting'])->area('fiscalYears');
        $this->assertNotNull($full?->child('economy_codebooks_fiscal_months'));
        $this->assertCount(3, $full?->preview?->columns ?? []);
        $this->assertSame([], $full?->hiddenChildren);

        // Bez modulu tabulka zmizí i se sloupci náhledu nad ní; oblast zůstává.
        $visible = $plan->visibleFor(['economy.codebooks']);
        $area = $visible->area('fiscalYears');
        $this->assertNotNull($area);
        $this->assertSame([], $area->children);
        $this->assertSame(['economy_codebooks_fiscal_months'], $area->hiddenChildren);
        $this->assertSame(['name'], array_map(static fn (PreviewColumn $c): string => $c->id(), $area->preview?->columns ?? []));
        $this->assertSame(['economy.codebooks'], $area->requiresModules);
        $this->assertSame([], ConversionPlanRules::structure($visible));
    }

    public function testModulesOfAChildTableAreModuleIds(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('fiscalYears', 'economy_codebooks_fiscal_years', ['children' => [
                ['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year', 'requiresModules' => ['economy.accounting', 'accounting', 'Economy.x']],
            ]]),
        ])]]);

        $this->assertSame([
            "Conversion plan: child table 'economy_codebooks_fiscal_months' of the area 'fiscalYears' requires 'accounting', which is not a module id",
            "Conversion plan: child table 'economy_codebooks_fiscal_months' of the area 'fiscalYears' requires 'Economy.x', which is not a module id",
        ], ConversionPlanRules::structure($plan));
    }

    // ── Oblast se stromem (#185 D123) ───────────────────────────────────────

    public function testTreeColumnIsReadAndSurvivesTheModuleFilter(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('places', [], [
                self::area('kinds', 'base_places_kinds', ['fromSource' => false, 'requiresModules' => ['economy.codebooks']]),
                self::area('other', extra: ['requiresModules' => ['economy.accounting']]),
                self::area('places', 'base_places_places', ['treeColumn' => 'parent', 'references' => ['kinds', 'other']]),
            ], 10),
        ]]);

        $this->assertSame('parent', $plan->area('places')?->treeColumn);
        $this->assertNull($plan->area('kinds')?->treeColumn);
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));

        // Filtr modulů staví oblast znovu (užší `references`) — sloupec stromu s ní zůstává.
        $visible = $plan->visibleFor(['economy.codebooks']);
        $this->assertSame(['kinds'], $visible->area('places')?->references);
        $this->assertSame('parent', $visible->area('places')?->treeColumn);

        foreach ([7, '', ['parent']] as $invalid) {
            try {
                ConversionPlan::fromArray(['steps' => [self::step('places', [], [self::area('places', 'base_places_places', ['treeColumn' => $invalid])])]]);
                $this->fail('treeColumn must be a non-empty string');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("treeColumn of the area 'places' must be a non-empty string", $e->getMessage());
            }
        }
    }

    /** Návrh podle předpony klíče (#225 D5): tvar pravidla, jeho místo a sloupce podmínky. */
    public function testProposeByPrefixIsReadAndFollowsTheRules(): void
    {
        $planOf = static fn (array $area): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('chart', [], [$area])]]);
        $accounts = static fn (mixed $rule, array $extra = []): array => self::area('accounts', 'economy_accounting_accounts', ['proposeByPrefix' => $rule] + $extra);

        $plan = $planOf($accounts(['length' => 3, 'where' => ['account_level' => 4]]));
        $rule = $plan->area('accounts')?->proposeByPrefix;
        $this->assertSame(3, $rule?->length);
        $this->assertSame(['account_level' => 4], $rule?->where);
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
        // Filtr modulů staví oblast znovu — pravidlo s ní zůstává.
        $this->assertSame(3, $plan->visibleFor([])->area('accounts')?->proposeByPrefix?->length);
        $this->assertNull($planOf(self::area('accounts', 'economy_accounting_accounts'))->area('accounts')?->proposeByPrefix);

        foreach ([
            'must be an object' => 3,
            "has unknown keys: column" => ['length' => 3, 'column' => 'number'],
            "needs 'length' between 1 and 20" => ['length' => 0],
            "needs 'length' between 1 and 20 " => ['where' => ['account_level' => 4]],
            "'where' must be an object" => ['length' => 3, 'where' => ['account_level']],
            "'where' must map column names" => ['length' => 3, 'where' => ['account_level' => [4]]],
        ] as $message => $invalid) {
            try {
                $planOf($accounts($invalid));
                $this->fail("proposeByPrefix must be refused: {$message}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("area 'accounts': 'proposeByPrefix'", $e->getMessage());
                $this->assertStringContainsString(trim($message), $e->getMessage());
            }
        }

        // Sloupec podmínky musí tabulka mít.
        $this->assertContains(
            "Conversion plan: proposeByPrefix of the area 'accounts': 'nope' is not a column of 'economy_accounting_accounts'",
            ConversionPlanRules::violations($planOf($accounts(['length' => 3, 'where' => ['nope' => 1]])), self::tables()),
        );
        // Oblast bez mapy cíle nenavrhuje.
        $this->assertContains(
            "Conversion plan: area 'accounts' has proposeByPrefix, but only a table area with a map proposes targets",
            ConversionPlanRules::structure($planOf($accounts(['length' => 3], ['fromSource' => false, 'standard' => 'accountChart']))),
        );
    }

    /**
     * Jiný klíč při řešení konfliktu (#225 D12): výchozí je dovoleno,
     * `renameKey: false` to oblasti zakáže — ve skutečném plánu účtům
     * (číslo je identita v osnově) a fiskálním rokům.
     */
    public function testRenameKeyIsAllowedUnlessTheAreaForbidsIt(): void
    {
        $planOf = static fn (array $area): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('chart', [], [$area])]]);
        $accounts = static fn (array $extra = []): array => self::area('accounts', 'economy_accounting_accounts', $extra);

        $this->assertTrue($planOf($accounts())->area('accounts')?->allowsRenameKey());
        $forbidden = $planOf($accounts(['renameKey' => false]));
        $this->assertFalse($forbidden->area('accounts')?->allowsRenameKey());
        $this->assertSame([], ConversionPlanRules::structure($forbidden));
        // Filtr modulů staví oblast znovu — zákaz s ní zůstává.
        $this->assertFalse($forbidden->visibleFor([])->area('accounts')?->allowsRenameKey());
        // Oblast bez mapy pod klíčem nezakládá: klíč jí změnit nejde a zákaz je porušení.
        $noMap = $planOf($accounts(['fromSource' => false, 'standard' => 'accountChart']));
        $this->assertFalse($noMap->area('accounts')?->allowsRenameKey());
        $this->assertContains(
            "Conversion plan: area 'accounts' has renameKey: false, but only a table area with a map creates records under a key",
            ConversionPlanRules::structure($planOf($accounts(['renameKey' => false, 'fromSource' => false, 'standard' => 'accountChart']))),
        );

        $real = ConversionPlan::fromConfig(null);
        $forbiddenAreas = [];
        foreach ($real->areas() as $area) {
            if ($area->kind === PlanArea::KIND_TABLE && $area->fromSource && !$area->allowsRenameKey()) {
                $forbiddenAreas[] = $area->id;
            }
        }
        sort($forbiddenAreas);
        $this->assertSame(['accounts', 'fiscalYears'], $forbiddenAreas);
    }

    /**
     * Výběr cíle v řádku (#225 D9): tvar vlastnosti, kdo ji smí mít, a ve
     * skutečném plánu doplňku ji má jen oblast, jejíž cílová tabulka má
     * v některém modulu lookup — a naopak každá taková oblast s mapou.
     */
    public function testTargetChoiceIsReadAndNeedsALookupOfTheTargetTable(): void
    {
        $planOf = static fn (array $area): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('chart', [], [$area])]]);
        $accounts = static fn (mixed $choice, array $extra = []): array => self::area('accounts', 'economy_accounting_accounts', ['targetChoice' => $choice] + $extra);

        $this->assertNull($planOf(self::area('accounts', 'economy_accounting_accounts'))->area('accounts')?->targetChoice);
        $this->assertNull($planOf($accounts(false))->area('accounts')?->targetChoice);
        $this->assertNull($planOf($accounts(true))->area('accounts')?->targetChoice?->label);
        $plan = $planOf($accounts(['label' => 'Decide accounts']));
        $this->assertSame('Decide accounts', $plan->area('accounts')?->targetChoice?->label);
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
        // Filtr modulů staví oblast znovu — vlastnost s ní zůstává.
        $this->assertSame('Decide accounts', $plan->visibleFor([])->area('accounts')?->targetChoice?->label);

        foreach ([
            "must be true or an object with 'label'" => 'yes',
            'has unknown keys: viewer' => ['label' => 'x', 'viewer' => 'y'],
            "needs a non-empty 'label'" => ['label' => ' '],
        ] as $message => $invalid) {
            try {
                $planOf($accounts($invalid));
                $this->fail("targetChoice must be refused: {$message}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("area 'accounts': 'targetChoice' {$message}", $e->getMessage());
            }
        }
        // Oblast bez mapy nemá co vybírat.
        $this->assertContains(
            "Conversion plan: area 'accounts' has targetChoice, but only a table area with a map has targets to choose",
            ConversionPlanRules::structure($planOf($accounts(true, ['fromSource' => false, 'standard' => 'accountChart']))),
        );

        // Skutečný plán proti registracím lookupů ve stromu modulů.
        $lookups = [];
        foreach (glob(self::MODULES . '/*/*/module.jsonc') ?: [] as $path) {
            foreach (JsoncParser::parseFile($path)['lookups'] ?? [] as $lookup) {
                $lookups[(string) ($lookup['table'] ?? '')] = true;
            }
        }
        $checked = 0;
        foreach (ConversionPlan::fromArray(ConfigLocalizer::localize(JsoncParser::parseFile(self::PLAN_FILE), 'cs'))->areas() as $area) {
            if ($area->kind !== PlanArea::KIND_TABLE || !$area->fromSource || $area->hasDerivedDecisions()) {
                $this->assertNull($area->targetChoice, "oblast {$area->id} výběr cíle mít nemá");
                continue;
            }
            $this->assertSame(
                isset($lookups[(string) $area->table]),
                $area->targetChoice !== null,
                "oblast {$area->id}: targetChoice právě tehdy, když má tabulka {$area->table} lookup",
            );
            $checked++;
        }
        $this->assertGreaterThanOrEqual(8, $checked);
    }

    /** Návrh podle sloupce (#225 D18): tvar pravidla, sloupce proti tabulce a skutečný plán. */
    /** #225 D16: co volba způsobu oblasti znamená, říká plán větou pro průvodce. */
    public function testModeHintIsReadAsANonEmptySentence(): void
    {
        $planOf = static fn (mixed $hint): ConversionPlan => ConversionPlan::fromArray(['steps' => [
            self::step('chart', [], [self::area('centers', 'economy_codebooks_cost_centers', ['modeHint' => $hint])]),
        ]]);

        $this->assertNull(ConversionPlan::fromArray(['steps' => [self::step('chart', [], [self::area('centers')])]])->area('centers')?->modeHint);
        $plan = $planOf(' Defaults = four kinds. ');
        $this->assertSame('Defaults = four kinds.', $plan->area('centers')?->modeHint);
        $this->assertSame('Defaults = four kinds.', $plan->visibleFor([])->area('centers')?->modeHint);

        foreach (['', '  ', 5, ['text']] as $invalid) {
            try {
                $planOf($invalid);
                $this->fail('Neplatná nápověda způsobu měla být odmítnuta.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("'modeHint' must be a non-empty string", $e->getMessage());
            }
        }
    }

    public function testProposeByColumnIsReadAndItsColumnsMustExist(): void
    {
        $planOf = static fn (array $area): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('chart', [], [$area])]]);
        $centers = static fn (mixed $rule, array $extra = []): array => self::area('centers', 'economy_codebooks_cost_centers', ['proposeByColumn' => $rule] + $extra);

        $this->assertNull($planOf(self::area('centers'))->area('centers')?->proposeByColumn);
        // Jméno sloupce je zkratka objektu bez `filled`.
        $short = $planOf($centers('name'))->area('centers')?->proposeByColumn;
        $this->assertSame(['name', []], [$short?->column, $short?->filled]);
        $plan = $planOf($centers(['column' => 'name', 'filled' => ['code']]));
        $rule = $plan->area('centers')?->proposeByColumn;
        $this->assertSame(['name', ['code']], [$rule?->column, $rule?->filled]);
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
        $this->assertSame('name', $plan->visibleFor([])->area('centers')?->proposeByColumn?->column);

        foreach ([
            "must be a column name or an object with 'column'" => 7,
            'has unknown keys: where' => ['column' => 'name', 'where' => []],
            "needs 'column' with a column name" => ['column' => 'na me'],
            "'filled' must be a list of column names" => ['column' => 'name', 'filled' => 'code'],
        ] as $message => $invalid) {
            try {
                $planOf($centers($invalid));
                $this->fail("proposeByColumn must be refused: {$message}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        // Sloupce musí tabulka mít; oblast bez mapy nic nenavrhuje.
        $violations = ConversionPlanRules::violations($planOf($centers(['column' => 'kind', 'filled' => ['nope']])), self::tables());
        $this->assertContains("Conversion plan: proposeByColumn of the area 'centers': 'kind' is not a column of 'economy_codebooks_cost_centers'", $violations);
        $this->assertContains("Conversion plan: proposeByColumn of the area 'centers': 'nope' is not a column of 'economy_codebooks_cost_centers'", $violations);
        $this->assertContains(
            "Conversion plan: area 'accounts' has proposeByColumn, but only a table area with a map proposes targets",
            ConversionPlanRules::structure($planOf(self::area('accounts', 'economy_accounting_accounts', ['proposeByColumn' => 'name', 'fromSource' => false, 'standard' => 'accountChart']))),
        );

        // Skutečný plán: druhy položek podle typu, jen systémové.
        $real = ConversionPlan::fromArray(ConfigLocalizer::localize(JsoncParser::parseFile(self::PLAN_FILE), 'cs'));
        $kinds = $real->area('itemKinds')?->proposeByColumn;
        $this->assertSame(['item_type', ['system_code']], [$kinds?->column, $kinds?->filled]);
    }

    /** Upozornění na sloučení (#225 D13): vlastnost oblasti s mapou; skutečný plán ji má u Účtů. */
    public function testMergeWarningBelongsToAnAreaWithAMap(): void
    {
        $planOf = static fn (array $area): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('chart', [], [$area])]]);
        $accounts = static fn (mixed $warn, array $extra = []): array => self::area('accounts', 'economy_accounting_accounts', ['warnMerge' => $warn] + $extra);

        $this->assertNull($planOf(self::area('accounts', 'economy_accounting_accounts'))->area('accounts')?->warnMerge);
        $plan = $planOf($accounts(true));
        $this->assertNotNull($plan->area('accounts')?->warnMerge);
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
        // Filtr modulů staví oblast znovu — vlastnost s ní zůstává.
        $this->assertNotNull($plan->visibleFor([])->area('accounts')?->warnMerge);
        $this->assertContains(
            "Conversion plan: area 'accounts' has warnMerge, but only a table area with a map has map entries",
            ConversionPlanRules::structure($planOf($accounts(true, ['fromSource' => false, 'standard' => 'accountChart']))),
        );

        $real = ConversionPlan::fromArray(ConfigLocalizer::localize(JsoncParser::parseFile(self::PLAN_FILE), 'cs'));
        $warned = array_values(array_filter($real->areas(), static fn (PlanArea $area): bool => $area->warnMerge !== null));
        $this->assertSame(['accounts'], array_map(static fn (PlanArea $area): string => $area->id, $warned));
        $this->assertSame(
            '14 účtů se sloučí do 602100 Tržby z prodeje služeb. V účetnictví je pak nerozlišíš.',
            $warned[0]->warnMerge?->sentence(14, '602100 Tržby z prodeje služeb', 'cs', ''),
        );
    }

    /**
     * Upozornění na ztracené závislé záznamy (#225 D20): vlastnost oblasti
     * s mapou a závislými tabulkami; skutečný plán ji má u Druhů položek.
     */
    public function testLostChildrenWarningBelongsToAnAreaWithAMapAndChildren(): void
    {
        $planOf = static fn (array $area): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('items', [], [$area])]]);
        $children = ['children' => [['table' => 'economy_accounting_rules', 'foreignKey' => 'item_kind']]];
        $kinds = static fn (mixed $warn, array $extra = []): array
            => self::area('itemKinds', 'economy_items_kinds', ['warnLostChildren' => $warn] + $extra);
        $notice = ['notice' => '{count, plural, one {# kind loses} other {# kinds lose}} the rules — {mode}, {wizard}.'];

        $this->assertNull($planOf(self::area('itemKinds', 'economy_items_kinds'))->area('itemKinds')?->warnLostChildren);
        $plan = $planOf($kinds($notice, $children));
        $warning = $plan->area('itemKinds')?->warnLostChildren;
        $this->assertSame('2 kinds lose the rules — From the source, Wizard.', $warning?->sentence(2, 'From the source', 'Wizard', 'en'));
        $this->assertSame('1 kind loses the rules — From the source, Wizard.', $warning?->sentence(1, 'From the source', 'Wizard', 'en'));
        // Nic se neztrácí — věta není.
        $this->assertNull($warning?->sentence(0, 'From the source', 'Wizard', 'en'));
        // Filtr modulů staví oblast znovu — vlastnost s ní zůstává, i když závislou tabulku skryje.
        $this->assertNotNull($plan->visibleFor([])->area('itemKinds')?->warnLostChildren);

        $rule = "Conversion plan: area 'itemKinds' has warnLostChildren, but only a table area with a map and children has dependent records to lose";
        $this->assertNotContains($rule, ConversionPlanRules::structure($plan));
        $this->assertContains($rule, ConversionPlanRules::structure($planOf($kinds($notice))));
        $this->assertContains($rule, ConversionPlanRules::structure($planOf($kinds($notice, $children + ['fromSource' => false, 'standard' => 'itemKinds']))));
        foreach ([true, [], ['notice' => ' '], ['notice' => 'x', 'other' => 1], 'text'] as $invalid) {
            try {
                $planOf($kinds($invalid, $children));
                $this->fail('warnLostChildren must be refused: ' . json_encode($invalid));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("area 'itemKinds': 'warnLostChildren'", $e->getMessage());
            }
        }

        $real = ConversionPlan::fromArray(ConfigLocalizer::localize(JsoncParser::parseFile(self::PLAN_FILE), 'cs'));
        $warned = array_values(array_filter($real->areas(), static fn (PlanArea $area): bool => $area->warnLostChildren !== null));
        $this->assertSame(['itemKinds'], array_map(static fn (PlanArea $area): string => $area->id, $warned));
        $say = static fn (int $count): ?string => $warned[0]->warnLostChildren?->sentence($count, 'Ze starého systému', 'Co chci převést', 'cs');
        $this->assertSame('U 1 druhu se nepřevedou jejich pravidla účtování. Zachováš je volbou Ze starého systému v Co chci převést.', $say(1));
        $this->assertSame('U 3 druhů se nepřevedou jejich pravidla účtování. Zachováš je volbou Ze starého systému v Co chci převést.', $say(3));
        $english = ConversionPlan::fromArray(ConfigLocalizer::localize(JsoncParser::parseFile(self::PLAN_FILE), 'en'))->area('itemKinds')?->warnLostChildren;
        $this->assertSame(
            '2 kinds lose the accounting rules they have in the old system. You keep them with the option From the old system in What to convert.',
            $english?->sentence(2, 'From the old system', 'What to convert', 'en'),
        );
    }

    /**
     * Jméno rozhodovaného a věta záložky K výběru (#225 D21): vlastnosti
     * oblasti s mapou; skutečný plán jmenuje účty, druhy položek, položky
     * i osoby a větu K výběru má u Účtů.
     */
    public function testEntryNounAndChooseHintBelongToAnAreaWithAMap(): void
    {
        $planOf = static fn (array $area): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('chart', [], [$area])]]);
        $accounts = static fn (array $extra): array => self::area('accounts', 'economy_accounting_accounts', $extra);
        $noun = '{count, plural, one {# account} other {# accounts}}';
        $hint = ['optional' => 'Later is fine.', 'required' => 'Documents wait.'];

        $bare = $planOf($accounts([]))->area('accounts');
        $this->assertNull($bare?->entryNoun);
        $this->assertNull($bare?->chooseHint);

        $plan = $planOf($accounts(['entryNoun' => $noun, 'chooseHint' => $hint]));
        $area = $plan->area('accounts');
        $this->assertSame('1 account', $area?->entryNoun?->withCount(1, 'en'));
        $this->assertSame('14 accounts', $area?->entryNoun?->withCount(14, 'en'));
        $this->assertSame('Later is fine.', $area?->chooseHint?->sentence(false));
        $this->assertSame('Documents wait.', $area?->chooseHint?->sentence(true));
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
        $this->assertNotNull($plan->visibleFor([])->area('accounts')?->entryNoun);

        $withoutMap = ConversionPlanRules::structure($planOf($accounts(['entryNoun' => $noun, 'chooseHint' => $hint, 'fromSource' => false, 'standard' => 'accountChart'])));
        $this->assertContains("Conversion plan: area 'accounts' has entryNoun, but only a table area with a map has map entries", $withoutMap);
        $this->assertContains("Conversion plan: area 'accounts' has chooseHint, but only a table area with a map has map entries", $withoutMap);

        foreach (['', 'accounts', '{count, plural, one {# account}', 5] as $invalid) {
            try {
                $planOf($accounts(['entryNoun' => $invalid]));
                $this->fail('entryNoun must be refused: ' . json_encode($invalid));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("area 'accounts': 'entryNoun'", $e->getMessage());
            }
        }
        foreach (['text', ['optional' => 'x'], ['optional' => 'x', 'required' => ' '], ['optional' => 'x', 'required' => 'y', 'other' => 'z']] as $invalid) {
            try {
                $planOf($accounts(['chooseHint' => $invalid]));
                $this->fail('chooseHint must be refused: ' . json_encode($invalid));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("area 'accounts': 'chooseHint'", $e->getMessage());
            }
        }

        $real = ConversionPlan::fromArray(ConfigLocalizer::localize(JsoncParser::parseFile(self::PLAN_FILE), 'cs'));
        $say = static fn (string $area, int $count): ?string => $real->area($area)?->entryNoun?->withCount($count, 'cs');
        $this->assertSame(['1 účet', '3 účty', '14 účtů'], [$say('accounts', 1), $say('accounts', 3), $say('accounts', 14)]);
        $this->assertSame('5 druhů položek', $say('itemKinds', 5));
        $this->assertSame('2 položky', $say('items', 2));
        $this->assertSame('1 osoba', $say('persons', 1));
        // Každá oblast s mapou, o které rozhoduje člověk, své jméno má.
        foreach ($real->areas() as $planArea) {
            if ($planArea->kind === PlanArea::KIND_TABLE && $planArea->fromSource && !$planArea->hasDerivedDecisions()) {
                $this->assertNotNull($planArea->entryNoun, $planArea->id);
            }
        }
        $hinted = array_values(array_filter($real->areas(), static fn (PlanArea $planArea): bool => $planArea->chooseHint !== null));
        $this->assertSame(['accounts'], array_map(static fn (PlanArea $planArea): string => $planArea->id, $hinted));
        $this->assertSame('Vyber účet, nebo nech na později. Položky se převedou i bez něj a účet jim doplníš potom.', $hinted[0]->chooseHint?->sentence(false));
        $this->assertSame('Vyber účet. Doklady na něj čekají.', $hinted[0]->chooseHint?->sentence(true));
    }

    /** Odkaz, který smí zůstat prázdný (#225 D7): tvar pravidla, kdy platí a co hlídá plán. */
    public function testEmptyReferencesAreReadAndApplyOnlyWithoutTheOtherArea(): void
    {
        $rule = ['to' => ['accounts'], 'unless' => 'documents'];
        $planOf = static fn (mixed $rule, array $extra = []): ConversionPlan => ConversionPlan::fromArray(['steps' => [
            self::step('chart', [], [self::area('accounts', 'economy_accounting_accounts', ['requiresModules' => ['economy.accounting']])], 10),
            self::step('items', ['chart'], [self::area('items', 'economy_items', ['references' => ['accounts'], 'emptyReferences' => $rule] + $extra)], 20),
            self::step('documents', ['items'], [self::area('documents', 'docs_core_heads', ['requiresModules' => ['docs.core']])], 30),
        ]]);
        $plan = $planOf($rule);
        $items = $plan->area('items');
        $this->assertSame([['accounts'], 'documents'], [$items?->emptyReferences?->to, $items?->emptyReferences?->unless]);
        $this->assertSame([], ConversionPlanRules::structure($plan));

        // Platí, jen když se oblast `unless` nepřevádí.
        $modes = static fn (AreaMode $documents): \Closure => static fn (string $id): AreaMode => $id === 'documents' ? $documents : AreaMode::Source;
        $this->assertSame(['accounts'], $items?->softReferences($modes(AreaMode::Skip)));
        foreach ([AreaMode::Undecided, AreaMode::Source] as $converted) {
            $this->assertSame([], $items?->softReferences($modes($converted)));
        }
        $this->assertSame([], $plan->area('accounts')?->softReferences($modes(AreaMode::Skip)));

        // Zdroj dat bez Dokladů je nepřevádí nikdy; bez Účtů není na co odkazovat.
        $withoutDocuments = $plan->visibleFor(['economy.accounting'])->area('items');
        $this->assertNull($withoutDocuments?->emptyReferences?->unless);
        $this->assertSame(['accounts'], $withoutDocuments?->softReferences($modes(AreaMode::Source)));
        $withoutAccounts = $plan->visibleFor(['docs.core'])->area('items');
        $this->assertSame([], $withoutAccounts?->softReferences($modes(AreaMode::Skip)));

        foreach ([
            "must be an object with 'to' and 'unless'" => ['accounts'],
            'has unknown keys: when' => $rule + ['when' => 'x'],
            "needs 'to' — a list of distinct area ids" => ['to' => [], 'unless' => 'documents'],
            "needs 'to' — a list of distinct area ids " => ['to' => ['accounts', 'accounts'], 'unless' => 'documents'],
            "needs 'unless' — the id of an area" => ['to' => ['accounts']],
        ] as $message => $invalid) {
            try {
                $planOf($invalid);
                $this->fail("emptyReferences must be refused: {$message}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("area 'items': 'emptyReferences' " . trim($message), $e->getMessage());
            }
        }

        $where = "Conversion plan: emptyReferences of the area 'items'";
        $this->assertContains("{$where}: 'persons' is not among its references", ConversionPlanRules::structure($planOf(['to' => ['persons'], 'unless' => 'documents'])));
        $this->assertContains("{$where}: 'unless' names the unknown area 'nope'", ConversionPlanRules::structure($planOf(['to' => ['accounts'], 'unless' => 'nope'])));
        $this->assertContains(
            "{$where}: 'unless' must be another area than the area itself and the areas in 'to'",
            ConversionPlanRules::structure($planOf(['to' => ['accounts'], 'unless' => 'accounts'])),
        );
        $this->assertContains(
            "{$where}: only a table area with a map has references that may stay empty",
            ConversionPlanRules::structure($planOf($rule, ['fromSource' => false, 'standard' => 'units'])),
        );
    }

    public function testEmptyReferenceNeedsANullableColumn(): void
    {
        $table = static fn (string $name, bool $nullable): TableDefinition => TableDefinition::fromArray([
            'tableId' => 1,
            'name' => $name,
            'exchangeKey' => 'code',
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ['id' => 'code', 'name' => 'Code', 'type' => 'varchar', 'length' => 20],
                ['id' => 'account', 'name' => 'Account', 'type' => 'int', 'nullable' => $nullable, 'reference' => 'test_accounts'],
            ],
        ]);
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('chart', [], [self::area('accounts', 'test_accounts')], 10),
            self::step('items', ['chart'], [self::area('items', 'test_items', ['references' => ['accounts'], 'emptyReferences' => ['to' => ['accounts'], 'unless' => 'documents']])], 20),
            self::step('documents', ['items'], [self::area('documents', 'test_docs')], 30),
        ]]);
        $violationsOf = static fn (bool $nullable): array => array_values(array_filter(
            ConversionPlanRules::violations($plan, ['test_accounts' => $table('Accounts', true), 'test_items' => $table('Items', $nullable), 'test_docs' => $table('Docs', true)]),
            static fn (string $violation): bool => str_contains($violation, 'emptyReferences'),
        ));

        $this->assertSame([], $violationsOf(true));
        $this->assertSame(
            ["Conversion plan: emptyReferences of the area 'items': column 'account' of 'test_items' references 'test_accounts' and is not nullable"],
            $violationsOf(false),
        );
    }

    public function testTreeColumnIsANullableReferenceToTheTableOfTheArea(): void
    {
        $column = static fn (string $id, ?string $reference, bool $nullable = true): array => ['id' => $id, 'name' => $id, 'type' => 'int', 'nullable' => $nullable]
            + ($reference === null ? [] : ['reference' => $reference]);
        $table = static fn (string $key): TableDefinition => TableDefinition::fromArray([
            'tableId' => 1,
            'name' => 'Tree',
            'exchangeKey' => $key,
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ['id' => 'code', 'name' => 'Code', 'type' => 'varchar', 'length' => 20],
                $column('parent', 'test_tree'),
                $column('owner', 'test_tree', false),
                $column('kind', 'test_kinds'),
                $column('level', null),
            ],
        ]);
        // Jen pravidla sloupce stromu — původ záznamu pokusná tabulka nenese.
        $violationsOf = static function (string $treeColumn, string $key = 'code') use ($table): array {
            $plan = ConversionPlan::fromArray(['steps' => [self::step('tree', [], [self::area('tree', 'test_tree', ['treeColumn' => $treeColumn])])]]);
            return array_values(array_filter(
                ConversionPlanRules::violations($plan, ['test_tree' => $table($key)]),
                static fn (string $violation): bool => str_contains($violation, 'treeColumn'),
            ));
        };
        $where = "Conversion plan: treeColumn '%s' of the area 'tree'";

        $this->assertSame([], $violationsOf('parent'));
        $this->assertSame([sprintf($where, 'nope') . " is not a column of 'test_tree'"], $violationsOf('nope'));
        $this->assertSame(
            [sprintf($where, 'level') . ' references no table — the parent of a row is a row of the same table'],
            $violationsOf('level'),
        );
        $this->assertSame(
            [sprintf($where, 'kind') . " references 'test_kinds', not the table 'test_tree' of the area"],
            $violationsOf('kind'),
        );
        $this->assertSame([sprintf($where, 'parent') . " is the natural key of 'test_tree'"], $violationsOf('parent', 'parent'));
        $this->assertSame(
            [sprintf($where, 'owner') . ' is not nullable — the root of a tree has no parent'],
            $violationsOf('owner'),
        );
    }

    public function testOnlyATableAreaFilledFromTheSourceMayBeATree(): void
    {
        $violation = static fn (string $id): string => "Conversion plan: area '{$id}' has treeColumn, but only a table area filled from the source may be a tree";
        $violationsOf = static fn (array $area): array => ConversionPlanRules::structure(
            ConversionPlan::fromArray(['steps' => [self::step('setup', [], [$area])]]),
        );

        $this->assertSame([], $violationsOf(self::area('places', 'base_places_places', ['treeColumn' => 'parent'])));
        $this->assertContains(
            $violation('kinds'),
            $violationsOf(self::area('kinds', 'base_places_kinds', ['treeColumn' => 'parent', 'fromSource' => false])),
        );
        $this->assertContains(
            $violation('parameters'),
            $violationsOf(self::settings('parameters', ['economy.vatAgenda'], ['treeColumn' => 'parent'])),
        );
        $this->assertContains($violation('documents'), $violationsOf(self::records('documents', ['treeColumn' => 'parent'])));

        // Sloupec stromu je jediný odkaz do vlastní oblasti — v `references` oblast sama sebe dál nejmenuje.
        $this->assertSame(
            ["Conversion plan: area 'places' references itself"],
            $violationsOf(self::area('places', 'base_places_places', ['treeColumn' => 'parent', 'references' => ['places']])),
        );
    }

    /** @return array<string, mixed> oblast záznamů */
    private static function records(string $id, array $extra = []): array
    {
        return $extra + ['id' => $id, 'name' => ucfirst($id), 'kind' => 'records', 'format' => DocumentRecordFormat::FORMAT, 'table' => 'docs_core_heads'];
    }

    public function testRecordsAreaHasATableWithLineageAndAFormat(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('codebooks', [], [
                self::area('series', 'docs_core_number_series', ['requiresModules' => ['docs.core']]),
                self::area('costCenters', extra: ['optional' => true, 'requiresModules' => ['economy.codebooks']]),
            ]),
            self::step('documents', ['codebooks'], [self::records('documents', [
                'references' => ['series', 'costCenters'],
                'skipWhenNotConverted' => ['series'],
                'requiredReferences' => ['costCenters'],
                'preview' => ['kind' => 'records'],
                'requiresModules' => ['docs.core'],
            ])]),
        ]]);

        $area = $plan->area('documents');
        $this->assertSame(PlanArea::KIND_RECORDS, $area?->kind);
        $this->assertTrue($area?->isRecords());
        $this->assertFalse($area?->isSettings());
        $this->assertSame('docs_core_heads', $area?->table);
        $this->assertSame(DocumentRecordFormat::FORMAT, $area?->format);
        $this->assertSame(['series'], $area?->skipWhenNotConverted);
        $this->assertSame(['costCenters'], $area?->requiredReferences);
        $this->assertFalse($plan->area('series')?->isRecords());

        // Tabulka hlavičky nese původ záznamu; přirozený klíč oblast záznamů nepotřebuje.
        $tables = self::tables();
        $this->assertSame([], ConversionPlanRules::violations($plan, $tables));
        $withoutLineage = ConversionPlan::fromArray(['steps' => [
            self::step('documents', [], [self::records('documents', ['table' => 'economy_codebooks_fiscal_months'])]),
        ]]);
        $this->assertNull($tables['economy_codebooks_fiscal_months']->exchangeKey);
        $this->assertSame([], ConversionPlanRules::violations($withoutLineage, $tables));
        $noLineage = ConversionPlan::fromArray(['steps' => [
            self::step('documents', [], [self::records('documents', ['table' => 'core_system_settings'])]),
        ]]);
        $this->assertSame(
            ["Conversion plan: table 'core_system_settings' of the records area 'documents' has no record lineage (source_kind + source_ref)"],
            ConversionPlanRules::violations($noLineage, $tables),
        );

        // Bez modulu odkazované oblasti zmizí odkaz i z `skipWhenNotConverted` a `requiredReferences`.
        $visible = $plan->visibleFor(['docs.core'])->area('documents');
        $this->assertSame(['series'], $visible?->references);
        $this->assertSame(['series'], $visible?->skipWhenNotConverted);
        $this->assertSame([], $visible?->requiredReferences);
        $this->assertSame(DocumentRecordFormat::FORMAT, $visible?->format);
        $withoutSeries = ConversionPlan::fromArray(['steps' => [
            self::step('codebooks', [], [
                self::area('series', 'docs_core_number_series', ['requiresModules' => ['test.missing']]),
            ]),
            self::step('documents', ['codebooks'], [self::records('documents', [
                'references' => ['series'],
                'skipWhenNotConverted' => ['series'],
            ])]),
        ]])->visibleFor([])->area('documents');
        $this->assertSame([[], []], [$withoutSeries?->references, $withoutSeries?->skipWhenNotConverted]);
    }

    public function testRecordsAreaRules(): void
    {
        // Formáty registrují moduly zdroje dat (`importRecordFormats`, D126).
        $formats = new RecordFormats([DocumentRecordFormat::FORMAT => DocumentRecordFormat::class]);
        $violationsOf = static fn (array ...$areas): array => ConversionPlanRules::structure(
            ConversionPlan::fromArray(['steps' => [self::step('documents', [], $areas)]]),
            $formats,
        );
        // Bez registru (zdroj dat před `ds-upgrade`, plán ze souboru) se id formátu neověřuje.
        $this->assertSame([], ConversionPlanRules::structure(
            ConversionPlan::fromArray(['steps' => [self::step('documents', [], [self::records('documents', ['format' => 'shpd.unknown.v1'])])]]),
        ));

        $this->assertSame([], $violationsOf(self::records('documents')));
        $this->assertSame(
            ["Conversion plan: records area 'documents' has no format"],
            $violationsOf(self::records('documents', ['format' => null])),
        );
        $this->assertSame(
            ["Conversion plan: records area 'documents' has unknown format 'shpd.unknown.v1'"],
            $violationsOf(self::records('documents', ['format' => 'shpd.unknown.v1'])),
        );
        $this->assertSame(
            [
                "Conversion plan: area 'documents' has parameters, but it is not a settings area",
                "Conversion plan: records area 'documents' must not have children",
                "Conversion plan: records area 'documents' must not have decisions",
                "Conversion plan: records area 'documents' must not have standard fills",
                "Conversion plan: records area 'documents' must not have modeParameters",
                "Conversion plan: records area 'documents' must not have fromSource: false",
                "Conversion plan: records area 'documents' must not be optional",
            ],
            $violationsOf(self::records('documents', [
                'parameters' => ['economy.vatAgenda'],
                'children' => [['table' => 'docs_core_rows', 'foreignKey' => 'head']],
                'decisions' => 'firstYear',
                'standard' => 'numberSeries',
                'modeParameters' => ['source' => ['economy.vatAgenda' => true]],
                'fromSource' => false,
                'optional' => true,
            ])),
        );
        $this->assertSame(
            ["Conversion plan: records area 'documents' must not have standard fills"],
            $violationsOf(self::records('documents', ['ensure' => ['systemAccounts']])),
        );
        $this->assertSame(
            [
                "Conversion plan: records area 'documents' names 'series' in skipWhenNotConverted, but not in references",
                "Conversion plan: records area 'documents' names 'costCenters' in skipWhenNotConverted twice",
            ],
            $violationsOf(
                self::area('costCenters'),
                self::records('documents', ['references' => ['costCenters'], 'skipWhenNotConverted' => ['series', 'costCenters', 'costCenters']]),
            ),
        );
        // `requiredReferences` (D144): podmnožina `references`, bez opakování a mimo `skipWhenNotConverted`.
        $this->assertSame(
            [
                "Conversion plan: records area 'documents' names 'series' in requiredReferences, but not in references",
                "Conversion plan: records area 'documents' names 'costCenters' in both skipWhenNotConverted and requiredReferences",
                "Conversion plan: records area 'documents' names 'costCenters' in requiredReferences twice",
            ],
            $violationsOf(
                self::area('costCenters'),
                self::records('documents', [
                    'references' => ['costCenters'],
                    'skipWhenNotConverted' => ['costCenters'],
                    'requiredReferences' => ['series', 'costCenters', 'costCenters'],
                ]),
            ),
        );
        $this->assertSame(
            ["Conversion plan: area 'costCenters' has requiredReferences, but it is not a records area"],
            $violationsOf(self::area('other', 'economy_codebooks_bank_accounts'), self::area('costCenters', extra: ['references' => ['other'], 'requiredReferences' => ['other']])),
        );
        // Jiná oblast `format` ani `skipWhenNotConverted` nemá.
        $this->assertSame(
            ["Conversion plan: area 'costCenters' has format or skipWhenNotConverted, but it is not a records area"],
            $violationsOf(self::area('costCenters', extra: ['format' => DocumentRecordFormat::FORMAT])),
        );
        $this->assertSame(
            ["Conversion plan: area 'costCenters' has format or skipWhenNotConverted, but it is not a records area"],
            $violationsOf(self::area('other', 'economy_codebooks_bank_accounts'), self::area('costCenters', extra: ['references' => ['other'], 'skipWhenNotConverted' => ['other']])),
        );
        // Nad tabulkou oblasti záznamů není jiná oblast — „zmizelé“ záznamy se poznávají v celé tabulce.
        $this->assertSame(
            ["Conversion plan: table 'docs_core_heads' of the records area 'documents' is also the table of the area 'drafts'"],
            $violationsOf(self::area('drafts', 'docs_core_heads'), self::records('documents')),
        );
        // Náhled: oblast záznamů jen druh `records`, a ten nikdo jiný.
        $this->assertSame(
            ["Conversion plan: records area 'documents' may only have the preview kind 'records'"],
            $violationsOf(self::records('documents', ['preview' => ['kind' => 'table', 'columns' => [['origin' => true]]]])),
        );
        $this->assertSame(
            ["Conversion plan: preview kind 'records' of the area 'costCenters' is for records areas only"],
            $violationsOf(self::area('costCenters', extra: ['preview' => ['kind' => 'records']])),
        );
        // Na oblast záznamů nejde odkazovat — nemá mapu.
        $this->assertSame(
            ["Conversion plan: area 'costCenters' references the records area 'documents', which has no map"],
            $violationsOf(self::records('documents'), self::area('costCenters', extra: ['references' => ['documents']])),
        );
    }

    public function testRecordsAreaIsRefusedWithoutATableOrWithABadFormat(): void
    {
        foreach ([
            [['id' => 'documents', 'name' => 'Documents', 'kind' => 'records', 'format' => DocumentRecordFormat::FORMAT], "area 'documents' has no table"],
            [self::records('documents', ['format' => 7]), "format of the area 'documents' must be a non-empty string"],
            [self::records('documents', ['skipWhenNotConverted' => 'series']), "skipWhenNotConverted of the area 'documents' must be a list"],
        ] as [$area, $message]) {
            try {
                ConversionPlan::fromArray(['steps' => [self::step('documents', [], [$area])]]);
                $this->fail("plan should be refused: {$message}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /** @return array<string, mixed> oblast bez tabulky */
    private static function settings(string $id, array $parameters, array $extra = []): array
    {
        return ['id' => $id, 'name' => ucfirst($id), 'kind' => 'settings', 'parameters' => $parameters, 'requiresModules' => ['economy.codebooks']] + $extra;
    }

    public function testSettingsAreaHasParametersAndNoTable(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            self::step('setup', [], [
                self::settings('parameters', ['economy.homeCurrency', 'economy.vatAgenda']),
                self::area('fiscalYears', 'economy_codebooks_fiscal_years'),
            ]),
        ]]);

        $area = $plan->area('parameters');
        $this->assertSame(PlanArea::KIND_SETTINGS, $area?->kind);
        $this->assertTrue($area?->isSettings());
        $this->assertNull($area?->table);
        $this->assertSame(['economy.homeCurrency', 'economy.vatAgenda'], $area?->parameters);
        $this->assertSame(PlanArea::KIND_TABLE, $plan->area('fiscalYears')?->kind);
        $this->assertSame([], $plan->area('fiscalYears')?->parameters);
        $this->assertSame(['economy.homeCurrency', 'economy.vatAgenda'], $plan->settingKeys());

        // Tabulky se u oblasti bez tabulky nehlídají; filtr modulů ji schová jako každou jinou.
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
        $this->assertNull($plan->visibleFor(['economy.accounting'])->area('parameters'));
        $this->assertTrue($plan->visibleFor(['economy.codebooks'])->area('parameters')?->isSettings());
    }

    public function testSettingsAreaRules(): void
    {
        $violationsOf = static fn (array ...$areas): array => ConversionPlanRules::structure(
            ConversionPlan::fromArray(['steps' => [self::step('setup', [], $areas)]]),
        );

        $this->assertSame(
            ["Conversion plan: settings area 'parameters' has no parameters"],
            $violationsOf(self::settings('parameters', [])),
        );
        $this->assertSame(
            ["Conversion plan: parameter 'economy.unknown' of the area 'parameters' is not a layer C parameter"],
            $violationsOf(self::settings('parameters', ['economy.unknown'])),
        );
        $this->assertSame(
            ["Conversion plan: parameter 'economy.accountChart' of the area 'parameters' belongs to the module 'economy.accounting', which the area does not require"],
            $violationsOf(self::settings('parameters', ['economy.accountChart'])),
        );
        $this->assertSame(
            ["Conversion plan: area 'parameters' names the parameter 'economy.vatAgenda' twice"],
            $violationsOf(self::settings('parameters', ['economy.vatAgenda', 'economy.vatAgenda'])),
        );
        $this->assertSame(
            ["Conversion plan: parameter 'economy.vatAgenda' is in two areas ('parameters' and 'more')"],
            $violationsOf(self::settings('parameters', ['economy.vatAgenda']), self::settings('more', ['economy.vatAgenda'])),
        );
        $this->assertSame(
            [
                "Conversion plan: settings area 'parameters' must not have a table",
                "Conversion plan: settings area 'parameters' must not have children",
                "Conversion plan: settings area 'parameters' must not have decisions",
                "Conversion plan: settings area 'parameters' must not be optional",
            ],
            $violationsOf(self::settings('parameters', ['economy.vatAgenda'], [
                'table' => 'economy_codebooks_fiscal_years',
                'children' => [['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year']],
                'decisions' => 'firstYear',
                'optional' => true,
            ])),
        );
        $this->assertSame(
            ["Conversion plan: area 'fiscalYears' has parameters, but it is not a settings area"],
            $violationsOf(self::area('fiscalYears', extra: ['parameters' => ['economy.vatAgenda']])),
        );
    }

    /** @return array<string, mixed> oblast Účty s plniči a parametry podle způsobu */
    private static function accounts(array $extra = []): array
    {
        return self::area('accounts', 'economy_accounting_accounts', $extra + ['requiresModules' => ['economy.accounting']]);
    }

    public function testStandardFillsAndModeParametersAreRead(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [self::step('chart', [], [
            self::accounts([
                'standard' => 'accountChart',
                'ensure' => ['systemAccounts'],
                'modeParameters' => [
                    'source' => ['economy.accountChartSeed' => false],
                    'standard' => ['economy.accountChartSeed' => true],
                ],
            ]),
            self::area('balances', 'economy_accbal_balances', ['fromSource' => false, 'standard' => 'balances', 'requiresModules' => ['economy.accbal']]),
            self::area('costCenters'),
        ])]]);

        $accounts = $plan->area('accounts');
        $this->assertSame('accountChart', $accounts?->standard);
        $this->assertSame(['systemAccounts'], $accounts?->ensure);
        $this->assertTrue($accounts?->fromSource);
        $this->assertSame(['economy.accountChartSeed' => false], $accounts?->modeParametersOf(AreaMode::Source));
        $this->assertSame(['economy.accountChartSeed' => true], $accounts?->modeParametersOf(AreaMode::Standard));
        $this->assertSame([], $accounts?->modeParametersOf(AreaMode::Manual));
        // Vlastní plnič jen ve způsobu „výchozí Shipardu“, `ensure` i „ze zdroje“.
        $this->assertSame(['accountChart', 'systemAccounts'], $accounts?->fills(AreaMode::Standard));
        $this->assertSame(['systemAccounts'], $accounts?->fills(AreaMode::Source));
        foreach ([AreaMode::Manual, AreaMode::Skip, AreaMode::Undecided] as $mode) {
            $this->assertSame([], $accounts?->fills($mode), $mode->value);
        }

        $balances = $plan->area('balances');
        $this->assertFalse($balances?->fromSource);
        $this->assertSame('balances', $balances?->standard);
        $this->assertSame([], $balances?->ensure);
        $this->assertSame(['balances'], $balances?->fills(AreaMode::Standard));

        $plain = $plan->area('costCenters');
        $this->assertNull($plain?->standard);
        $this->assertSame([], $plain?->ensure);
        $this->assertTrue($plain?->fromSource);
        $this->assertSame([], $plain?->modeParameters);

        // Vlastnosti přežijí filtr modulů a plán pravidla drží.
        $this->assertSame('accountChart', $plan->visibleFor(['economy.accounting'])->area('accounts')?->standard);
        $this->assertNull($plan->visibleFor(['economy.accounting'])->area('balances'));
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
    }

    public function testStandardFillRules(): void
    {
        $violationsOf = static fn (array ...$areas): array => ConversionPlanRules::structure(
            ConversionPlan::fromArray(['steps' => [self::step('chart', [], $areas)]]),
        );

        $this->assertSame(
            [
                "Conversion plan: area 'accounts' names unknown standard fill 'chart'",
                "Conversion plan: area 'accounts' names unknown standard fill 'transit'",
            ],
            $violationsOf(self::accounts(['standard' => 'chart', 'ensure' => ['transit']])),
        );
        $this->assertSame(
            [
                "Conversion plan: area 'accounts' names the standard fill 'accountChart' twice",
                "Conversion plan: area 'accounts' names the standard fill 'systemAccounts' twice",
            ],
            $violationsOf(self::accounts(['standard' => 'accountChart', 'ensure' => ['accountChart', 'systemAccounts', 'systemAccounts']])),
        );
        $this->assertSame(
            ["Conversion plan: standard fill 'balances' of the area 'accounts' needs the module 'economy.accbal', which the area does not require"],
            $violationsOf(self::accounts(['ensure' => ['balances']])),
        );
        // Každý plnič registru má svůj modul.
        $this->assertSame(StandardFills::IDS, array_keys(StandardFills::MODULES));

        // Oblast, kterou zdroj neplní, nestojí na mapě — nemá závislé tabulky ani odvozená rozhodnutí.
        $this->assertSame(
            [
                "Conversion plan: area 'years' is not filled from the source, so it must not have children",
                "Conversion plan: area 'years' is not filled from the source, so it must not have decisions",
            ],
            $violationsOf(self::area('years', 'economy_codebooks_fiscal_years', [
                'fromSource' => false,
                'children' => [['table' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year']],
                'decisions' => 'firstYear',
            ])),
        );
        $this->assertSame(
            [
                "Conversion plan: settings area 'parameters' must not have standard fills",
                "Conversion plan: settings area 'parameters' must not have fromSource: false",
                "Conversion plan: settings area 'parameters' must not have modeParameters",
            ],
            $violationsOf(self::settings('parameters', ['economy.vatAgenda'], [
                'standard' => 'accountChart',
                'fromSource' => false,
                'modeParameters' => ['manual' => ['economy.homeCurrency' => 'czk']],
            ])),
        );
    }

    /** Mapa bez způsobu „ze zdroje“ (#185 D137): jen oblast s tabulkou, zdrojem a plničem. */
    public function testAreaWithoutTheSourceModeNeedsATableTheSourceAndAStandardFill(): void
    {
        $violationsOf = static fn (array $area): array => ConversionPlanRules::structure(
            ConversionPlan::fromArray(['steps' => [self::step('chart', [], [$area])]]),
        );
        $seed = ['economy.accountChartSeed' => true];

        $this->assertSame([], $violationsOf(self::accounts(['standard' => 'accountChart', 'sourceMode' => false])));
        $this->assertSame([], $violationsOf(self::accounts(['standard' => 'accountChart', 'sourceMode' => false, 'modeParameters' => [
            'standard' => $seed, 'manual' => $seed,
        ]])));
        $this->assertSame(
            ["Conversion plan: area 'accounts' has sourceMode: false, so it needs a standard fill"],
            $violationsOf(self::accounts(['sourceMode' => false])),
        );
        $this->assertSame(
            ["Conversion plan: area 'accounts' has sourceMode: false, but it is not filled from the source at all (fromSource: false)"],
            $violationsOf(self::accounts(['standard' => 'accountChart', 'sourceMode' => false, 'fromSource' => false])),
        );
        // Způsob „ze zdroje“ oblast nemá — parametry pro něj ani strom mít nesmí.
        $this->assertSame(
            ["Conversion plan: area 'accounts' has modeParameters for the mode 'source', which it cannot have"],
            $violationsOf(self::accounts(['standard' => 'accountChart', 'sourceMode' => false, 'modeParameters' => ['source' => $seed]])),
        );
        $this->assertContains(
            "Conversion plan: area 'places' has treeColumn, but only a table area filled from the source may be a tree",
            $violationsOf(self::area('places', 'base_places_places', ['treeColumn' => 'parent', 'sourceMode' => false])),
        );
        $this->assertContains(
            "Conversion plan: settings area 'parameters' must not have sourceMode: false",
            $violationsOf(self::settings('parameters', ['economy.vatAgenda'], ['sourceMode' => false])),
        );
        $this->assertContains(
            "Conversion plan: records area 'documents' must not have sourceMode: false",
            $violationsOf(self::records('documents', ['sourceMode' => false])),
        );

        // Výchozí hodnota: oblast způsob „ze zdroje“ má.
        $plan = ConversionPlan::fromArray(['steps' => [self::step('chart', [], [
            self::accounts(['standard' => 'accountChart']),
            self::area('units', 'core_units', ['standard' => 'units', 'sourceMode' => false, 'requiresModules' => ['core.units']]),
        ])]]);
        $this->assertTrue($plan->area('accounts')?->sourceMode);
        $this->assertFalse($plan->area('units')?->sourceMode);
        // Tabulka takové oblasti klíč a původ potřebuje — má mapu.
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
    }

    public function testAreaNotFilledFromTheSourceNeedsNoKeyOrLineage(): void
    {
        $tables = self::tables();
        $area = static fn (array $extra): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('chart', [], [
            // Tabulka s přirozeným klíčem bez původu záznamu.
            self::area('workOrderKinds', 'economy_work_orders_kinds', $extra),
        ])]]);

        $this->assertSame(
            ["Conversion plan: target table 'economy_work_orders_kinds' of area 'workOrderKinds' has no record lineage (source_kind + source_ref)"],
            ConversionPlanRules::violations($area([]), $tables),
        );
        $this->assertSame([], ConversionPlanRules::violations($area(['fromSource' => false]), $tables));
        // Tabulka existovat musí i tak.
        $this->assertSame(
            ["Conversion plan: area 'nothing' targets unknown table 'economy_codebooks_nothing'"],
            ConversionPlanRules::violations(ConversionPlan::fromArray(['steps' => [self::step('chart', [], [
                self::area('nothing', 'economy_codebooks_nothing', ['fromSource' => false]),
            ])]]), $tables),
        );
    }

    /** Náhled oblasti (D99): tvar deklarace a pravidla bez tabulek. */
    public function testPreviewIsReadAndItsDeclarationFollowsTheRules(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('years', 'economy_codebooks_fiscal_years', ['preview' => [
                'kind' => 'table',
                'viewer' => 'economy.codebooks.fiscalYears',
                'columns' => [
                    ['column' => 'name'],
                    ['column' => 'date_begin', 'fallback' => 'date_end', 'optional' => true, 'label' => 'From'],
                    ['count' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year', 'label' => 'Months'],
                    ['list' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year', 'column' => 'calendar_month', 'label' => 'Months'],
                    ['origin' => true],
                ],
            ]]),
            self::area('centers'),
        ])]]);

        $preview = $plan->area('years')?->preview;
        $this->assertSame(['table', 'economy.codebooks.fiscalYears'], [$preview?->kind, $preview?->viewer]);
        $this->assertSame(
            [
                ['column', 'name', 'name', null, false, null],
                ['column', 'date_begin', 'date_begin', 'date_end', true, 'From'],
                ['count', '_count_economy_codebooks_fiscal_months', null, null, false, 'Months'],
                ['list', '_list_economy_codebooks_fiscal_months', 'calendar_month', null, false, 'Months'],
                ['origin', '_origin', null, null, false, null],
            ],
            array_map(
                static fn (PreviewColumn $c): array => [$c->kind, $c->id(), $c->column, $c->fallback, $c->optional, $c->label],
                $preview?->columns ?? [],
            ),
        );
        $this->assertNull($plan->area('centers')?->preview);
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));
        // Deklarace přežije filtr modulů.
        $this->assertSame('table', $plan->visibleFor(['economy.codebooks'])->area('years')?->preview?->kind);

        $violationsOf = static fn (array ...$areas): array => ConversionPlanRules::structure(
            ConversionPlan::fromArray(['steps' => [self::step('setup', [], $areas)]]),
        );
        $this->assertSame(
            ["Conversion plan: area 'centers' has an unknown preview kind 'chart'"],
            $violationsOf(self::area('centers', extra: ['preview' => ['kind' => 'chart']])),
        );
        $this->assertSame(
            [
                "Conversion plan: preview kind 'parameters' of the area 'centers' is for settings areas only",
                "Conversion plan: settings area 'parameters' may only have the preview kind 'parameters'",
                "Conversion plan: preview of the settings area 'parameters' must not name a viewer",
                "Conversion plan: table preview of the area 'parameters' has no columns",
            ],
            $violationsOf(
                self::area('centers', extra: ['preview' => ['kind' => 'parameters']]),
                self::settings('parameters', ['economy.vatAgenda'], ['preview' => ['kind' => 'table', 'viewer' => 'x.y']]),
            ),
        );
        $this->assertSame(
            [
                "Conversion plan: preview kind 'ownPerson' of the area 'centers' is written for the table 'base_persons_persons'",
                "Conversion plan: preview kind 'ownPerson' of the area 'centers' must not have columns",
            ],
            $violationsOf(self::area('centers', extra: ['preview' => ['kind' => 'ownPerson', 'columns' => [['column' => 'name']]]])),
        );
        $this->assertSame(
            [
                "Conversion plan: table preview of the area 'centers' has the column 'name' twice",
                "Conversion plan: preview column '_count_economy_codebooks_fiscal_months' of the area 'centers' needs a label",
            ],
            $violationsOf(self::area('centers', extra: ['preview' => ['kind' => 'table', 'columns' => [
                ['column' => 'name'],
                ['column' => 'name'],
                ['count' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year'],
            ]]])),
        );
    }

    /** Sloupce náhledu proti definicím tabulek (D99). */
    public function testPreviewColumnsMustExistInTheTables(): void
    {
        $plan = static fn (string $table, array $columns): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('area', $table, ['fromSource' => false, 'preview' => ['kind' => 'table', 'columns' => $columns]]),
        ])]]);

        $this->assertSame(
            [
                "Conversion plan: preview of the area 'area' names the column 'title', which the table 'economy_codebooks_fiscal_years' does not have",
                "Conversion plan: preview of the area 'area' names the column 'till', which the table 'economy_codebooks_fiscal_years' does not have",
                "Conversion plan: preview of the area 'area' names unknown table 'economy_codebooks_nothing'",
                "Conversion plan: table 'economy_codebooks_cost_centers' in the preview of the area 'area' has no column 'fiscal_year'",
                "Conversion plan: column 'person' of the table 'base_persons_addresses' does not reference 'economy_codebooks_fiscal_years', the table of area 'area'",
                "Conversion plan: table 'economy_codebooks_fiscal_months' in the preview of the area 'area' has no column 'title'",
            ],
            ConversionPlanRules::violations($plan('economy_codebooks_fiscal_years', [
                ['column' => 'title'],
                // Sloupec z rozšíření modulu v definici být nemusí, jeho náhradník ano.
                ['column' => 'accounting_account', 'optional' => true, 'fallback' => 'till'],
                ['count' => 'economy_codebooks_nothing', 'foreignKey' => 'fiscal_year', 'label' => 'A'],
                ['count' => 'economy_codebooks_cost_centers', 'foreignKey' => 'fiscal_year', 'label' => 'B'],
                ['count' => 'base_persons_addresses', 'foreignKey' => 'person', 'label' => 'C'],
                ['list' => 'economy_codebooks_fiscal_months', 'foreignKey' => 'fiscal_year', 'column' => 'title', 'label' => 'D'],
                ['origin' => true],
            ]), self::tables()),
        );
        // Původ jen u tabulky, která ho nese.
        $this->assertSame(
            ["Conversion plan: preview of the area 'area' has an origin column, but the table 'economy_work_orders_kinds' has no record lineage"],
            ConversionPlanRules::violations($plan('economy_work_orders_kinds', [['column' => 'name'], ['origin' => true]]), self::tables()),
        );
    }

    public function testModeParameterRules(): void
    {
        $violationsOf = static fn (array ...$areas): array => ConversionPlanRules::structure(
            ConversionPlan::fromArray(['steps' => [self::step('chart', [], $areas)]]),
        );
        $seed = static fn (mixed $value = true): array => ['economy.accountChartSeed' => $value];

        // Způsob musí oblast umět: „ze zdroje“ ne bez zdroje, „výchozí“ jen s plničem, „nepřevádí se“ jen volitelná.
        $this->assertSame(
            [
                "Conversion plan: area 'accounts' has modeParameters for the mode 'source', which it cannot have",
                "Conversion plan: area 'accounts' has modeParameters for the mode 'standard', which it cannot have",
                "Conversion plan: area 'accounts' has modeParameters for the mode 'skip', which it cannot have",
                "Conversion plan: area 'accounts' has modeParameters for the unknown mode 'undecided'",
                "Conversion plan: area 'accounts' has modeParameters for the unknown mode 'always'",
            ],
            $violationsOf(self::accounts(['fromSource' => false, 'modeParameters' => [
                'source' => $seed(), 'standard' => $seed(), 'skip' => $seed(), 'manual' => $seed(), 'undecided' => $seed(), 'always' => $seed(),
            ]])),
        );
        $this->assertSame([], $violationsOf(self::accounts(['optional' => true, 'standard' => 'accountChart', 'modeParameters' => [
            'source' => $seed(false), 'standard' => $seed(), 'skip' => $seed(false), 'manual' => $seed(false),
        ]])));

        $this->assertSame(
            ["Conversion plan: mode parameter 'economy.unknown' of the area 'accounts' is not a layer C parameter"],
            $violationsOf(self::accounts(['modeParameters' => ['source' => ['economy.unknown' => 1]]])),
        );
        $this->assertSame(
            ["Conversion plan: mode parameter 'economy.vatAgenda' of the area 'accounts' belongs to the module 'economy.codebooks', which the area does not require"],
            $violationsOf(self::accounts(['modeParameters' => ['source' => ['economy.vatAgenda' => true]]])),
        );
        $invalid = $violationsOf(self::accounts(['modeParameters' => ['source' => $seed('maybe')]]));
        $this->assertCount(1, $invalid);
        $this->assertStringStartsWith("Conversion plan: mode parameter 'economy.accountChartSeed' of the area 'accounts' (mode 'source') has an invalid value — ", $invalid[0]);

        // O parametru rozhoduje jedno místo plánu.
        $this->assertSame(
            ["Conversion plan: mode parameter 'economy.accountChartSeed' is set by two areas ('accounts' and 'more')"],
            $violationsOf(
                self::accounts(['modeParameters' => ['source' => $seed(false)]]),
                self::area('more', 'economy_accounting_accounts', ['requiresModules' => ['economy.accounting'], 'modeParameters' => ['manual' => $seed(false)]]),
            ),
        );
        $this->assertSame(
            ["Conversion plan: parameter 'economy.accountChart' is set by the mode of the area 'accounts' and belongs to the settings area 'chartParameters' — one place decides a parameter"],
            $violationsOf(
                self::accounts(['modeParameters' => ['source' => ['economy.accountChart' => 'default']]]),
                ['id' => 'chartParameters', 'name' => 'Chart', 'kind' => 'settings', 'parameters' => ['economy.accountChart'], 'requiresModules' => ['economy.accounting']],
            ),
        );
    }

    private static function reference(TableDefinition $table, string $columnId): ?string
    {
        foreach ($table->columns as $column) {
            if ($column->id === $columnId) {
                return $column->reference;
            }
        }
        return null;
    }

    private static function columnLabel(?string $table, string $column): ?string
    {
        foreach (JsoncParser::parseFile(self::MODULES . '/economy/codebooks/tables/' . $table . '.jsonc')['columns'] as $definition) {
            if ($definition['id'] === $column) {
                return $definition['name:cs'];
            }
        }
        return null;
    }

    /** Skutečný plán doplňku: tvar, pravidla a obsah etap 3a a 3b. */
    public function testPlanOfTheAddonFollowsTheRules(): void
    {
        $raw = JsoncParser::parseFile(self::PLAN_FILE);
        $plan = ConversionPlan::fromArray(ConfigLocalizer::localize($raw, 'cs'));

        // Formáty oblastí záznamů plánu registruje doplněk sám (`importRecordFormats`).
        $formats = [];
        foreach (ModuleLoader::loadModule(self::MODULES . '/imports/core')->importRecordFormats as $format) {
            $formats[$format['id']] = $format['class'];
        }
        $this->assertSame([DocumentRecordFormat::FORMAT => DocumentRecordFormat::class], $formats);
        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables(), self::documentTables(), new RecordFormats($formats)));

        // Měsíce jdou s rokem a o převodu roků rozhoduje první rok (3b).
        $years = $plan->area('fiscalYears');
        $this->assertSame(
            [['economy_codebooks_fiscal_months', 'fiscal_year']],
            array_map(static fn (PlanChild $c): array => [$c->table, $c->foreignKey], $years?->children ?? []),
        );
        $this->assertSame(PlanArea::DECISIONS_FIRST_YEAR, $years?->decisions);
        foreach (['accounts', 'balances', 'bankAccounts', 'costCenters'] as $id) {
            $this->assertSame([], $plan->area($id)?->children, $id);
            $this->assertNull($plan->area($id)?->decisions, $id);
        }

        $shape = [];
        foreach ($plan->steps() as $step) {
            $shape[$step->id] = [
                'requires' => $step->requires,
                'areas' => array_map(
                    static fn (PlanArea $a): string => $a->id . ($a->optional ? '?' : '') . ' → ' . ($a->table ?? implode(' + ', $a->parameters))
                        . ($a->isRecords() ? ' (' . $a->format . ')' : ''),
                    $step->areas,
                ),
            ];
        }
        $this->assertSame([
            'setup' => ['requires' => [], 'areas' => [
                // Parametry před fiskálními roky — roky se podle nich zakládají (D73).
                'parameters → economy.fiscalYearStartMonth + economy.homeCurrency + economy.vatAgenda',
                'fiscalYears → economy_codebooks_fiscal_years',
                // Identita firmy a registrace DPH (D78, D80) — navazující kroky na nich stojí.
                'ownPerson → base_persons_persons',
            ]],
            'chart' => ['requires' => ['setup'], 'areas' => [
                // Druh osnovy před účty — výchozí osnova se doplňuje podle něj (D88).
                'chartParameters → economy.accountChart',
                'accounts → economy_accounting_accounts',
                'balances → economy_accbal_balances',
            ]],
            'codebooks' => ['requires' => ['chart'], 'areas' => [
                'bankAccounts → economy_codebooks_bank_accounts',
                // Pokladny za bankovními účty, volitelné (D141).
                'cashDesks? → economy_codebooks_cash_desks',
                'costCenters? → economy_codebooks_cost_centers',
            ]],
            // Osoby hned po úvodním nastavení (#225 D3) — na účty neodkazují.
            'persons' => ['requires' => ['setup'], 'areas' => [
                'persons → base_persons_persons',
            ]],
            // Položky po účetním rozvrhu (D105): jednotky, druhy a daňové skupiny (#223 U34)
            // před položkami, které na ně odkazují.
            'items' => ['requires' => ['chart'], 'areas' => [
                'units → core_units',
                'itemKinds → economy_items_kinds',
                'vatGroups → economy_items_vat_groups',
                'items → economy_items',
            ]],
            // Místa jen po úvodním nastavení (D121): druhy před místy, která na ně odkazují.
            'places' => ['requires' => ['setup'], 'areas' => [
                'placeKinds → base_places_kinds',
                'places? → base_places_places',
            ]],
            // Příprava dokladů po číselnících a osobách (D109).
            'docsPrep' => ['requires' => ['codebooks', 'persons'], 'areas' => [
                // Druhy dokladů před řadami, které na ně odkazují (D159, D160).
                'docKinds? → docs_core_kinds',
                'numberSeries → docs_core_number_series',
                'vatRegistrations → economy_codebooks_vat_registrations',
            ]],
            // Doklady po přípravě dokladů a položkách (D113) — oblast záznamů.
            'documents' => ['requires' => ['docsPrep', 'items'], 'areas' => [
                'documents → docs_core_heads (shpd.docs.document.v1)',
            ]],
        ], $shape);
        $parameters = $plan->area('parameters');
        $this->assertTrue($parameters?->isSettings());
        $this->assertSame('Parametry zdroje dat', $parameters?->name);
        $this->assertSame([...$parameters?->parameters ?? [], 'economy.accountChart'], $plan->settingKeys());

        // Výchozí data Shipardu (etapa 3d): Účty s plniči a doplňováním osnovy podle způsobu, Saldokonta bez zdroje.
        $accounts = $plan->area('accounts');
        $this->assertSame(['accountChart', ['systemAccounts'], true], [$accounts?->standard, $accounts?->ensure, $accounts?->fromSource]);
        $this->assertSame(
            ['source' => ['economy.accountChartSeed' => false], 'standard' => ['economy.accountChartSeed' => true]],
            $accounts?->modeParameters,
        );
        $balances = $plan->area('balances');
        $this->assertSame(['balances', [], false, []], [$balances?->standard, $balances?->ensure, $balances?->fromSource, $balances?->modeParameters]);
        $this->assertSame('Saldokonta', $balances?->name);
        $this->assertSame('Parametry osnovy', $plan->area('chartParameters')?->name);
        // Pravidla účtování jako závislé záznamy druhů (D157) — jen s účetnictvím, cíl přes mapu účtů.
        foreach (['itemKinds' => 'item_kind', 'docKinds' => 'doc_kind'] as $id => $foreignKey) {
            $area = $plan->area($id);
            $this->assertSame(
                [['economy_accounting_rules', $foreignKey, ['economy.accounting']]],
                array_map(static fn (PlanChild $c): array => [$c->table, $c->foreignKey, $c->requiresModules], $area?->children ?? []),
                $id,
            );
            $this->assertSame(['accounts'], $area?->references, $id);
        }
        $docKinds = $plan->area('docKinds');
        $this->assertSame([null, ['docs.core']], [$docKinds?->standard, $docKinds?->requiresModules]);
        $this->assertSame(['docKinds'], $plan->area('numberSeries')?->references);
        $this->assertContains('docKinds', $plan->area('documents')?->references ?? []);
        // Bez účetnictví druhy zůstávají, pravidla a jejich sloupec v náhledu ne.
        $modules = [];
        foreach ($plan->steps() as $step) {
            foreach ($step->areas as $area) {
                array_push($modules, ...$area->requiresModules);
            }
        }
        $withoutAccounting = $plan->visibleFor(array_values(array_diff(array_unique($modules), ['economy.accounting'])));
        $this->assertSame([], $withoutAccounting->area('docKinds')?->children);
        $this->assertSame(
            ['code', 'name', 'doc_type', null],
            array_map(static fn (PreviewColumn $c): ?string => $c->column, $withoutAccounting->area('docKinds')?->preview?->columns ?? []),
        );

        // Pokladny (D141): volitelný číselník s účtem z mapy účtů, bez závislých tabulek
        // a bez výchozích dat — řady pokladen vznikají s pokladnou (D143).
        $cashDesks = $plan->area('cashDesks');
        $this->assertSame(
            ['codebooks', 'Pokladny', true, ['accounts'], [], null, true],
            [
                $plan->stepOf('cashDesks')?->id, $cashDesks?->name, $cashDesks?->optional, $cashDesks?->references,
                $cashDesks?->children, $cashDesks?->standard, $cashDesks?->allowsSourceMode(),
            ],
        );
        $this->assertSame(
            ['code', 'name', 'currency', 'accounting_account', 'is_default', null],
            array_map(static fn (PreviewColumn $c): ?string => $c->column, $cashDesks?->preview?->columns ?? []),
        );
        $this->assertSame('economy.codebooks.cashDesks', $cashDesks?->preview?->viewer);
        // Role oblastí v rozsahu převodu (#225 D2): volby, doplňky Dokladů, oblasti
        // v rozsahu vždy; všechno ostatní je podklad.
        $roles = [];
        foreach ($plan->areas() as $area) {
            $scope = $area->scope;
            $role = match (true) {
                $scope->always => 'always',
                $scope->choice => 'choice',
                $scope->isExtra() => 'extraOf ' . $scope->extraOf,
                default => null,
            };
            if ($role !== null || $scope->with !== []) {
                $roles[$area->id] = ($role ?? 'underlay') . ($scope->with === [] ? '' : ' + ' . implode(', ', $scope->with));
            }
        }
        $this->assertSame([
            'parameters' => 'always',
            'ownPerson' => 'always',
            'accounts' => 'underlay + chartParameters',
            'cashDesks' => 'extraOf documents',
            'costCenters' => 'extraOf documents',
            'persons' => 'choice',
            'items' => 'choice',
            'places' => 'choice',
            'docKinds' => 'extraOf documents',
            'documents' => 'choice + fiscalYears, balances',
        ], $roles);
        // Osoby na účty neodkazují — nečekají na Účetní rozvrh (#225 D3).
        $this->assertSame([], $plan->area('persons')?->references);

        // Krok Položky (D105): Jednotky s mapou bez způsobu „ze zdroje“ (D137), Druhy
        // s výchozími daty i mapou, Položky s odkazy.
        $units = $plan->area('units');
        $this->assertSame(['units', [], true, []], [$units?->standard, $units?->ensure, $units?->fromSource, $units?->references]);
        $this->assertSame([false, false], [$units?->sourceMode, $units?->allowsSourceMode()]);
        $kinds = $plan->area('itemKinds');
        $this->assertSame(['itemKinds', [], true, ['accounts']], [$kinds?->standard, $kinds?->ensure, $kinds?->fromSource, $kinds?->references]);
        $this->assertTrue($kinds?->sourceMode);
        $this->assertSame(['units', 'itemKinds', 'vatGroups', 'accounts'], $plan->area('items')?->references);
        $this->assertSame('Druhy položek', $kinds?->name);
        // Daňové skupiny (#223 U34): zdroj je neplní, základní skupiny doplní plnič,
        // náhled názvem a kódem.
        $vatGroups = $plan->area('vatGroups');
        $this->assertSame(['vatGroups', [], false, []], [$vatGroups?->standard, $vatGroups?->ensure, $vatGroups?->fromSource, $vatGroups?->references]);
        $this->assertSame([false, ['economy.items'], 'Daňové skupiny'], [$vatGroups?->optional, $vatGroups?->requiresModules, $vatGroups?->name]);
        $this->assertSame(
            ['economy.items.vatGroups', ['name', 'code']],
            [$vatGroups?->preview?->viewer, array_map(static fn ($column): ?string => $column->column, $vatGroups?->preview?->columns ?? [])],
        );
        // Krok Místa (D121, D123): Druhy míst bez zdroje, Místa jako strom nad nadřazeným místem.
        $placeKinds = $plan->area('placeKinds');
        $this->assertSame(['placeKinds', [], false, []], [$placeKinds?->standard, $placeKinds?->ensure, $placeKinds?->fromSource, $placeKinds?->references]);
        $places = $plan->area('places');
        $this->assertSame(['parent', ['placeKinds'], true, null], [$places?->treeColumn, $places?->references, $places?->optional, $places?->standard]);
        $this->assertSame(['Druhy míst', 'Místa', 'Místa'], [$placeKinds?->name, $places?->name, $plan->step('places')?->name]);
        foreach ($plan->areas() as $area) {
            if ($area->id !== 'places') {
                $this->assertNull($area->treeColumn, $area->id);
            }
        }
        // Krok Příprava dokladů (D109, D110): Číselné řady s výchozími daty i mapou.
        $series = $plan->area('numberSeries');
        $this->assertSame(['numberSeries', [], true, false], [$series?->standard, $series?->ensure, $series?->fromSource, $series?->optional]);
        $this->assertSame(['Číselné řady', 'Příprava dokladů'], [$series?->name, $plan->step('docsPrep')?->name]);
        // Registrace DPH jsou v Přípravě dokladů a správce daně berou z mapy osob (D112).
        $vat = $plan->area('vatRegistrations');
        $this->assertSame(['docsPrep', ['persons']], [$plan->stepOf('vatRegistrations')?->id, $vat?->references]);
        $this->assertSame(
            ['code', 'name', 'vat_id', 'tax_period_kind', 'valid_from', 'valid_to', 'tax_office_person'],
            array_map(static fn ($column): ?string => $column->column, $vat?->preview?->columns ?? []),
        );
        // Krok Doklady (D113): oblast záznamů s odkazy na vše, co doklad nese; doklad
        // řady, která se nepřevádí, se nepřevádí také (D114).
        $documents = $plan->area('documents');
        $this->assertTrue($documents?->isRecords());
        $this->assertSame(DocumentRecordFormat::FORMAT, $documents?->format);
        $this->assertSame(
            // Vlastní firma je osoba mimo mapu osob (D94) — partner dokladu na ni smí odkázat také.
            // Jednotky: jednotka řádku z mapy jednotek (D139). Pokladny: faktura hotově (D144).
            // Druhy dokladů: druh dokladu (D161).
            ['persons', 'ownPerson', 'items', 'units', 'accounts', 'docKinds', 'numberSeries', 'vatRegistrations', 'bankAccounts', 'cashDesks', 'costCenters'],
            $documents?->references,
        );
        $this->assertSame(['numberSeries'], $documents?->skipWhenNotConverted);
        // Pokladna faktury hotově je povinná, i když jsou Pokladny volitelné (D144).
        $this->assertSame(['cashDesks'], $documents?->requiredReferences);
        $this->assertSame([false, [], null, ['docs.core']], [$documents?->optional, $documents?->children, $documents?->decisions, $documents?->requiresModules]);
        $this->assertSame(['Doklady', 'Doklady'], [$documents?->name, $plan->step('documents')?->name]);
        foreach ($plan->areas() as $area) {
            if (!$area->isRecords()) {
                $this->assertSame([null, [], []], [$area->format, $area->skipWhenNotConverted, $area->requiredReferences], $area->id);
            }
        }
        foreach ($plan->areas() as $area) {
            if (!in_array($area->id, ['accounts', 'balances', 'units', 'itemKinds', 'vatGroups', 'placeKinds', 'numberSeries'], true)) {
                $this->assertSame([null, [], true, []], [$area->standard, $area->ensure, $area->fromSource, $area->modeParameters], $area->id);
            }
        }
        // Náhledy oblastí (D99): každá oblast plánu má svůj druh.
        $this->assertSame(
            [
                'parameters' => 'parameters', 'fiscalYears' => 'table', 'ownPerson' => 'ownPerson',
                'chartParameters' => 'parameters', 'accounts' => 'accounts', 'balances' => 'table',
                'bankAccounts' => 'table', 'cashDesks' => 'table', 'costCenters' => 'table', 'persons' => 'persons',
                'units' => 'table', 'itemKinds' => 'table', 'vatGroups' => 'table', 'items' => 'items',
                'placeKinds' => 'table', 'places' => 'table', 'docKinds' => 'table',
                'numberSeries' => 'table', 'vatRegistrations' => 'table',
                'documents' => 'records',
            ],
            array_combine(
                array_map(static fn (PlanArea $a): string => $a->id, $plan->areas()),
                array_map(static fn (PlanArea $a): ?string => $a->preview?->kind, $plan->areas()),
            ),
        );
        $this->assertSame(
            ['Název', 'Začátek období', 'Konec období', 'Měsíců', null],
            array_map(
                fn (PreviewColumn $c): ?string => $c->label ?? ($c->column === null ? null : self::columnLabel($years?->table, $c->column)),
                $years?->preview?->columns ?? [],
            ),
        );
        $this->assertFalse($years?->isSettings());
        $this->assertSame('Úvodní nastavení', $plan->step('setup')?->name);
        $this->assertSame('Účty', $plan->area('accounts')?->name);
        $this->assertSame('Accounts', ConversionPlan::fromArray(ConfigLocalizer::localize($raw, 'en'))->area('accounts')?->name);
    }

    /** Každý název má českou i anglickou variantu a moduly oblastí existují. */
    public function testPlanOfTheAddonIsLocalizedAndNamesRealModules(): void
    {
        $modules = array_values(array_map(
            static fn (ModuleDefinition $module): string => $module->id,
            ModuleLoader::loadAllModules(new ModulePathResolver([self::MODULES])),
        ));
        $owners = [];
        foreach (glob(self::MODULES . '/*/*/tables/*.jsonc') ?: [] as $path) {
            $parts = explode('/', str_replace(self::MODULES . '/', '', $path));
            $owners[basename($path, '.jsonc')] = $parts[0] . '.' . $parts[1];
        }

        $viewers = [];
        foreach (ModuleLoader::loadAllModules(new ModulePathResolver([self::MODULES])) as $module) {
            foreach ($module->viewers as $viewer) {
                $viewers[(string) $viewer['id']] = $module->id;
            }
        }
        $extensionColumns = [];
        foreach (glob(self::MODULES . '/*/*/extensions/*.jsonc') ?: [] as $path) {
            foreach (JsoncParser::parseFile($path)['columns'] ?? [] as $column) {
                $extensionColumns[basename($path, '.jsonc')][] = $column['id'];
            }
        }

        /** Moduly oblasti a moduly závislé tabulky, bez kterých se nepoužije. */
        $childModules = static function (array $area, string $table): array {
            $modules = $area['requiresModules'];
            foreach ($area['children'] ?? [] as $child) {
                if ($child['table'] === $table) {
                    $modules = [...$modules, ...($child['requiresModules'] ?? [])];
                }
            }
            return $modules;
        };
        foreach (JsoncParser::parseFile(self::PLAN_FILE)['steps'] as $step) {
            $this->assertSame($step['name'], $step['name:en'], $step['id']);
            $this->assertNotSame('', $step['name:cs'], $step['id']);
            foreach ($step['areas'] as $area) {
                $this->assertSame($area['name'], $area['name:en'], $area['id']);
                $this->assertNotSame('', $area['name:cs'], $area['id']);
                $this->assertNotEmpty($area['requiresModules'], $area['id']);
                foreach ($area['requiresModules'] as $module) {
                    $this->assertContains($module, $modules, $area['id']);
                }
                if (($area['kind'] ?? PlanArea::KIND_TABLE) === PlanArea::KIND_SETTINGS) {
                    // Modul parametru hlídá ConversionPlanRules.
                    $this->assertArrayNotHasKey('table', $area, $area['id']);
                    continue;
                }
                // Oblast se bez modulu své tabulky nezobrazí.
                $this->assertContains($owners[$area['table']], $area['requiresModules'], $area['id']);
                // Náhled (D99): viewer a závislé tabulky patří modulům oblasti,
                // popisky jsou v obou jazycích a nepovinný sloupec přidává rozšíření.
                $preview = $area['preview'] ?? [];
                if (isset($preview['viewer'])) {
                    $this->assertContains($viewers[$preview['viewer']] ?? null, $area['requiresModules'], $area['id']);
                }
                foreach ($preview['columns'] ?? [] as $column) {
                    if (isset($column['label'])) {
                        $this->assertSame($column['label'], $column['label:en'], $area['id']);
                        $this->assertNotSame('', $column['label:cs'], $area['id']);
                    }
                    $child = $column['count'] ?? $column['list'] ?? null;
                    if ($child !== null) {
                        $this->assertContains($owners[$child], $childModules($area, $child), $area['id']);
                    }
                    if (($column['optional'] ?? false) === true) {
                        $this->assertContains($column['column'], $extensionColumns[$area['table']] ?? [], $area['id']);
                    }
                }
                // Závislá tabulka patří modulu oblasti, nebo modulu, bez kterého
                // se nepoužije (pravidla účtování druhů, D157).
                foreach ($area['children'] ?? [] as $child) {
                    $this->assertContains($owners[$child['table']], $childModules($area, $child['table']), $area['id']);
                    foreach ($child['requiresModules'] ?? [] as $module) {
                        $this->assertContains($module, $modules, $area['id']);
                    }
                }
            }
        }
        $this->assertContains(
            ['id' => ConversionPlan::CFG_ITEM, 'file' => 'config/conversionPlan.jsonc'],
            JsoncParser::parseFile(self::MODULES . '/imports/core/module.jsonc')['config'],
        );
    }
}
