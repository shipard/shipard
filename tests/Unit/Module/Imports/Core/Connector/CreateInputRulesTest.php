<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\CreateInput;
use Shipard\Module\Imports\Core\Connector\CreateInputRules;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;

/**
 * Vstupy založení v definici mapy proti plánu převodu a definicím tabulek
 * (#185 D127, tasks/import-module-areas.md U3).
 */
class CreateInputRulesTest extends TestCase
{
    private const CONTRACTS = 'test_contracts';
    private const KINDS = 'test_kinds';
    private const PLACES = 'test_places';
    private const NOTES = 'test_notes';

    /** @return array<string, TableDefinition> */
    private static function tables(): array
    {
        $table = static fn (int $id, string $name, ?string $key, array $columns): TableDefinition => TableDefinition::fromArray([
            'tableId' => $id,
            'name' => $name,
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ['id' => 'code', 'name' => 'Code', 'type' => 'varchar', 'length' => 20],
                ...$columns,
            ],
        ] + ($key === null ? [] : ['exchangeKey' => $key]));
        $reference = static fn (string $id, string $to): array => ['id' => $id, 'name' => $id, 'type' => 'int', 'nullable' => true, 'reference' => $to];

        return [
            self::CONTRACTS => $table(1, self::CONTRACTS, 'code', [
                ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 80],
                ['id' => 'period', 'name' => 'Period', 'type' => 'enumString', 'length' => 10, 'cfgItem' => 'test.periods'],
                ['id' => 'level', 'name' => 'Level', 'type' => 'enumInt', 'cfgItem' => 'test.levels'],
                $reference('kind', self::KINDS),
                $reference('place', self::PLACES),
                $reference('note', self::NOTES),
                $reference('parent', self::CONTRACTS),
                ['id' => 'source_kind', 'name' => 'Source kind', 'type' => 'enumString', 'length' => 40, 'cfgItem' => 'core.system.sourceKinds', 'nullable' => true],
                ['id' => 'source_ref', 'name' => 'Source ref', 'type' => 'varchar', 'length' => 60, 'nullable' => true],
            ]),
            self::KINDS => $table(2, self::KINDS, 'code', []),
            self::PLACES => $table(3, self::PLACES, 'code', []),
            // Tabulka bez přirozeného klíče — odkaz na ni vstupem být nemůže.
            self::NOTES => $table(4, self::NOTES, null, []),
        ];
    }

    private static function plan(bool $tree = false): ConversionPlan
    {
        $area = static fn (string $id, string $table, array $extra = []): array => ['id' => $id, 'name' => $id, 'table' => $table] + $extra;

        return ConversionPlan::fromArray(['steps' => [
            ['id' => 'setup', 'order' => 10, 'areas' => [$area('kinds', self::KINDS), $area('places', self::PLACES)]],
            ['id' => 'contracts', 'order' => 20, 'requires' => ['setup'], 'areas' => [
                $area('contracts', self::CONTRACTS, ['references' => ['kinds']] + ($tree ? ['treeColumn' => 'parent'] : [])),
            ]],
        ]]);
    }

    /**
     * @param list<CreateInput> $inputs
     * @return list<string>
     */
    private static function violations(array $inputs, bool $canCreate = true, bool $tree = false, bool $inPlan = true): array
    {
        $plan = self::plan($tree);
        $map = new MapDefinition('contracts', 'Contracts', self::CONTRACTS, canCreate: $canCreate, createInputs: $inputs);
        return CreateInputRules::violations('testSystem', $map, $inPlan ? $plan->area('contracts') : null, self::tables(), $plan);
    }

    public function testEnumAndReferenceInputsPass(): void
    {
        $this->assertSame([], self::violations([]));
        $this->assertSame([], self::violations([
            new CreateInput('period', true),
            new CreateInput('level'),
            new CreateInput('kind', true),
        ]));
    }

    public function testInputsNeedAMapThatCreates(): void
    {
        $this->assertSame(
            ["Import connector 'testSystem': map 'contracts' has create inputs, but it cannot create (canCreate)"],
            self::violations([new CreateInput('period')], canCreate: false),
        );
    }

    public function testColumnMustExistOnce(): void
    {
        $this->assertSame(
            [
                "Import connector 'testSystem': map 'contracts': create input 'missing' is not a column of 'test_contracts'",
                "Import connector 'testSystem': map 'contracts': create input 'period' is defined twice",
            ],
            self::violations([new CreateInput('missing'), new CreateInput('period'), new CreateInput('period', true)]),
        );
    }

    public function testIdKeyAndLineageAreNotInputs(): void
    {
        foreach (['id', 'code', 'source_kind', 'source_ref'] as $column) {
            $this->assertSame(
                ["Import connector 'testSystem': map 'contracts': create input '{$column}' is the id, the natural key or the record lineage of 'test_contracts'"],
                self::violations([new CreateInput($column)]),
                $column,
            );
        }
    }

    public function testTreeColumnIsNotAnInput(): void
    {
        $this->assertSame(
            ["Import connector 'testSystem': map 'contracts': create input 'parent' is the tree column of the area 'contracts'"],
            self::violations([new CreateInput('parent')], tree: true),
        );
    }

    public function testOnlyEnumWithCfgItemOrReferenceToKeyedTable(): void
    {
        foreach (['name', 'note'] as $column) {
            $this->assertSame(
                ["Import connector 'testSystem': map 'contracts': create input '{$column}' must be an enum with a cfgItem or a reference to a table with an exchangeKey"],
                self::violations([new CreateInput($column)]),
                $column,
            );
        }
    }

    public function testReferenceMustLeadToAnAreaFromReferences(): void
    {
        $this->assertSame(
            ["Import connector 'testSystem': map 'contracts': create input 'place' references 'test_places', which is not the table of an area the area 'contracts' names in references"],
            self::violations([new CreateInput('place')]),
        );
        // Odkaz do vlastní tabulky mimo sloupec stromu oblast v references nemá.
        $this->assertCount(1, self::violations([new CreateInput('parent')]));
        // Mapa mimo plán: oblast není, odkaz nejde ověřit proti references.
        $this->assertSame([], self::violations([new CreateInput('place')], inPlan: false));
    }

    public function testConnectorMustNotDeliverInputColumns(): void
    {
        $map = new MapDefinition('contracts', 'Contracts', self::CONTRACTS, createInputs: [new CreateInput('period', true), new CreateInput('kind')]);
        $value = static fn (array $values): SourceValue => new SourceValue('C1', 'Contract 1', new SourceStats(), createValues: $values);

        $this->assertSame([], CreateInputRules::valueViolations($value(['code' => 'C1', 'name' => 'Contract 1']), $map));
        $this->assertSame(
            ["Source value 'C1': column 'kind' is a create input of the map — the connector must not deliver it"],
            CreateInputRules::valueViolations($value(['code' => 'C1', 'kind' => null]), $map),
        );
        // Hodnota bez údajů založení vstupy nést nemůže.
        $this->assertSame([], CreateInputRules::valueViolations(new SourceValue('C2', 'Contract 2', new SourceStats()), $map));
    }

    public function testDefinitionChecksItsInputs(): void
    {
        $this->assertSame('kind', (new MapDefinition('m', 'M', self::CONTRACTS, createInputs: [new CreateInput('kind', true)]))->createInput('kind')?->column);
        $this->assertNull((new MapDefinition('m', 'M', self::CONTRACTS))->createInput('kind'));

        $this->expectException(\InvalidArgumentException::class);
        new MapDefinition('m', 'M', self::CONTRACTS, createInputs: ['kind']);
    }

    public function testInputColumnHasAColumnName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CreateInput('not a column');
    }
}
