<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Maps;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Connector\CreateInput;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Maps\CreateInputs;
use Shipard\Module\Imports\Core\Maps\InputsMissing;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Vstupy založení položky mapy (#185 D127, tasks/import-module-areas.md U3):
 * uložený tvar, pole formuláře, chybějící a neplatné hodnoty, převod na
 * hodnoty založení.
 */
class CreateInputsTest extends TestCase
{
    private const CONTRACTS = 'test_contracts';
    private const KINDS = 'test_kinds';

    /** @return array<string, TableDefinition> */
    private static function tables(): array
    {
        $table = static fn (int $id, string $name, array $columns): TableDefinition => TableDefinition::fromArray([
            'tableId' => $id,
            'name' => $name,
            'exchangeKey' => 'code',
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ['id' => 'code', 'name' => 'Code', 'type' => 'varchar', 'length' => 20],
                ...$columns,
            ],
        ]);

        return [
            self::CONTRACTS => $table(1, self::CONTRACTS, [
                ['id' => 'period', 'name' => 'Period', 'type' => 'enumString', 'length' => 10, 'cfgItem' => 'test.periods'],
                ['id' => 'level', 'name' => 'Level', 'type' => 'enumInt', 'cfgItem' => 'test.levels'],
                ['id' => 'kind', 'name' => 'Kind', 'type' => 'int', 'nullable' => true, 'reference' => self::KINDS],
                ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 80],
            ]),
            self::KINDS => $table(2, self::KINDS, []),
        ];
    }

    private static function definition(): MapDefinition
    {
        return new MapDefinition('contracts', 'Contracts', self::CONTRACTS, createInputs: [
            new CreateInput('period', true),
            new CreateInput('level'),
            new CreateInput('kind', true),
        ]);
    }

    public function testStoredInputsFromJsonOrArray(): void
    {
        $this->assertSame([], CreateInputs::stored([]));
        $this->assertSame([], CreateInputs::stored(['create_inputs' => null]));
        $this->assertSame([], CreateInputs::stored(['create_inputs' => 'not json']));
        $this->assertSame(
            ['kind' => '@K1', 'period' => 'month'],
            CreateInputs::stored(['create_inputs' => '{"period":"month","kind":"@K1","level":"","note":null}']),
        );
        // Čísla jsou řetězce, pořadí podle sloupce.
        $this->assertSame(['level' => '2', 'period' => 'year'], CreateInputs::stored(['create_inputs' => ['period' => ' year ', 'level' => 2]]));
    }

    public function testSubmittedFieldsOfTheForm(): void
    {
        $this->assertSame('_input_period', CreateInputs::field('period'));
        // Formulář pole neposlal — vstupy se neřeší.
        $this->assertNull(CreateInputs::submitted(['action' => 'create', 'target_ref' => null]));
        $this->assertSame(
            ['period' => 'month', 'kind' => null, 'level' => '2'],
            CreateInputs::submitted(['action' => 'create', '_input_period' => ' month ', '_input_kind' => '', '_input_level' => 2]),
        );
        $this->assertSame(['period' => null], CreateInputs::submitted(['_input_period' => ['x']]));
    }

    public function testSubmittedValuesOverrideStoredOnes(): void
    {
        $stored = ['kind' => '@K1', 'period' => 'month'];
        $this->assertSame($stored, CreateInputs::merged($stored, null));
        // Prázdné pole vstup maže, neposlané pole ho nechává.
        $this->assertSame(['period' => 'year'], CreateInputs::merged($stored, ['period' => 'year', 'kind' => null]));
        $this->assertSame(['kind' => '@K1', 'level' => '1', 'period' => 'month'], CreateInputs::merged($stored, ['level' => '1']));
    }

    public function testMissingRequiredInputs(): void
    {
        $this->assertSame(['period', 'kind'], CreateInputs::missing(self::definition(), []));
        $this->assertSame(['kind'], CreateInputs::missing(self::definition(), ['period' => 'month', 'level' => '1']));
        $this->assertSame([], CreateInputs::missing(self::definition(), ['period' => 'month', 'kind' => '@K1']));
        $this->assertSame([], CreateInputs::missing(new MapDefinition('m', 'M', self::CONTRACTS), []));
    }

    public function testProblemsOfValues(): void
    {
        $targets = new TargetTables($this->createStub(DataSourceConnection::class), self::tables());
        $config = ConfigRuntimeFactory::fromItems([
            'test.periods' => ['month' => ['name' => 'Month'], 'year' => ['name' => 'Year']],
            'test.levels' => [1 => ['name' => 'One'], 2 => ['name' => 'Two']],
        ]);
        $problems = static fn (array $inputs): array => CreateInputs::problems(self::definition(), $inputs, $targets, $config);

        $this->assertSame(['period' => CreateInputs::REQUIRED, 'kind' => CreateInputs::REQUIRED], $problems([]));
        $this->assertSame(
            ['kind' => CreateInputs::REQUIRED, 'period' => CreateInputs::INVALID, 'level' => CreateInputs::INVALID],
            $problems(['period' => 'decade', 'level' => '7']),
        );
        // Sloupec, který mapa mezi vstupy nemá — i když ho tabulka má.
        $this->assertSame(
            ['kind' => CreateInputs::REQUIRED, 'name' => CreateInputs::UNKNOWN],
            $problems(['period' => 'month', 'level' => '2', 'name' => 'Contract']),
        );
        // Odkaz jen přirozeným klíčem — id ani jmenované hledání vstup není.
        $this->assertSame(['kind' => 'reference_invalid'], $problems(['period' => 'year', 'kind' => '12']));
        // Bez konfigurace není nabídka — hodnota výčtu ověřit nejde.
        $this->assertSame(
            ['kind' => CreateInputs::REQUIRED, 'period' => CreateInputs::INVALID],
            CreateInputs::problems(self::definition(), ['period' => 'month'], $targets, null),
        );
    }

    public function testValuesForTheTargetRow(): void
    {
        // Nevyplněný vstup nullable sloupce je `null` (záměrně prázdné), jiný se vynechá.
        $this->assertSame(['kind' => null], CreateInputs::values(self::definition(), self::tables(), []));
        $this->assertSame(
            ['period' => 'month', 'level' => 2, 'kind' => ['ref' => '@K1']],
            // `name` vstup není — do hodnot založení nejde.
            CreateInputs::values(self::definition(), self::tables(), ['kind' => '@K1', 'level' => '2', 'name' => 'x', 'period' => 'month']),
        );
        // Tabulka, kterou zdroj dat nemá: žádné hodnoty.
        $this->assertSame([], CreateInputs::values(self::definition(), [], ['period' => 'month']));
    }

    public function testMissingInputsAreARefusalWithColumns(): void
    {
        $refusal = new InputsMissing('Fill in Period.', ['period']);
        $this->assertSame(['Fill in Period.', ['period']], [$refusal->getMessage(), $refusal->columns]);
    }
}
