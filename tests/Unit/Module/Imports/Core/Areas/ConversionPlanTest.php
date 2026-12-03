<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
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
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;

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

        $this->assertSame(['setup', 'chart', 'codebooks', 'persons'], array_map(static fn (PlanStep $s): string => $s->id, $plan->steps()));
        $this->assertSame('Initial setup', $plan->step('setup')?->name);
        $this->assertSame([], ConversionPlan::fromArray(null)->steps());
        $this->assertSame([], ConversionPlan::empty()->areas());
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

    public function testTargetTableMustExistWithAKeyAndLineage(): void
    {
        $tables = self::tables();
        $plan = ConversionPlan::fromArray(['steps' => [self::step('setup', [], [
            self::area('costCenters', 'economy_codebooks_cost_centers'),
            self::area('unknown', 'economy_codebooks_nothing'),
            // Tabulka s přirozeným klíčem bez původu záznamu.
            self::area('cashDesks', 'economy_codebooks_cash_desks'),
            // Tabulka bez přirozeného klíče.
            self::area('sources', 'imports_core_snapshots'),
        ])]]);

        $this->assertNotNull($tables['economy_codebooks_cash_desks']->exchangeKey);
        $this->assertNull($tables['imports_core_snapshots']->exchangeKey);
        $this->assertSame([
            "Conversion plan: area 'unknown' targets unknown table 'economy_codebooks_nothing'",
            "Conversion plan: target table 'economy_codebooks_cash_desks' of area 'cashDesks' has no record lineage (source_kind + source_ref)",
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
                ['table' => 'economy_codebooks_cash_desks', 'foreignKey' => 'account'],
            ]]),
        ])]]);

        $this->assertSame('economy_codebooks_fiscal_years', self::reference($tables['economy_codebooks_fiscal_months'], 'fiscal_year'));
        $this->assertSame([
            "Conversion plan: area 'fiscalYears' names unknown child table 'economy_codebooks_nothing'",
            "Conversion plan: column 'fiscal_year' of child table 'economy_codebooks_fiscal_months' does not reference 'economy_codebooks_cost_centers', the table of area 'costCenters'",
            "Conversion plan: column 'date_begin' of child table 'economy_codebooks_fiscal_months' does not reference 'economy_accounting_accounts', the table of area 'accounts'",
            "Conversion plan: child table 'economy_codebooks_cash_desks' of area 'accounts' has no record lineage (source_kind + source_ref)",
            "Conversion plan: child table 'economy_codebooks_cash_desks' of area 'accounts' has no column 'account'",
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

    public function testAreaNotFilledFromTheSourceNeedsNoKeyOrLineage(): void
    {
        $tables = self::tables();
        $area = static fn (array $extra): ConversionPlan => ConversionPlan::fromArray(['steps' => [self::step('chart', [], [
            // Tabulka s přirozeným klíčem bez původu záznamu.
            self::area('cashDesks', 'economy_codebooks_cash_desks', $extra),
        ])]]);

        $this->assertSame(
            ["Conversion plan: target table 'economy_codebooks_cash_desks' of area 'cashDesks' has no record lineage (source_kind + source_ref)"],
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

    /** Skutečný plán doplňku: tvar, pravidla a obsah etap 3a a 3b. */
    public function testPlanOfTheAddonFollowsTheRules(): void
    {
        $raw = JsoncParser::parseFile(self::PLAN_FILE);
        $plan = ConversionPlan::fromArray(ConfigLocalizer::localize($raw, 'cs'));

        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables(), self::documentTables()));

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
                    static fn (PlanArea $a): string => $a->id . ($a->optional ? '?' : '') . ' → ' . ($a->table ?? implode(' + ', $a->parameters)),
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
                'vatRegistrations → economy_codebooks_vat_registrations',
            ]],
            'chart' => ['requires' => ['setup'], 'areas' => [
                // Druh osnovy před účty — výchozí osnova se doplňuje podle něj (D88).
                'chartParameters → economy.accountChart',
                'accounts → economy_accounting_accounts',
                'balances → economy_accbal_balances',
            ]],
            'codebooks' => ['requires' => ['chart'], 'areas' => [
                'bankAccounts → economy_codebooks_bank_accounts',
                'costCenters? → economy_codebooks_cost_centers',
            ]],
            // Osoby po účetním rozvrhu, souběžně s číselníky (D94).
            'persons' => ['requires' => ['chart'], 'areas' => [
                'persons → base_persons_persons',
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
        foreach ($plan->areas() as $area) {
            if (!in_array($area->id, ['accounts', 'balances'], true)) {
                $this->assertSame([null, [], true, []], [$area->standard, $area->ensure, $area->fromSource, $area->modeParameters], $area->id);
            }
        }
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
                foreach ($area['children'] ?? [] as $child) {
                    $this->assertContains($owners[$child['table']], $area['requiresModules'], $area['id']);
                }
            }
        }
        $this->assertContains(
            ['id' => ConversionPlan::CFG_ITEM, 'file' => 'config/conversionPlan.jsonc'],
            JsoncParser::parseFile(self::MODULES . '/imports/core/module.jsonc')['config'],
        );
    }
}
