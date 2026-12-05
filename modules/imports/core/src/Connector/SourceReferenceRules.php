<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Pravidla odkazů v hodnotě mapy proti plánu převodu a definicím tabulek
 * (#185 D104) — čistá funkce. Tvar odkazu hlídá už {@see SourceValue}
 * ({@see ValueReference}); tady je to, co bez plánu a tabulek říct nejde,
 * pro `createValues` (tabulka oblasti) i řádky `createChildren` (závislá
 * tabulka):
 *
 * - sloupec s odkazem má v definici tabulky `reference` a není to sloupec
 *   přirozeného klíče,
 * - tvar `ref`: tabulka, na kterou sloupec odkazuje, je tabulkou některé
 *   oblasti z `references` oblasti mapy,
 * - tvar `map`: mapa je mapou konektoru, její oblast je v `references`
 *   oblasti mapy a její cílová tabulka je tabulkou, na kterou sloupec
 *   odkazuje,
 * - odkaz v hodnotě mapy, která do plánu nepatří, je porušení,
 * - **oblast se stromem** (`treeColumn`, D123): ve sloupci stromu smí
 *   `createValues` odkazovat i do **vlastní** oblasti — tvarem `map` na
 *   její mapu a tvarem `ref` do její tabulky. V jiném sloupci a v závislých
 *   řádcích je odkaz do vlastní oblasti porušení jako jinde.
 *
 * **Sloupec, který tabulka ve zdroji dat nemá** (rozšíření modulu, který
 * není zapnutý), porušení není — hodnota i s odkazem se při čtení plánu
 * převodu vynechá.
 *
 * Porušení je chyba konektoru: obnova map ji hlásí jako `LogicException`.
 */
final class SourceReferenceRules
{
    /**
     * @param PlanArea|null $area oblast mapy; `null` = mapa do plánu nepatří
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @param array<string, MapDefinition> $maps mapy konektoru podle id
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(SourceValue $value, ?PlanArea $area, array $tables, array $maps, ConversionPlan $plan): array
    {
        $violations = [];
        $where = "Source value '{$value->key}'";
        array_push($violations, ...self::ofValues($value->createValues ?? [], $where, $area?->table, $area, $tables, $maps, $plan, $area?->treeColumn));
        foreach ($value->createChildren ?? [] as $table => $rows) {
            foreach ($rows as $row) {
                array_push($violations, ...self::ofValues(
                    $row['values'],
                    "{$where}: row '{$row['key']}' of '{$table}'",
                    (string) $table,
                    $area,
                    $tables,
                    $maps,
                    $plan,
                ));
            }
        }
        return $violations;
    }

    /**
     * @param array<array-key, mixed> $values sloupec → hodnota
     * @param string|null $tableId tabulka, které sloupce patří
     * @param array<string, TableDefinition> $tables
     * @param array<string, MapDefinition> $maps
     * @param string|null $treeColumn sloupec stromu oblasti — jen u hodnot
     *        položky (`createValues`); závislé řádky ho nemají
     * @return list<string>
     */
    private static function ofValues(
        array $values,
        string $where,
        ?string $tableId,
        ?PlanArea $area,
        array $tables,
        array $maps,
        ConversionPlan $plan,
        ?string $treeColumn = null,
    ): array {
        $violations = [];
        foreach ($values as $column => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $column = (string) $column;
            $reference = ValueReference::parse($raw);
            if ($reference === null) {
                continue;
            }
            if ($area === null) {
                $violations[] = "{$where}: column '{$column}' carries a reference, but the map has no area of the conversion plan";
                continue;
            }
            $table = $tableId === null ? null : ($tables[$tableId] ?? null);
            $definition = $table === null ? null : self::column($table, $column);
            if ($table === null || $definition === null) {
                // Tabulka nebo sloupec ve zdroji dat není — hodnota se vynechá.
                continue;
            }
            if ($table->exchangeKey === $column) {
                $violations[] = "{$where}: column '{$column}' is the natural key of '{$tableId}', so it must not be a reference";
                continue;
            }
            $target = $definition->reference;
            if ($target === null || $target === '') {
                $violations[] = "{$where}: column '{$column}' of '{$tableId}' references no table, so it must not carry a reference";
                continue;
            }
            // Sloupec stromu je jediný odkaz, který smí mířit do vlastní oblasti (D123).
            $tree = $treeColumn !== null && $column === $treeColumn;
            if ($reference->isMap()) {
                $map = $maps[(string) $reference->map] ?? null;
                if ($map === null) {
                    $violations[] = "{$where}: column '{$column}' refers to the map '{$reference->map}', which the connector does not have";
                } elseif (!in_array($map->areaId(), $area->references, true) && !($tree && $map->areaId() === $area->id)) {
                    $violations[] = "{$where}: column '{$column}' refers to the map '{$map->id}' of the area '{$map->areaId()}', which the area '{$area->id}' does not name in references";
                } elseif ($map->targetTable !== $target) {
                    $violations[] = "{$where}: column '{$column}' references '{$target}', but the map '{$map->id}' targets '{$map->targetTable}'";
                }
                continue;
            }
            if (!in_array($target, self::referencedTables($area, $plan), true) && !($tree && $target === $area->table)) {
                $violations[] = "{$where}: column '{$column}' references '{$target}', which is not the table of an area the area '{$area->id}' names in references";
            }
        }
        return $violations;
    }

    /** @return list<string> tabulky oblastí, na které oblast smí odkazovat */
    private static function referencedTables(PlanArea $area, ConversionPlan $plan): array
    {
        $tables = [];
        foreach ($area->references as $id) {
            $table = $plan->area($id)?->table;
            if ($table !== null) {
                $tables[] = $table;
            }
        }
        return $tables;
    }

    private static function column(TableDefinition $table, string $id): ?ColumnDefinition
    {
        foreach ($table->columns as $column) {
            if ($column->id === $id) {
                return $column;
            }
        }
        return null;
    }
}
