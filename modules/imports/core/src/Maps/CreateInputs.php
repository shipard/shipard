<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Connector\CreateInputRules;
use Shipard\Module\Imports\Core\Connector\MapDefinition;

/**
 * Vstupy založení položky mapy (#185 D127) — **jediné místo**, které ví,
 * jak se ukládají, kontrolují a jak z nich vznikají hodnoty založení.
 *
 * Uložené jsou ve sloupci `create_inputs` položky jako objekt sloupec →
 * hodnota: enum klíčem z cfgItem sloupce, odkaz řetězcem `"@klíč"` (stejná
 * gramatika jako `target_ref`). Sloupec je rozhodnutí člověka — obnova map
 * ho nemění.
 *
 * Formulář položky je posílá jako virtuální pole `_input_<sloupec>`
 * ({@see field()}).
 */
final class CreateInputs
{
    public const COLUMN = 'create_inputs';
    public const FIELD_PREFIX = '_input_';

    public const REQUIRED = 'input_required';
    public const INVALID = 'input_invalid';
    public const UNKNOWN = 'input_unknown';

    /** Pole formuláře položky pro vstup sloupce. */
    public static function field(string $column): string
    {
        return self::FIELD_PREFIX . $column;
    }

    /**
     * Uložené vstupy položky — jen vyplněné.
     *
     * @param array<string, mixed> $entry řádek položky (sloupec jako JSON i jako pole)
     * @return array<string, string> sloupec → hodnota
     */
    public static function stored(array $entry): array
    {
        $inputs = $entry[self::COLUMN] ?? null;
        $inputs = is_string($inputs) ? json_decode($inputs, true) : $inputs;
        return self::normalize(is_array($inputs) ? $inputs : []);
    }

    /**
     * Vstupy, které nesou data formuláře (`_input_<sloupec>`) — i prázdné:
     * prázdná hodnota vstup maže. `null` = data žádný vstup nenesou.
     *
     * @param array<string, mixed> $data
     * @return array<string, string|null>|null
     */
    public static function submitted(array $data): ?array
    {
        $inputs = null;
        foreach ($data as $key => $value) {
            $key = (string) $key;
            if (!str_starts_with($key, self::FIELD_PREFIX)) {
                continue;
            }
            $value = is_scalar($value) ? trim((string) $value) : '';
            $inputs[substr($key, strlen(self::FIELD_PREFIX))] = $value === '' ? null : $value;
        }
        return $inputs;
    }

    /**
     * Uložené vstupy s tím, co přišlo z formuláře.
     *
     * @param array<string, string> $stored
     * @param array<string, string|null>|null $submitted
     * @return array<string, string>
     */
    public static function merged(array $stored, ?array $submitted): array
    {
        return self::normalize(($submitted ?? []) + $stored);
    }

    /**
     * @param array<array-key, mixed> $inputs
     * @return array<string, string> jen vyplněné skalární hodnoty
     */
    public static function normalize(array $inputs): array
    {
        $normalized = [];
        foreach ($inputs as $column => $value) {
            $value = is_scalar($value) && !is_bool($value) ? trim((string) $value) : '';
            if ($value !== '') {
                $normalized[(string) $column] = $value;
            }
        }
        ksort($normalized);
        return $normalized;
    }

    /**
     * Povinné vstupy mapy, které položka nemá.
     *
     * @param array<string, string> $inputs
     * @return list<string> sloupce
     */
    public static function missing(MapDefinition $definition, array $inputs): array
    {
        $missing = [];
        foreach ($definition->createInputs as $input) {
            if ($input->required && !isset($inputs[$input->column])) {
                $missing[] = $input->column;
            }
        }
        return $missing;
    }

    /**
     * Co na vstupech položky nesedí: chybějící povinný vstup
     * ({@see REQUIRED}), hodnota enumu mimo cfgItem ({@see INVALID}), vstup,
     * který mapa nemá ({@see UNKNOWN}), a u odkazu kód z
     * {@see TargetTables::refProblem()} (záznam neexistuje, není jednoznačný,
     * špatný zápis).
     *
     * @param array<string, string> $inputs
     * @return array<string, string> sloupec → kód; prázdné = v pořádku
     */
    public static function problems(MapDefinition $definition, array $inputs, TargetTables $targets, ?ConfigRuntime $config): array
    {
        $tables = $targets->tables();
        $table = $tables[$definition->targetTable] ?? null;
        $problems = [];
        foreach (self::missing($definition, $inputs) as $column) {
            $problems[$column] = self::REQUIRED;
        }
        foreach ($inputs as $column => $value) {
            $kind = self::kindOf($definition, $table, $tables, $column);
            if ($kind === null) {
                $problems[$column] = self::UNKNOWN;
            } elseif ($kind === CreateInputRules::KIND_ENUM) {
                if (!array_key_exists($value, self::enumOptions($table, $column, $config))) {
                    $problems[$column] = self::INVALID;
                }
            } else {
                $problem = $targets->refProblem((string) CreateInputRules::column($table, $column)?->reference, $value);
                if ($problem !== null) {
                    $problems[$column] = $problem;
                }
            }
        }
        return $problems;
    }

    /**
     * Hodnoty založení ze vstupů — tvar, v jakém hodnoty dává konektor:
     * enum skalárem (u `enumInt` číslem), odkaz jako `{"ref": "@klíč"}`.
     * Vstup, který mapa nemá, se vynechá.
     *
     * **Nevyplněný vstup** nullable sloupce je `null` — prázdné pole je
     * záměr člověka, takže vymazaný nepovinný vstup hodnotu v cíli smaže.
     * U sloupce, který `null` nést nemůže, se nevyplněný vstup vynechá
     * (platí výchozí hodnota sloupce, řádek v cíli zůstává, jak je).
     *
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @param array<string, string> $inputs
     * @return array<string, mixed> sloupec → hodnota
     */
    public static function values(MapDefinition $definition, array $tables, array $inputs): array
    {
        $table = $tables[$definition->targetTable] ?? null;
        $values = [];
        foreach ($definition->createInputs as $input) {
            $column = $input->column;
            $kind = self::kindOf($definition, $table, $tables, $column);
            if ($kind === null) {
                continue;
            }
            $definitionOfColumn = CreateInputRules::column($table, $column);
            $value = $inputs[$column] ?? null;
            if ($value === null) {
                if ($definitionOfColumn?->nullable === true) {
                    $values[$column] = null;
                }
            } elseif ($kind === CreateInputRules::KIND_REFERENCE) {
                $values[$column] = ['ref' => $value];
            } else {
                $values[$column] = $definitionOfColumn?->type === 'enumInt' && ctype_digit(ltrim($value, '-'))
                    ? (int) $value
                    : $value;
            }
        }
        return $values;
    }

    /**
     * Volby enumu vstupu — klíče cfgItem sloupce.
     *
     * @return array<string, mixed> klíč → položka cfgItem; bez konfigurace prázdné
     */
    public static function enumOptions(?TableDefinition $table, string $column, ?ConfigRuntime $config): array
    {
        $cfgItem = $table === null ? null : CreateInputRules::column($table, $column)?->cfgItem;
        $options = $cfgItem === null ? null : $config?->cfgItem($cfgItem);
        return is_array($options) ? $options : [];
    }

    /**
     * Druh vstupu ({@see CreateInputRules::KIND_ENUM} / `KIND_REFERENCE`);
     * `null` = mapa vstup nemá nebo ho tabulka neumí.
     *
     * @param array<string, TableDefinition> $tables
     */
    public static function kindOf(MapDefinition $definition, ?TableDefinition $table, array $tables, string $column): ?string
    {
        if ($table === null || $definition->createInput($column) === null) {
            return null;
        }
        $columnDefinition = CreateInputRules::column($table, $column);
        return $columnDefinition === null ? null : CreateInputRules::kindOf($columnDefinition, $tables);
    }
}
