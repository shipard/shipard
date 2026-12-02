<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;

/**
 * Pravidla plánu převodu (#185 D66, D67, task U1):
 *
 * - id kroků a oblastí jsou jedinečná — oblast je tím nejvýš v jednom kroku,
 * - `requires` míří jen na existující kroky a netvoří cyklus,
 * - cílová tabulka oblasti existuje, má přirozený klíč (`exchangeKey`)
 *   a umí nést původ záznamu (D70) — podle něj Převést páruje řádky.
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
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(ConversionPlan $plan, array $tables): array
    {
        $violations = self::structure($plan);
        foreach ($plan->areas() as $area) {
            $table = $tables[$area->table] ?? null;
            if ($table === null) {
                $violations[] = "Conversion plan: area '{$area->id}' targets unknown table '{$area->table}'";
            } elseif ($table->exchangeKey === null || $table->exchangeKey === '') {
                $violations[] = "Conversion plan: target table '{$area->table}' of area '{$area->id}' has no exchangeKey";
            } elseif (!RecordLineage::has($area->table, $table)) {
                $violations[] = "Conversion plan: target table '{$area->table}' of area '{$area->id}' has no record lineage (source_kind + source_ref)";
            }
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
