<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Maps;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Maps\TargetTables;

/**
 * Tvar podmínky „cíl neexistuje“ (#195 D151, U1): poddotaz do cílové
 * tabulky s kolací sloupce klíče jen tam, kde ji definice přetěžuje,
 * a koš jen u tabulky se stavy. Shodu s `refProblem()` nad daty dokazuje
 * integrační `TargetTablesTest`.
 */
final class TargetTablesConditionTest extends TestCase
{
    /** @param list<array<string, mixed>> $extra */
    private static function table(string $name, ?string $key, array $keyColumn = [], bool $docStates = true): TableDefinition
    {
        $columns = [['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true]];
        if ($key !== null) {
            $columns[] = ['id' => $key, 'name' => 'Code', 'type' => 'varchar', 'length' => 20] + $keyColumn;
        }
        if ($docStates) {
            $columns[] = ['id' => 'docState', 'name' => 'State', 'type' => 'tinyint', 'default' => 10];
            $columns[] = ['id' => 'docStateMain', 'name' => 'Main', 'type' => 'tinyint', 'default' => 1];
        }
        return TableDefinition::fromArray([
            'tableId' => 1,
            'name' => $name,
            'exchangeKey' => $key,
            'columns' => $columns,
        ] + ($docStates ? ['docStates' => ['stateColumn' => 'docState', 'mainColumn' => 'docStateMain', 'cfgItem' => 'x.states']] : []));
    }

    private function targets(TableDefinition ...$tables): TargetTables
    {
        $byName = [];
        foreach ($tables as $table) {
            $byName[$table->name] = $table;
        }
        return new TargetTables($this->createMock(DataSourceConnection::class), $byName);
    }

    public function testConditionLooksTheKeyUpInTheTargetTableOutsideTheTrash(): void
    {
        [$sql, $args] = $this->targets(self::table('centers', 'code'))->targetMissingCondition('centers', 'e');
        $this->assertSame(
            '(e.[state] = %s AND e.[action] = %s AND (e.[target_ref] IS NULL OR e.[target_ref] NOT LIKE %s'
            . ' OR (SELECT COUNT(*) FROM %n t WHERE t.[code] = (SUBSTRING(e.[target_ref], 2)) AND t.[docState] <> 90) <> 1))',
            $sql,
        );
        $this->assertSame(['approved', 'map', '@_%', 'centers'], $args);
    }

    public function testCollationIsAddedOnlyWhereTheKeyColumnOverridesIt(): void
    {
        [$sql] = $this->targets(self::table('kinds', 'code', ['collation' => 'utf8mb4_bin'], docStates: false))->targetMissingCondition('kinds', 'x');
        $this->assertStringContainsString('t.[code] = (SUBSTRING(x.[target_ref], 2) COLLATE utf8mb4_bin)', $sql);
        // Tabulka bez stavů nemá koš.
        $this->assertStringNotContainsString('<> 90', $sql);
        $this->assertStringStartsWith('(x.[state] = %s AND x.[action] = %s', $sql);
    }

    public function testTableWithoutDefinitionOrKeyHasNothingToEvaluate(): void
    {
        $targets = $this->targets(self::table('plain', null));
        $this->assertSame(['1 = 0', []], $targets->targetMissingCondition('plain', 'e'));
        $this->assertSame(['1 = 0', []], $targets->targetMissingCondition('unknown', 'e'));
    }
}
