<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\PlanChild;
use Shipard\Module\Imports\Core\Connector\SourceChildrenRules;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;

/**
 * Závislé záznamy hodnoty proti plánu převodu (#185 etapa 3b,
 * tasks/import-area-children.md U2).
 */
class SourceChildrenRulesTest extends TestCase
{
    private const MODULES = __DIR__ . '/../../../../../../modules';
    private const YEARS = 'economy_codebooks_fiscal_years';
    private const MONTHS = 'economy_codebooks_fiscal_months';

    /** @return array<string, TableDefinition> */
    private static function tables(): array
    {
        $tables = [];
        foreach ([self::YEARS, self::MONTHS] as $table) {
            $tables[$table] = TableDefinition::fromArray(
                JsoncParser::parseFile(self::MODULES . "/economy/codebooks/tables/{$table}.jsonc"),
            );
        }
        return $tables;
    }

    private static function area(): PlanArea
    {
        return new PlanArea('fiscalYears', 'Fiscal years', self::YEARS, 'setup', children: [new PlanChild(self::MONTHS, 'fiscal_year')]);
    }

    /** @param array<string, list<array{key: string, values: array<string, mixed>}>>|null $children */
    private static function value(?array $children): SourceValue
    {
        return new SourceValue('2023', 'Rok 2023', new SourceStats(), createValues: ['name' => '2023'], createChildren: $children);
    }

    /** @return array{key: string, values: array<string, mixed>} */
    private static function month(string $key, array $extra = []): array
    {
        return ['key' => $key, 'values' => ['period_type' => 0, 'date_begin' => '2023-01-01', 'date_end' => '2023-01-31'] + $extra];
    }

    public function testRowsOfADeclaredChildTablePass(): void
    {
        $tables = self::tables();

        $this->assertSame([], SourceChildrenRules::violations(self::value([self::MONTHS => [self::month('m-1'), self::month('m-2')]]), self::area(), $tables));
        $this->assertSame([], SourceChildrenRules::violations(self::value(null), self::area(), $tables));
        $this->assertSame([], SourceChildrenRules::violations(self::value([]), null, $tables));
        // Tabulka z plánu, kterou konektor vynechá = žádné závislé záznamy.
        $this->assertSame([], SourceChildrenRules::violations(self::value([self::MONTHS => []]), self::area(), $tables));
    }

    public function testForeignTableAndMapOutsideThePlanAreViolations(): void
    {
        $tables = self::tables();

        $this->assertSame(
            ["Source value '2023': table 'economy_codebooks_cost_centers' is not a child of the area 'fiscalYears'"],
            SourceChildrenRules::violations(self::value(['economy_codebooks_cost_centers' => [self::month('m-1')]]), self::area(), $tables),
        );
        $this->assertSame(
            ["Source value '2023': createChildren without an area of the conversion plan"],
            SourceChildrenRules::violations(self::value([self::MONTHS => [self::month('m-1')]]), null, $tables),
        );
    }

    public function testRowsMustNotCarryColumnsTheConverterFills(): void
    {
        $value = self::value([self::MONTHS => [
            self::month('m-1', ['id' => 7]),
            self::month('m-2', ['fiscal_year' => 3]),
            self::month('m-3', ['source_kind' => 'import.x', 'source_ref' => 'm-3']),
            self::month('m-4', ['no_such_column' => 1]),
            self::month('m-1'),
        ]]);

        $this->assertSame([
            "Source value '2023': row 'm-1' of '" . self::MONTHS . "' must not carry the column 'id'",
            "Source value '2023': row 'm-2' of '" . self::MONTHS . "' must not carry the column 'fiscal_year'",
            "Source value '2023': row 'm-3' of '" . self::MONTHS . "' must not carry the column 'source_kind'",
            "Source value '2023': row 'm-3' of '" . self::MONTHS . "' must not carry the column 'source_ref'",
            "Source value '2023': row 'm-4' of '" . self::MONTHS . "' carries an unknown column 'no_such_column'",
            "Source value '2023': key 'm-1' of '" . self::MONTHS . "' is not unique",
        ], SourceChildrenRules::violations($value, self::area(), self::tables()));
    }
}
