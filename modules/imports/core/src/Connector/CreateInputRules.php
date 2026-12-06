<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Pravidla vstupů založení (#185 D127) — čisté funkce.
 *
 * **Definice** ({@see violations()}, volá {@see MapDefinitionRules}):
 *
 * - vstupy má jen mapa, která smí zakládat (`canCreate`),
 * - sloupec je v cílové tabulce, v definici nejvýš jednou a není to `id`,
 *   přirozený klíč, sloupec původu záznamu ani sloupec stromu oblasti,
 * - sloupec je **enum** (`enumString` / `enumInt` s `cfgItem`), nebo
 *   **odkaz** (`reference` na tabulku s `exchangeKey`),
 * - tabulka odkazu je tabulkou oblasti, kterou oblast mapy jmenuje
 *   v `references` (D104) — jako u odkazů v hodnotách konektoru.
 *
 * **Hodnoty** ({@see valueViolations()}, volá obnova map): hodnoty
 * konektoru sloupec vstupu nenesou — hodnotu dává člověk.
 *
 * Porušení je chyba konektoru.
 */
final class CreateInputRules
{
    public const KIND_ENUM = 'enum';
    public const KIND_REFERENCE = 'reference';

    /**
     * @param PlanArea|null $area oblast mapy v plánu zdroje dat; `null` =
     *        plán ji nemá (pravidlo `references` se pak nekontroluje)
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(string $kind, MapDefinition $map, ?PlanArea $area, array $tables, ConversionPlan $plan): array
    {
        if ($map->createInputs === []) {
            return [];
        }
        $where = "Import connector '{$kind}': map '{$map->id}'";
        if (!$map->canCreate) {
            return ["{$where} has create inputs, but it cannot create (canCreate)"];
        }
        $table = $tables[$map->targetTable] ?? null;
        if ($table === null) {
            // Neznámou cílovou tabulku hlásí pravidla mapy.
            return [];
        }

        $violations = [];
        $seen = [];
        foreach ($map->createInputs as $input) {
            $column = $input->column;
            if (isset($seen[$column])) {
                $violations[] = "{$where}: create input '{$column}' is defined twice";
                continue;
            }
            $seen[$column] = true;
            $definition = self::column($table, $column);
            if ($definition === null) {
                $violations[] = "{$where}: create input '{$column}' is not a column of '{$map->targetTable}'";
                continue;
            }
            if ($column === 'id' || $column === $table->exchangeKey || in_array($column, [RecordLineage::KIND_COLUMN, RecordLineage::REF_COLUMN], true)) {
                $violations[] = "{$where}: create input '{$column}' is the id, the natural key or the record lineage of '{$map->targetTable}'";
                continue;
            }
            if ($area?->treeColumn === $column) {
                $violations[] = "{$where}: create input '{$column}' is the tree column of the area '{$area->id}'";
                continue;
            }
            $inputKind = self::kindOf($definition, $tables);
            if ($inputKind === null) {
                $violations[] = "{$where}: create input '{$column}' must be an enum with a cfgItem or a reference to a table with an exchangeKey";
                continue;
            }
            if ($inputKind === self::KIND_REFERENCE && $area !== null
                && !in_array($definition->reference, SourceReferenceRules::referencedTables($area, $plan), true)) {
                $violations[] = "{$where}: create input '{$column}' references '{$definition->reference}', which is not the table of an area the area '{$area->id}' names in references";
            }
        }
        return $violations;
    }

    /**
     * @return list<string> porušení hodnoty konektoru, prázdné = v pořádku
     */
    public static function valueViolations(SourceValue $value, MapDefinition $map): array
    {
        $violations = [];
        foreach ($map->createInputs as $input) {
            if (array_key_exists($input->column, $value->createValues ?? [])) {
                $violations[] = "Source value '{$value->key}': column '{$input->column}' is a create input of the map — the connector must not deliver it";
            }
        }
        return $violations;
    }

    /**
     * Druh vstupu podle sloupce cílové tabulky; `null` = sloupec vstupem být nemůže.
     *
     * @param array<string, TableDefinition> $tables
     */
    public static function kindOf(ColumnDefinition $column, array $tables): ?string
    {
        if (in_array($column->type, ['enumString', 'enumInt'], true)) {
            return $column->cfgItem !== null && $column->cfgItem !== '' ? self::KIND_ENUM : null;
        }
        $reference = $column->reference;
        if ($reference === null || $reference === '') {
            return null;
        }
        $key = ($tables[$reference] ?? null)?->exchangeKey;
        return $key !== null && $key !== '' ? self::KIND_REFERENCE : null;
    }

    public static function column(TableDefinition $table, string $id): ?ColumnDefinition
    {
        foreach ($table->columns as $column) {
            if ($column->id === $id) {
                return $column;
            }
        }
        return null;
    }
}
