<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Settings\LayerCParameters;

/**
 * Pravidla plánu převodu (#185 D66, D67, task U1):
 *
 * - id kroků a oblastí jsou jedinečná — oblast je tím nejvýš v jednom kroku,
 * - `requires` míří jen na existující kroky a netvoří cyklus,
 * - cílová tabulka oblasti existuje, má přirozený klíč (`exchangeKey`)
 *   a umí nést původ záznamu (D70) — podle něj Převést páruje řádky,
 * - závislá tabulka (`children`, etapa 3b) je v oblasti nejvýš jednou,
 *   existuje, má Document třídu a původ záznamu a její `foreignKey` je
 *   sloupec s referencí na tabulku oblasti,
 * - `decisions` má známou hodnotu a nese ho nejvýš jedna oblast — první
 *   převáděný rok je jeden,
 * - oblast `settings` (D73) má aspoň jeden parametr, každý je klíč vrstvy C
 *   ({@see LayerCParameters}), jeho modul je mezi `requiresModules` oblasti
 *   a v plánu je nejvýš jednou; nemá tabulku, závislé tabulky ani
 *   `decisions` a není volitelná. Oblast `table` parametry nemá.
 *
 * Pravidla bez tabulek hlídá čtení plánu ({@see ConversionPlan::fromConfig()}),
 * všechna test nad cfgItemem a obnova map.
 */
final class ConversionPlanRules
{
    /**
     * Pravidla, která nepotřebují definice tabulek.
     *
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function structure(ConversionPlan $plan): array
    {
        $violations = [];
        $steps = [];
        $areas = [];
        $derived = null;
        $parameters = [];
        foreach ($plan->steps() as $step) {
            if (isset($steps[$step->id])) {
                $violations[] = "Conversion plan: step '{$step->id}' is defined twice";
            }
            $steps[$step->id] = $step;
            foreach ($step->areas as $area) {
                if (isset($areas[$area->id])) {
                    $violations[] = "Conversion plan: area '{$area->id}' is defined twice (steps '{$areas[$area->id]}' and '{$step->id}')";
                }
                $areas[$area->id] = $step->id;

                if ($area->isSettings()) {
                    array_push($violations, ...self::settingsViolations($area, $parameters));
                } elseif ($area->parameters !== []) {
                    $violations[] = "Conversion plan: area '{$area->id}' has parameters, but it is not a settings area";
                }

                $children = [];
                foreach ($area->children as $child) {
                    if (isset($children[$child->table])) {
                        $violations[] = "Conversion plan: area '{$area->id}' names the child table '{$child->table}' twice";
                    }
                    $children[$child->table] = true;
                    if ($child->table === $area->table) {
                        $violations[] = "Conversion plan: area '{$area->id}' names its own table '{$child->table}' as a child";
                    }
                }
                if ($area->decisions !== null) {
                    if (!in_array($area->decisions, PlanArea::DECISIONS, true)) {
                        $violations[] = "Conversion plan: area '{$area->id}' has unknown decisions '{$area->decisions}'";
                    }
                    if ($derived !== null) {
                        $violations[] = "Conversion plan: decisions are derived in two areas ('{$derived}' and '{$area->id}') — at most one may have them";
                    }
                    $derived ??= $area->id;
                }
            }
        }

        foreach ($plan->steps() as $step) {
            foreach ($step->requires as $required) {
                if (!isset($steps[$required])) {
                    $violations[] = "Conversion plan: step '{$step->id}' requires unknown step '{$required}'";
                }
            }
        }

        foreach (array_keys($steps) as $id) {
            if (self::reachesItself($id, $steps)) {
                $violations[] = "Conversion plan: step '{$id}' requires itself through a cycle";
            }
        }
        return $violations;
    }

    /**
     * Všechna pravidla včetně cílových tabulek.
     *
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @param list<string>|null $documentTables tabulky s registrovanou
     *        Document třídou; `null` = registrace nejsou po ruce a pravidlo
     *        se nehlídá (obnova map zná jen definice tabulek)
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(ConversionPlan $plan, array $tables, ?array $documentTables = null): array
    {
        $violations = self::structure($plan);
        foreach ($plan->areas() as $area) {
            if ($area->table === null) {
                // Oblast `settings` tabulku nemá — hlídá ji structure().
                continue;
            }
            $table = $tables[$area->table] ?? null;
            if ($table === null) {
                $violations[] = "Conversion plan: area '{$area->id}' targets unknown table '{$area->table}'";
            } elseif ($table->exchangeKey === null || $table->exchangeKey === '') {
                $violations[] = "Conversion plan: target table '{$area->table}' of area '{$area->id}' has no exchangeKey";
            } elseif (!RecordLineage::has($area->table, $table)) {
                $violations[] = "Conversion plan: target table '{$area->table}' of area '{$area->id}' has no record lineage (source_kind + source_ref)";
            }
            foreach ($area->children as $child) {
                array_push($violations, ...self::childViolations($area, $child, $tables, $documentTables));
            }
        }
        return $violations;
    }

    /**
     * @param array<string, string> $parameters klíč → oblast, která ho už má (doplňuje se)
     * @return list<string>
     */
    private static function settingsViolations(PlanArea $area, array &$parameters): array
    {
        $violations = [];
        if ($area->parameters === []) {
            $violations[] = "Conversion plan: settings area '{$area->id}' has no parameters";
        }
        foreach ($area->parameters as $key) {
            $spec = LayerCParameters::SPECS[$key] ?? null;
            if ($spec === null) {
                $violations[] = "Conversion plan: parameter '{$key}' of the area '{$area->id}' is not a layer C parameter";
            } elseif (!in_array($spec['module'], $area->requiresModules, true)) {
                $violations[] = "Conversion plan: parameter '{$key}' of the area '{$area->id}' belongs to the module '{$spec['module']}', which the area does not require";
            }
            if (isset($parameters[$key])) {
                $violations[] = $parameters[$key] === $area->id
                    ? "Conversion plan: area '{$area->id}' names the parameter '{$key}' twice"
                    : "Conversion plan: parameter '{$key}' is in two areas ('{$parameters[$key]}' and '{$area->id}')";
            }
            $parameters[$key] = $area->id;
        }
        if ($area->table !== null) {
            $violations[] = "Conversion plan: settings area '{$area->id}' must not have a table";
        }
        if ($area->children !== []) {
            $violations[] = "Conversion plan: settings area '{$area->id}' must not have children";
        }
        if ($area->decisions !== null) {
            $violations[] = "Conversion plan: settings area '{$area->id}' must not have decisions";
        }
        if ($area->optional) {
            $violations[] = "Conversion plan: settings area '{$area->id}' must not be optional";
        }
        return $violations;
    }

    /**
     * @param array<string, TableDefinition> $tables
     * @param list<string>|null $documentTables
     * @return list<string>
     */
    private static function childViolations(PlanArea $area, PlanChild $child, array $tables, ?array $documentTables): array
    {
        $table = $tables[$child->table] ?? null;
        if ($table === null) {
            return ["Conversion plan: area '{$area->id}' names unknown child table '{$child->table}'"];
        }
        $violations = [];
        if (!RecordLineage::has($child->table, $table)) {
            $violations[] = "Conversion plan: child table '{$child->table}' of area '{$area->id}' has no record lineage (source_kind + source_ref)";
        }
        if ($documentTables !== null && !in_array($child->table, $documentTables, true)) {
            $violations[] = "Conversion plan: child table '{$child->table}' of area '{$area->id}' has no Document class";
        }
        $reference = null;
        $found = false;
        foreach ($table->columns as $column) {
            if ($column->id === $child->foreignKey) {
                $found = true;
                $reference = $column->reference;
            }
        }
        if (!$found) {
            $violations[] = "Conversion plan: child table '{$child->table}' of area '{$area->id}' has no column '{$child->foreignKey}'";
        } elseif ($reference !== $area->table) {
            $violations[] = "Conversion plan: column '{$child->foreignKey}' of child table '{$child->table}' does not reference '{$area->table}', the table of area '{$area->id}'";
        }
        return $violations;
    }

    /** @param array<string, PlanStep> $steps */
    private static function reachesItself(string $start, array $steps): bool
    {
        $seen = [];
        $queue = $steps[$start]->requires;
        while ($queue !== []) {
            $id = array_shift($queue);
            if ($id === $start) {
                return true;
            }
            if (isset($seen[$id]) || !isset($steps[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($steps[$id]->requires as $required) {
                $queue[] = $required;
            }
        }
        return false;
    }
}
