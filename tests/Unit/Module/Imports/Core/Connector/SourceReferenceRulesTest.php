<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\SourceReferenceRules;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;

/**
 * Odkazy v hodnotě mapy proti plánu převodu a definicím tabulek
 * (#185 D104, tasks/import-map-references.md U3).
 */
class SourceReferenceRulesTest extends TestCase
{
    private const ITEMS = 'test_items';
    private const BARCODES = 'test_item_barcodes';
    private const ACCOUNTS = 'test_accounts';
    private const KINDS = 'test_kinds';
    private const UNITS = 'test_units';

    /** @return array<string, TableDefinition> */
    private static function tables(): array
    {
        $table = static fn (int $id, string $name, string $key, array $columns): TableDefinition => TableDefinition::fromArray([
            'tableId' => $id,
            'name' => $name,
            'exchangeKey' => $key,
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ['id' => $key, 'name' => 'Code', 'type' => 'varchar', 'length' => 20],
                ...$columns,
            ],
        ]);
        $reference = static fn (string $id, string $to): array => ['id' => $id, 'name' => $id, 'type' => 'int', 'nullable' => true, 'reference' => $to];

        return [
            self::ITEMS => $table(1, self::ITEMS, 'code', [
                ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 80],
                $reference('account', self::ACCOUNTS),
                $reference('kind', self::KINDS),
                $reference('unit', self::UNITS),
                $reference('parent', self::ITEMS),
            ]),
            self::BARCODES => $table(2, self::BARCODES, 'code', [
                $reference('item', self::ITEMS),
                $reference('unit', self::UNITS),
                ['id' => 'note', 'name' => 'Note', 'type' => 'varchar', 'length' => 80],
            ]),
            self::ACCOUNTS => $table(3, self::ACCOUNTS, 'number', []),
            self::KINDS => $table(4, self::KINDS, 'code', []),
            self::UNITS => $table(5, self::UNITS, 'code', []),
        ];
    }

    /** @param bool $tree oblast `items` je strom nad sloupcem `parent` (#185 D123) */
    private static function plan(bool $tree = false): ConversionPlan
    {
        $area = static fn (string $id, string $table, array $extra = []): array => ['id' => $id, 'name' => $id, 'table' => $table] + $extra;

        return ConversionPlan::fromArray(['steps' => [
            ['id' => 'chart', 'order' => 10, 'areas' => [$area('accounts', self::ACCOUNTS), $area('units', self::UNITS)]],
            ['id' => 'items', 'order' => 20, 'requires' => ['chart'], 'areas' => [
                $area('kinds', self::KINDS),
                $area('items', self::ITEMS, [
                    'references' => ['accounts', 'kinds'],
                    'children' => [['table' => self::BARCODES, 'foreignKey' => 'item']],
                ] + ($tree ? ['treeColumn' => 'parent'] : [])),
            ]],
        ]]);
    }

    /** @return array<string, MapDefinition> */
    private static function maps(): array
    {
        return [
            'accounts' => new MapDefinition('accounts', 'Accounts', self::ACCOUNTS),
            // Mapa s jinou oblastí, než je její id.
            'itemKinds' => new MapDefinition('itemKinds', 'Kinds', self::KINDS, area: 'kinds'),
            'units' => new MapDefinition('units', 'Units', self::UNITS),
            'items' => new MapDefinition('items', 'Items', self::ITEMS),
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @param list<array{key: string, values: array<string, mixed>}> $barcodes
     * @return list<string>
     */
    private static function violations(array $values, array $barcodes = [], bool $inPlan = true, bool $tree = false): array
    {
        $plan = self::plan($tree);
        $value = new SourceValue(
            'I1',
            'Item 1',
            new SourceStats(),
            createValues: $values + ['code' => 'I1', 'name' => 'Item 1'],
            createChildren: $barcodes === [] ? null : [self::BARCODES => $barcodes],
        );
        return SourceReferenceRules::violations($value, $inPlan ? $plan->area('items') : null, self::tables(), self::maps(), $plan);
    }

    public function testReferencesToDeclaredAreasPass(): void
    {
        $this->assertSame([], self::violations([]));
        $this->assertSame([], self::violations([
            'account' => ['map' => 'accounts', 'key' => '518100'],
            'kind' => ['map' => 'itemKinds', 'key' => 'srv'],
        ]));
        $this->assertSame([], self::violations(['account' => ['ref' => '@518100'], 'kind' => ['ref' => '@code:srv']]));
        // Skalár a `null` odkaz nejsou — pravidla se jich netýkají, ani mimo plán.
        $this->assertSame([], self::violations(['account' => 7, 'kind' => null, 'unit' => '@ks'], inPlan: false));
        $blocked = new SourceValue('I2', 'Item 2', new SourceStats(), createBlocked: 'No.');
        $this->assertSame([], SourceReferenceRules::violations($blocked, null, self::tables(), self::maps(), self::plan()));
    }

    public function testColumnMustReferenceATable(): void
    {
        $this->assertSame(
            ["Source value 'I1': column 'name' of '" . self::ITEMS . "' references no table, so it must not carry a reference"],
            self::violations(['name' => ['ref' => '@x']]),
        );
        $this->assertSame(
            ["Source value 'I1': column 'code' is the natural key of '" . self::ITEMS . "', so it must not be a reference"],
            self::violations(['code' => ['map' => 'accounts', 'key' => 'I1']]),
        );
    }

    public function testReferenceByKeyNeedsATableOfAReferencedArea(): void
    {
        $this->assertSame(
            ["Source value 'I1': column 'unit' references '" . self::UNITS . "', which is not the table of an area the area 'items' names in references"],
            self::violations(['unit' => ['ref' => '@ks']]),
        );
        // Ani vlastní tabulka oblasti — oblast na sebe neodkazuje.
        $this->assertSame(
            ["Source value 'I1': column 'parent' references '" . self::ITEMS . "', which is not the table of an area the area 'items' names in references"],
            self::violations(['parent' => ['ref' => '@I0']]),
        );
    }

    public function testReferenceThroughAMapNeedsAMapOfAReferencedArea(): void
    {
        $this->assertSame(
            ["Source value 'I1': column 'unit' refers to the map 'units' of the area 'units', which the area 'items' does not name in references"],
            self::violations(['unit' => ['map' => 'units', 'key' => 'ks']]),
        );
        $this->assertSame(
            ["Source value 'I1': column 'account' refers to the map 'chart', which the connector does not have"],
            self::violations(['account' => ['map' => 'chart', 'key' => '518100']]),
        );
        // Mapa z `references`, ale s jinou cílovou tabulkou, než na kterou sloupec odkazuje.
        $this->assertSame(
            ["Source value 'I1': column 'account' references '" . self::ACCOUNTS . "', but the map 'itemKinds' targets '" . self::KINDS . "'"],
            self::violations(['account' => ['map' => 'itemKinds', 'key' => 'srv']]),
        );
    }

    public function testColumnTheTableDoesNotHaveIsNotAViolation(): void
    {
        // Sloupec z rozšíření modulu, který ve zdroji dat není zapnutý.
        $this->assertSame([], self::violations(['accounting_account' => ['map' => 'units', 'key' => 'ks']]));
        $this->assertSame([], self::violations([], [['key' => 'b-1', 'values' => ['no_such_column' => ['ref' => '@x']]]]));
    }

    public function testReferenceOutsideThePlanIsAViolation(): void
    {
        $this->assertSame(
            ["Source value 'I1': column 'account' carries a reference, but the map has no area of the conversion plan"],
            self::violations(['account' => ['map' => 'accounts', 'key' => '518100']], inPlan: false),
        );
    }

    public function testChildRowsFollowTheSameRules(): void
    {
        $this->assertSame([], self::violations([], [
            ['key' => 'b-1', 'values' => ['code' => '859', 'note' => 'x']],
        ]));

        $this->assertSame([
            "Source value 'I1': column 'unit' refers to the map 'units' of the area 'units', which the area 'items' does not name in references",
            "Source value 'I1': row 'b-1' of '" . self::BARCODES . "': column 'unit' references '" . self::UNITS . "', which is not the table of an area the area 'items' names in references",
            "Source value 'I1': row 'b-2' of '" . self::BARCODES . "': column 'note' of '" . self::BARCODES . "' references no table, so it must not carry a reference",
            "Source value 'I1': row 'b-2' of '" . self::BARCODES . "': column 'unit' refers to the map 'units' of the area 'units', which the area 'items' does not name in references",
        ], self::violations(['unit' => ['map' => 'units', 'key' => 'ks']], [
            ['key' => 'b-1', 'values' => ['code' => '859', 'unit' => ['ref' => '@ks']]],
            ['key' => 'b-2', 'values' => ['note' => ['ref' => '@x'], 'unit' => ['map' => 'units', 'key' => 'ks']]],
        ]));
    }

    /** Oblast se stromem (#185 D123): sloupec stromu smí odkazovat do vlastní oblasti. */
    public function testTreeColumnMayReferToTheOwnArea(): void
    {
        $this->assertSame([], self::violations(['parent' => ['map' => 'items', 'key' => 'I0']], tree: true));
        $this->assertSame([], self::violations(['parent' => ['ref' => '@I0']], tree: true));
        $this->assertSame([], self::violations(['parent' => null, 'account' => ['map' => 'accounts', 'key' => '518100']], tree: true));

        // Bez sloupce stromu v plánu je odkaz do vlastní mapy porušení jako dřív.
        $this->assertSame(
            ["Source value 'I1': column 'parent' refers to the map 'items' of the area 'items', which the area 'items' does not name in references"],
            self::violations(['parent' => ['map' => 'items', 'key' => 'I0']]),
        );
    }

    public function testOnlyTheTreeColumnMayReferToTheOwnArea(): void
    {
        // Jiný sloupec do vlastní mapy nesmí — ani když na vlastní tabulku odkazuje.
        $tables = self::tables();
        $plan = ConversionPlan::fromArray(['steps' => [['id' => 'items', 'order' => 10, 'areas' => [
            ['id' => 'items', 'name' => 'items', 'table' => self::ITEMS, 'treeColumn' => 'parent', 'children' => [['table' => self::BARCODES, 'foreignKey' => 'item']]],
        ]]]]);
        $value = new SourceValue(
            'I1',
            'Item 1',
            new SourceStats(),
            createValues: ['code' => 'I1', 'kind' => ['map' => 'items', 'key' => 'I0']],
            // Závislý řádek sloupec stromu nemá: odkaz na vlastní oblast je porušení.
            createChildren: [self::BARCODES => [['key' => 'b-1', 'values' => ['item' => ['map' => 'items', 'key' => 'I0']]]]],
        );

        $this->assertSame([
            "Source value 'I1': column 'kind' refers to the map 'items' of the area 'items', which the area 'items' does not name in references",
            "Source value 'I1': row 'b-1' of '" . self::BARCODES . "': column 'item' refers to the map 'items' of the area 'items', which the area 'items' does not name in references",
        ], SourceReferenceRules::violations($value, $plan->area('items'), $tables, self::maps(), $plan));

        // Do cizí oblasti sloupec stromu smí jen podle `references` — jako každý jiný.
        $this->assertSame(
            ["Source value 'I1': column 'parent' refers to the map 'units' of the area 'units', which the area 'items' does not name in references"],
            self::violations(['parent' => ['map' => 'units', 'key' => 'ks']], tree: true),
        );
    }
}
