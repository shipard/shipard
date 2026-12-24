<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Utils\JsoncParser;

/**
 * Kontrakt původu záznamu (#185 D70) nad skutečnými definicemi tabulek
 * všech modulů repozitáře i fixture modulů: tabulka, která má `source_kind`
 * nebo `source_ref`, má oba v kontraktním tvaru a index nad dvojicí.
 */
class RecordLineageContractTest extends TestCase
{
    /** Tabulky, které původ nést musí — zmizet smí jen rozhodnutím. */
    private const WITH_LINEAGE = [
        'base_persons_addresses',
        'base_persons_bank_accounts',
        'base_persons_persons',
        'base_places_places',
        'core_units',
        'docs_core_heads',
        'docs_core_kinds',
        'docs_core_number_series',
        'economy_accounting_accounts',
        'economy_accounting_rules',
        'economy_codebooks_bank_accounts',
        'economy_codebooks_cash_desks',
        'economy_codebooks_cost_centers',
        'economy_codebooks_fiscal_months',
        'economy_codebooks_fiscal_years',
        'economy_codebooks_vat_registrations',
        'economy_items',
        'economy_items_kinds',
        'economy_items_vat_groups',
        'facility_buildings_contract_kinds',
        'facility_buildings_contracts',
    ];

    /**
     * Tabulky, kde `source_kind` znamená něco jiného než původ záznamu —
     * tabulka → proč. Vznikly před kontraktem a přejmenování by zasáhlo
     * účtování a saldokonto. Nová tabulka sem nepatří: pro jiný význam
     * jiné jméno sloupce.
     */
    private const OTHER_MEANING = [
        'economy_accounting_journal' => 'polymorfní zdroj zápisu deníku (doklad / bankovní transakce)',
        'economy_accbal_ledger'      => 'polymorfní zdroj saldo pohybu, kopie z deníku',
        'base_registry_documents'    => 'způsob vzniku dokumentu spisovny, povinný s výchozí hodnotou',
        'imports_core_sources'       => 'druh cizího systému zdroje převodu',
    ];

    /** @return array<string, array<string, mixed>> název tabulky → surová definice */
    private static function definitions(): array
    {
        $root = dirname(__DIR__, 4);
        $paths = [
            ...(glob($root . '/modules/*/*/tables/*.jsonc') ?: []),
            ...(glob($root . '/tests/Fixtures/modules/*/*/tables/*.jsonc') ?: []),
        ];
        $definitions = [];
        foreach ($paths as $path) {
            $definitions[basename($path, '.jsonc')] = JsoncParser::parseFile($path);
        }
        return $definitions;
    }

    public function testEveryTableWithLineageColumnsKeepsTheContract(): void
    {
        $violations = [];
        foreach (self::definitions() as $name => $data) {
            if (isset(self::OTHER_MEANING[$name])) {
                continue;
            }
            array_push($violations, ...RecordLineage::violations($name, TableDefinition::fromArray($data)));
        }
        $this->assertSame([], $violations);
    }

    public function testExpectedTablesCarryLineage(): void
    {
        $definitions = self::definitions();
        foreach (self::WITH_LINEAGE as $table) {
            $this->assertArrayHasKey($table, $definitions);
            $this->assertTrue(
                RecordLineage::has($table, TableDefinition::fromArray($definitions[$table])),
                "{$table} must carry record lineage",
            );
        }
    }

    /**
     * Seznam výjimek nesmí zastarat: každá tabulka v něm existuje, sloupec
     * `source_kind` opravdu má a kontraktní tvar opravdu nemá.
     */
    public function testOtherMeaningListIsCurrent(): void
    {
        $definitions = self::definitions();
        foreach (array_keys(self::OTHER_MEANING) as $table) {
            $this->assertArrayHasKey($table, $definitions, "{$table}: remove it from OTHER_MEANING");
            $definition = TableDefinition::fromArray($definitions[$table]);
            $this->assertContains(
                RecordLineage::KIND_COLUMN,
                array_map(static fn ($column): string => $column->id, $definition->columns),
                "{$table} no longer has source_kind — remove it from OTHER_MEANING",
            );
            $this->assertNotSame(
                [],
                RecordLineage::violations($table, $definition),
                "{$table} keeps the contract — remove it from OTHER_MEANING",
            );
            $this->assertFalse(RecordLineage::has($table, $definition));
        }
    }

    /** Rozšíření tabulek sloupce původu nepřidávají — patří do definice tabulky. */
    public function testExtensionsDoNotAddLineageColumns(): void
    {
        $root = dirname(__DIR__, 4);
        $offenders = [];
        foreach (glob($root . '/modules/*/*/extensions/*.jsonc') ?: [] as $path) {
            foreach (JsoncParser::parseFile($path)['columns'] ?? [] as $column) {
                if (in_array($column['id'] ?? null, [RecordLineage::KIND_COLUMN, RecordLineage::REF_COLUMN], true)) {
                    $offenders[] = substr($path, strlen($root) + 1) . ': ' . $column['id'];
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    public function testImportKind(): void
    {
        $this->assertSame('import.oldShipard', RecordLineage::importKind('oldShipard'));
    }

    public function testTableWithoutLineageColumnsIsNotAViolation(): void
    {
        $definition = self::table([], []);
        $this->assertSame([], RecordLineage::violations('test_plain', $definition));
        $this->assertFalse(RecordLineage::has('test_plain', $definition));
    }

    public function testContractShapePasses(): void
    {
        $definition = self::table([self::kind(), self::ref()], [self::index()]);
        $this->assertSame([], RecordLineage::violations('test_lineage', $definition));
        $this->assertTrue(RecordLineage::has('test_lineage', $definition));
    }

    public function testUniqueIndexOverThePairPasses(): void
    {
        $definition = self::table([self::kind(), self::ref()], [self::index(['type' => 'unique'])]);
        $this->assertSame([], RecordLineage::violations('test_lineage', $definition));
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param list<array<string, mixed>> $indexes
     */
    #[DataProvider('brokenShapes')]
    public function testBrokenShapeIsAViolation(array $columns, array $indexes, string $expected): void
    {
        $definition = self::table($columns, $indexes);
        $violations = RecordLineage::violations('test_lineage', $definition);

        $this->assertNotSame([], $violations);
        $this->assertStringContainsString($expected, implode("\n", $violations));
        $this->assertFalse(RecordLineage::has('test_lineage', $definition));
    }

    /** @return array<string, array{list<array<string, mixed>>, list<array<string, mixed>>, string}> */
    public static function brokenShapes(): array
    {
        return [
            'source_ref s jinou délkou' => [
                [self::kind(), self::ref(['length' => 100])], [self::index()],
                'test_lineage.source_ref: must be varchar(60)',
            ],
            'source_ref jiného typu' => [
                [self::kind(), self::ref(['type' => 'int', 'length' => null])], [self::index()],
                'test_lineage.source_ref: must be varchar(60)',
            ],
            'source_kind jako varchar' => [
                [self::kind(['type' => 'varchar']), self::ref()], [self::index()],
                'test_lineage.source_kind: must be enumString(40)',
            ],
            'povinný source_kind' => [
                [self::kind(['nullable' => false]), self::ref()], [self::index()],
                'test_lineage.source_kind: must be nullable',
            ],
            'source_ref není systémový' => [
                [self::kind(), self::ref(['system' => false])], [self::index()],
                'test_lineage.source_ref: must be a system column',
            ],
            'jiná skupina' => [
                [self::kind(['group' => 'status']), self::ref()], [self::index()],
                "must be in the column group 'lineage'",
            ],
            'jen source_ref (jiný význam pod tímto jménem)' => [
                [self::ref()], [],
                "column 'source_kind' is missing",
            ],
            'jen source_kind' => [
                [self::kind()], [],
                "column 'source_ref' is missing",
            ],
            'bez indexu' => [
                [self::kind(), self::ref()], [],
                "index 'idx_source'",
            ],
            'index jen nad jedním sloupcem' => [
                [self::kind(), self::ref()], [self::index(['columns' => [['column' => 'source_ref']]])],
                "index 'idx_source'",
            ],
            'index pod jiným jménem' => [
                [self::kind(), self::ref()], [self::index(['id' => 'idx_source_ref'])],
                "index 'idx_source'",
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param list<array<string, mixed>> $indexes
     */
    private static function table(array $columns, array $indexes): TableDefinition
    {
        return TableDefinition::fromArray([
            'tableId' => 9001,
            'name' => 'Lineage test',
            'columnGroups' => [['id' => 'lineage', 'name' => 'Lineage'], ['id' => 'status', 'name' => 'Status']],
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ...$columns,
            ],
            'indexes' => $indexes,
        ]);
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function kind(array $override = []): array
    {
        return array_filter($override + [
            'id' => 'source_kind', 'name' => 'Source kind', 'type' => 'enumString', 'length' => 40,
            'cfgItem' => 'core.system.sourceKinds', 'nullable' => true, 'system' => true, 'group' => 'lineage',
        ], static fn ($value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function ref(array $override = []): array
    {
        return array_filter($override + [
            'id' => 'source_ref', 'name' => 'Source reference', 'type' => 'varchar', 'length' => 60,
            'nullable' => true, 'system' => true, 'group' => 'lineage',
        ], static fn ($value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function index(array $override = []): array
    {
        return $override + [
            'id' => 'idx_source', 'type' => 'index',
            'columns' => [['column' => 'source_kind'], ['column' => 'source_ref']],
        ];
    }
}
