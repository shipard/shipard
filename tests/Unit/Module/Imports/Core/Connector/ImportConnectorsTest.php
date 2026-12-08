<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\AccountTurnover;
use Shipard\Module\Imports\Core\Connector\AccountTurnoverSource;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\MapDefinitionRules;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Test\ImportConnector\NotAConnector;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Registr konektorů (#185 task U1): registrace z dalšího kořene modulů přes
 * `importConnectors` → cfgItem → instance, chyby deklarace a pravidla
 * definic map.
 */
class ImportConnectorsTest extends TestCase
{
    private string $tmpDir;

    private static function root(): string
    {
        return dirname(__DIR__, 6);
    }

    private static function fixtureRoot(): string
    {
        return self::root() . '/tests/Fixtures/modules';
    }

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd_test_' . uniqid();
        mkdir($this->tmpDir . '/config/configuration', 0755, true);
        ModuleClassLoader::register(new ModulePathResolver([self::root() . '/modules', self::fixtureRoot()]));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([self::root() . '/modules']));
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    /** @param list<ModuleDefinition> $modules */
    private function compiled(array $modules, ModulePathResolver $resolver): ConfigRuntime
    {
        ConfigCompiler::compile($modules, $resolver, ['en'], $this->tmpDir . '/config/configuration');
        return ConfigRuntime::load($this->tmpDir, 'en');
    }

    private function stubModule(string $id, string $class): ModuleDefinition
    {
        $path = $this->tmpDir . '/modules/' . str_replace('.', '/', $id);
        mkdir($path, 0755, true);
        file_put_contents($path . '/module.jsonc', '');
        return ModuleDefinition::fromArray([
            'id' => $id,
            'name' => $id,
            'importConnectors' => [['id' => 'testSystem', 'class' => $class]],
        ]);
    }

    public function testConnectorFromAnExtraRootIsRegistered(): void
    {
        $resolver = new ModulePathResolver([self::fixtureRoot()]);
        $module = ModuleLoader::loadModule($resolver->getPath('test.importConnector'));

        $connectors = ImportConnectors::fromConfig($this->compiled([$module], $resolver));

        $this->assertSame(['testSystem'], $connectors->kinds());
        $this->assertInstanceOf(TestSystemConnector::class, $connectors->get('testSystem'));
        $this->assertTrue($connectors->has('testSystem'));
        $this->assertNull($connectors->get('oldShipard'));
        $this->assertSame('Střediska', $connectors->map('testSystem', 'costCenters')?->nameIn('cs'));
        $this->assertSame('Cost centers', $connectors->map('testSystem', 'costCenters')?->nameIn('de'));
        $this->assertNull($connectors->map('testSystem', 'unknown'));
        $this->assertNull($connectors->map('oldShipard', 'costCenters'));
    }

    public function testDataSourceWithoutConnectorsHasAnEmptyRegistry(): void
    {
        $this->assertSame([], ImportConnectors::fromConfig(null)->kinds());

        $resolver = new ModulePathResolver([self::fixtureRoot()]);
        $this->assertSame([], ImportConnectors::fromConfig($this->compiled([], $resolver))->kinds());
    }

    public function testDeclaredClassMustExistAndImplementTheInterface(): void
    {
        foreach ([
            ['Shipard\\Module\\Test\\ImportConnector\\Missing', 'not found'],
            [NotAConnector::class, 'does not implement ImportConnector'],
        ] as $index => [$class, $message]) {
            // Resolver čte strom při vzniku — až po založení modulu.
            $module = $this->stubModule('test.broken' . $index, $class);
            $config = $this->compiled([$module], new ModulePathResolver([$this->tmpDir . '/modules']));
            try {
                ImportConnectors::fromConfig($config);
                $this->fail($message);
            } catch (\LogicException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testRegistryIsTheCompilerItem(): void
    {
        $this->assertSame(ConfigCompiler::IMPORT_CONNECTORS_ITEM, ImportConnectors::CFG_ITEM);
    }

    public function testFixtureConnectorMapsFollowTheRules(): void
    {
        // Proti skutečnému plánu převodu doplňku: každá mapa má svou oblast.
        $this->assertSame([], MapDefinitionRules::violations('testSystem', new TestSystemConnector(), [
            'economy_codebooks_fiscal_years' => $this->table('economy/codebooks', 'economy_codebooks_fiscal_years'),
            'base_persons_persons' => $this->table('base/persons', 'base_persons_persons'),
            'economy_codebooks_vat_registrations' => $this->table('economy/codebooks', 'economy_codebooks_vat_registrations'),
            'economy_codebooks_cost_centers' => $this->table('economy/codebooks', 'economy_codebooks_cost_centers'),
            'economy_codebooks_bank_accounts' => $this->table('economy/codebooks', 'economy_codebooks_bank_accounts'),
            'economy_accounting_accounts' => $this->table('economy/accounting', 'economy_accounting_accounts'),
            'economy_items_kinds' => $this->table('economy/items', 'economy_items_kinds'),
            'economy_items' => $this->table('economy/items', 'economy_items'),
            'docs_core_number_series' => $this->table('docs/core', 'docs_core_number_series'),
            'base_places_places' => $this->table('base/places', 'base_places_places'),
        ], ConversionPlan::fromConfig(null)));
    }

    /** Cílová tabulka mapy musí umět nést původ záznamu (#185 D70, U4). */
    public function testTargetTableWithoutLineageIsAViolation(): void
    {
        $connector = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [
                    new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers'),
                    new MapDefinition('workOrderKinds', 'Work order kinds', 'economy_work_orders_kinds'),
                ];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };

        $violations = MapDefinitionRules::violations('testSystem', $connector, [
            'economy_codebooks_cost_centers' => $this->table('economy/codebooks', 'economy_codebooks_cost_centers'),
            'economy_work_orders_kinds' => $this->table('economy/workOrders', 'economy_work_orders_kinds'),
        ], self::plan(['costCenters' => 'economy_codebooks_cost_centers', 'workOrderKinds' => 'economy_work_orders_kinds']));

        $this->assertCount(1, $violations);
        $this->assertStringContainsString(
            "target table 'economy_work_orders_kinds' of map 'workOrderKinds' has no record lineage",
            $violations[0],
        );
    }

    public function testAccountTurnoverSourceMustNameOneOfItsMaps(): void
    {
        $connector = new class implements ImportConnector, AccountTurnoverSource {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers')];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }

            public function accountsMapId(): string
            {
                return 'accounts';
            }

            public function accountTurnovers(RawSnapshotReader $raw, string $dateFrom, string $dateTo): iterable
            {
                return [];
            }
        };

        $violations = MapDefinitionRules::violations('testSystem', $connector, [
            'economy_codebooks_cost_centers' => $this->table('economy/codebooks', 'economy_codebooks_cost_centers'),
        ], self::plan(['costCenters' => 'economy_codebooks_cost_centers']));

        $this->assertCount(1, $violations);
        $this->assertStringContainsString("accountsMapId() names the map 'accounts'", $violations[0]);
        // Testovací konektor můstek podporuje a mapu účtů má.
        $fixture = new TestSystemConnector();
        $this->assertInstanceOf(AccountTurnoverSource::class, $fixture);
        $this->assertContains($fixture->accountsMapId(), array_map(static fn (MapDefinition $map): string => $map->id, $fixture->maps()));
    }

    public function testAccountTurnoverKeepsItsKeyAndRejectsInvalidValues(): void
    {
        $turnover = new AccountTurnover('518100', 1500.5, 0.0, 3);
        $this->assertSame(['518100', 1500.5, 0.0, 3], [$turnover->key, $turnover->debit, $turnover->credit, $turnover->count]);

        foreach ([['', 1], [str_repeat('x', 101), 1], ['518100', -1]] as [$key, $count]) {
            try {
                new AccountTurnover($key, 0.0, 0.0, $count);
                $this->fail('neplatný obrat');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('ccount turnover', $e->getMessage());
            }
        }
    }

    public function testMapRulesReportUnknownTableMissingKeyAndDuplicateId(): void
    {
        $connector = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [
                    new MapDefinition('accounts', 'Accounts', 'economy_accounting_accounts'),
                    new MapDefinition('accounts', 'Accounts again', 'economy_codebooks_cost_centers'),
                    new MapDefinition('months', 'Months', 'economy_codebooks_fiscal_months'),
                ];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };

        $violations = MapDefinitionRules::violations('testSystem', $connector, [
            'economy_codebooks_cost_centers' => $this->table('economy/codebooks', 'economy_codebooks_cost_centers'),
            'economy_codebooks_fiscal_months' => $this->table('economy/codebooks', 'economy_codebooks_fiscal_months'),
        ], self::plan(['accounts' => 'economy_accounting_accounts', 'months' => 'economy_codebooks_fiscal_months']));

        // Zdvojená mapa `accounts` porušuje i pravidla oblasti (dvě mapy,
        // jiná tabulka) — ta hlídá testMapMustJoinAnAreaOfThePlanWithTheSameTable.
        $violations = array_values(array_filter($violations, static fn (string $v): bool => !str_contains($v, "area 'accounts'")));
        $this->assertCount(3, $violations);
        $this->assertStringContainsString("map 'accounts' targets unknown table 'economy_accounting_accounts'", $violations[0]);
        $this->assertStringContainsString("map 'accounts' is defined twice", $violations[1]);
        $this->assertStringContainsString("target table 'economy_codebooks_fiscal_months' of map 'months' has no exchangeKey", $violations[2]);
    }

    /**
     * Mapa pro oblast, kterou plán zdroje dat nemá, míří do tabulky modulu,
     * který ve zdroji dat není — obnova ji přeskočí, chybějící tabulka
     * porušení není (#185 D125). S oblastí v plánu porušení zůstává.
     */
    public function testUnknownTableIsAViolationOnlyForAMapOfAnAreaInThePlan(): void
    {
        $connector = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [
                    new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers'),
                    new MapDefinition('addonKinds', 'Addon kinds', 'test_addon_kinds'),
                ];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };
        // Zdroj dat bez modulu: tabulku `test_addon_kinds` nemá.
        $tables = ['economy_codebooks_cost_centers' => $this->table('economy/codebooks', 'economy_codebooks_cost_centers')];

        // Plán bez kroku modulu: oblast `addonKinds` v něm není.
        $this->assertSame([], MapDefinitionRules::violations(
            'testSystem',
            $connector,
            $tables,
            self::plan(['costCenters' => 'economy_codebooks_cost_centers']),
        ));

        // Oblast v plánu je a tabulka chybí — chyba konektoru jako dosud.
        $this->assertSame(
            ["Import connector 'testSystem': map 'addonKinds' targets unknown table 'test_addon_kinds'"],
            MapDefinitionRules::violations(
                'testSystem',
                $connector,
                $tables,
                self::plan(['costCenters' => 'economy_codebooks_cost_centers', 'addonKinds' => 'test_addon_kinds']),
            ),
        );
    }

    /** Tabulku, která ve zdroji dat je, hlídají pravidla i u mapy mimo plán (#185 D125). */
    public function testMapOutsideThePlanStillNeedsKeyAndLineageOfAnExistingTable(): void
    {
        $connector = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [new MapDefinition('workOrderKinds', 'Work order kinds', 'economy_work_orders_kinds')];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };

        $violations = MapDefinitionRules::violations('testSystem', $connector, [
            'economy_work_orders_kinds' => $this->table('economy/workOrders', 'economy_work_orders_kinds'),
        ], self::plan([]));

        $this->assertCount(1, $violations);
        $this->assertStringContainsString(
            "target table 'economy_work_orders_kinds' of map 'workOrderKinds' has no record lineage",
            $violations[0],
        );
    }

    /** Mapa se připojuje k oblasti plánu převodu (#185 D66, D67, U2). */
    public function testMapMustJoinAnAreaOfThePlanWithTheSameTable(): void
    {
        $connector = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [
                    // Výchozí oblast je id mapy.
                    new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers'),
                    // Oblast, kterou plán zdroje dat nemá (krok vypnutého modulu) —
                    // není porušení, obnova mapu přeskočí (D125).
                    new MapDefinition('projects', 'Projects', 'economy_codebooks_cost_centers'),
                    // Druhá mapa téže oblasti.
                    new MapDefinition('departments', 'Departments', 'economy_codebooks_cost_centers', area: 'costCenters'),
                    // Jiná tabulka, než má oblast.
                    new MapDefinition('ledger', 'Ledger', 'economy_codebooks_cost_centers', area: 'accounts'),
                ];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };

        $violations = MapDefinitionRules::violations('testSystem', $connector, [
            'economy_codebooks_cost_centers' => $this->table('economy/codebooks', 'economy_codebooks_cost_centers'),
            'economy_accounting_accounts' => $this->table('economy/accounting', 'economy_accounting_accounts'),
        ], self::plan(['costCenters' => 'economy_codebooks_cost_centers', 'accounts' => 'economy_accounting_accounts']));

        $this->assertSame([
            "Import connector 'testSystem': area 'costCenters' has two maps ('costCenters' and 'departments')",
            "Import connector 'testSystem': map 'ledger' targets 'economy_codebooks_cost_centers', but its area 'accounts' targets 'economy_accounting_accounts'",
        ], $violations);
    }

    /** Oblast, kterou zdroj převodu neplní, mapu mít nesmí (#185 D85). */
    public function testMapMustNotJoinAnAreaNotFilledFromTheSource(): void
    {
        $connector = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers')];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };
        $plan = ConversionPlan::fromArray(['steps' => [['id' => 'step', 'name' => 'Step', 'areas' => [
            ['id' => 'costCenters', 'name' => 'Cost centers', 'table' => 'economy_codebooks_cost_centers', 'fromSource' => false],
        ]]]]);

        $this->assertSame(
            ["Import connector 'testSystem': map 'costCenters' joins the area 'costCenters', which is not filled from the source"],
            MapDefinitionRules::violations('testSystem', $connector, [
                'economy_codebooks_cost_centers' => $this->table('economy/codebooks', 'economy_codebooks_cost_centers'),
            ], $plan),
        );
    }

    public function testMapOfAnOptionalAreaMustNotDefaultToSkip(): void
    {
        $connector = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [
                    new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers', defaultPolicy: MapPolicy::Skip),
                    new MapDefinition('projects', 'Projects', 'economy_codebooks_cost_centers', defaultPolicy: MapPolicy::Skip),
                    new MapDefinition('orders', 'Orders', 'economy_codebooks_cost_centers'),
                ];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };

        $table = 'economy_codebooks_cost_centers';
        $violations = MapDefinitionRules::violations(
            'testSystem',
            $connector,
            [$table => $this->table('economy/codebooks', $table)],
            self::plan(['costCenters' => $table, 'projects' => $table, 'orders' => $table], optional: ['costCenters', 'orders']),
        );

        $this->assertCount(1, $violations);
        $this->assertStringContainsString("map 'costCenters' of the optional area 'costCenters' must not default to the policy 'skip'", $violations[0]);
        // Volitelnost říká plán: v plánu doplňku jsou volitelná střediska a místa.
        $plan = ConversionPlan::fromConfig(null);
        $optional = array_filter(
            (new TestSystemConnector())->maps(),
            static fn (MapDefinition $map): bool => $plan->area($map->areaId())?->optional === true,
        );
        $this->assertSame([TestSystemConnector::MAP_COST_CENTERS, TestSystemConnector::MAP_PLACES], array_column($optional, 'id'));
    }

    public function testMapDefinitionValidatesItsShape(): void
    {
        foreach ([
            [['id' => 'cost-centers'], 'must be an identifier'],
            [['name' => ''], 'name must not be empty'],
            [['targetTable' => ''], 'targetTable must not be empty'],
            [['proposeCreate' => true], 'proposeCreate requires canCreate'],
            [['area' => 'cost-centers'], "area 'cost-centers' must be an identifier"],
        ] as [$override, $message]) {
            $args = $override + ['id' => 'costCenters', 'name' => 'Cost centers', 'targetTable' => 'economy_codebooks_cost_centers'];
            try {
                new MapDefinition(...$args);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testAreaOfAMapDefaultsToItsId(): void
    {
        $this->assertSame('costCenters', (new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers'))->areaId());
        $this->assertSame('dimensions', (new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers', area: 'dimensions'))->areaId());
    }

    /**
     * Plán s jedním krokem pro test pravidel map.
     *
     * @param array<string, string> $areas id oblasti → cílová tabulka
     * @param list<string> $optional volitelné oblasti
     */
    private static function plan(array $areas, array $optional = []): ConversionPlan
    {
        $list = [];
        foreach ($areas as $id => $table) {
            $list[] = ['id' => $id, 'name' => $id, 'table' => $table, 'optional' => in_array($id, $optional, true)];
        }
        return ConversionPlan::fromArray(['steps' => [['id' => 'step', 'name' => 'Step', 'areas' => $list]]]);
    }

    private function table(string $module, string $table): TableDefinition
    {
        return TableDefinition::fromArray(
            JsoncParser::parseFile(self::root() . "/modules/{$module}/tables/{$table}.jsonc"),
        );
    }
}
