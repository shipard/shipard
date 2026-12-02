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
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConversionPlanRules;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\PlanStep;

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

        $this->assertSame(['setup', 'chart', 'codebooks'], array_map(static fn (PlanStep $s): string => $s->id, $plan->steps()));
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

    /** Skutečný plán doplňku: tvar, pravidla a obsah etapy 3a. */
    public function testPlanOfTheAddonFollowsTheRules(): void
    {
        $raw = JsoncParser::parseFile(self::PLAN_FILE);
        $plan = ConversionPlan::fromArray(ConfigLocalizer::localize($raw, 'cs'));

        $this->assertSame([], ConversionPlanRules::violations($plan, self::tables()));

        $shape = [];
        foreach ($plan->steps() as $step) {
            $shape[$step->id] = [
                'requires' => $step->requires,
                'areas' => array_map(static fn (PlanArea $a): string => $a->id . ($a->optional ? '?' : '') . ' → ' . $a->table, $step->areas),
            ];
        }
        $this->assertSame([
            'setup' => ['requires' => [], 'areas' => ['fiscalYears → economy_codebooks_fiscal_years']],
            'chart' => ['requires' => ['setup'], 'areas' => ['accounts → economy_accounting_accounts']],
            'codebooks' => ['requires' => ['chart'], 'areas' => [
                'bankAccounts → economy_codebooks_bank_accounts',
                'costCenters? → economy_codebooks_cost_centers',
            ]],
        ], $shape);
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
                // Oblast se bez modulu své tabulky nezobrazí.
                $this->assertContains($owners[$area['table']], $area['requiresModules'], $area['id']);
            }
        }
        $this->assertContains(
            ['id' => ConversionPlan::CFG_ITEM, 'file' => 'config/conversionPlan.jsonc'],
            JsoncParser::parseFile(self::MODULES . '/imports/core/module.jsonc')['config'],
        );
    }
}
