<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Pravidla závislých záznamů hodnoty mapy proti plánu převodu (#185 etapa
 * 3b, task U2) — čistá funkce. Tvar pole hlídá už {@see SourceValue};
 * tady je to, co bez plánu a definic tabulek říct nejde:
 *
 * - tabulka je mezi `children` oblasti,
 * - hodnoty nenesou `id`, sloupec odkazu na nadřazený záznam ani sloupce
 *   původu — ty doplňuje Převést,
 * - sloupec hodnot v závislé tabulce existuje,
 * - klíč řádku je v tabulce u hodnoty jedinečný (jedinečnost přes celou
 *   mapu hlídá obnova map, která hodnoty vidí všechny).
 *
 * Porušení je chyba konektoru: obnova map ji hlásí jako `LogicException`.
 */
final class SourceChildrenRules
{
    /**
     * @param PlanArea|null $area oblast mapy; `null` = mapa do plánu nepatří
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(SourceValue $value, ?PlanArea $area, array $tables): array
    {
        if ($value->createChildren === null || $value->createChildren === []) {
            return [];
        }
        if ($area === null) {
            return ["Source value '{$value->key}': createChildren without an area of the conversion plan"];
        }

        $violations = [];
        foreach ($value->createChildren as $table => $rows) {
            $child = $area->child($table);
            if ($child === null) {
                $violations[] = "Source value '{$value->key}': table '{$table}' is not a child of the area '{$area->id}'";
                continue;
            }
            $columns = [];
            foreach (($tables[$table] ?? null)?->columns ?? [] as $column) {
                $columns[$column->id] = true;
            }
            $forbidden = ['id', $child->foreignKey, RecordLineage::KIND_COLUMN, RecordLineage::REF_COLUMN];
            $keys = [];
            foreach ($rows as $row) {
                $key = $row['key'];
                if (isset($keys[$key])) {
                    $violations[] = "Source value '{$value->key}': key '{$key}' of '{$table}' is not unique";
                }
                $keys[$key] = true;
                foreach (array_keys($row['values']) as $column) {
                    $column = (string) $column;
                    if (in_array($column, $forbidden, true)) {
                        $violations[] = "Source value '{$value->key}': row '{$key}' of '{$table}' must not carry the column '{$column}'";
                    } elseif ($columns !== [] && !isset($columns[$column])) {
                        $violations[] = "Source value '{$value->key}': row '{$key}' of '{$table}' carries an unknown column '{$column}'";
                    }
                }
            }
        }
        return $violations;
    }
}
