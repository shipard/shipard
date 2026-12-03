<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Settings\LayerCParameters;
use Shipard\Core\Settings\LayerCParameterWriter;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;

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
 *   `decisions` a není volitelná. Oblast `table` parametry nemá,
 * - výchozí data Shipardu (D84, D85): plnič v `standard` i `ensure` existuje
 *   ({@see StandardFills}), jeho modul je mezi `requiresModules` oblasti
 *   a oblast ho jmenuje nejvýš jednou; oblast `settings` plniče nemá,
 * - `fromSource: false` — oblast, kterou zdroj převodu neplní: jen oblast
 *   s tabulkou, bez závislých tabulek a bez `decisions` (obojí stojí na
 *   mapě). Její tabulka nemusí mít přirozený klíč ani původ záznamu,
 * - `modeParameters`: způsob je oblasti dostupný (`source` ne
 *   u `fromSource: false`, `standard` jen s plničem, `skip` jen u volitelné),
 *   klíč je parametr vrstvy C, jeho modul je mezi `requiresModules`, hodnota
 *   projde validací Nastavení a klíč nepatří oblasti `settings` ani jiné
 *   oblasti — o parametru rozhoduje jedno místo plánu.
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
        $modeParameters = [];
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
                array_push($violations, ...self::standardViolations($area));
                foreach ($area->modeParameters as $mode => $values) {
                    array_push($violations, ...self::modeParameterViolations($area, (string) $mode, $values, $modeParameters));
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

        foreach ($modeParameters as $key => $areaId) {
            if (isset($parameters[$key])) {
                $violations[] = "Conversion plan: parameter '{$key}' is set by the mode of the area '{$areaId}' and belongs to the settings area '{$parameters[$key]}' — one place decides a parameter";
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
            } elseif (!$area->fromSource) {
                // Oblast bez mapy: Převést v ní nic nepáruje, klíč ani původ nepotřebuje.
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
     * Plniče výchozích dat a oblast bez zdroje (D84, D85).
     *
     * @return list<string>
     */
    private static function standardViolations(PlanArea $area): array
    {
        $violations = [];
        $fills = array_merge($area->standard !== null ? [$area->standard] : [], $area->ensure);
        if ($area->isSettings()) {
            if ($fills !== []) {
                $violations[] = "Conversion plan: settings area '{$area->id}' must not have standard fills";
            }
            if (!$area->fromSource) {
                $violations[] = "Conversion plan: settings area '{$area->id}' must not have fromSource: false";
            }
            if ($area->modeParameters !== []) {
                $violations[] = "Conversion plan: settings area '{$area->id}' must not have modeParameters";
            }
            return $violations;
        }

        $seen = [];
        foreach ($fills as $id) {
            if (isset($seen[$id])) {
                $violations[] = "Conversion plan: area '{$area->id}' names the standard fill '{$id}' twice";
                continue;
            }
            $seen[$id] = true;
            $module = StandardFills::MODULES[$id] ?? null;
            if (!in_array($id, StandardFills::IDS, true) || $module === null) {
                $violations[] = "Conversion plan: area '{$area->id}' names unknown standard fill '{$id}'";
            } elseif (!in_array($module, $area->requiresModules, true)) {
                $violations[] = "Conversion plan: standard fill '{$id}' of the area '{$area->id}' needs the module '{$module}', which the area does not require";
            }
        }
        if (!$area->fromSource) {
            if ($area->children !== []) {
                $violations[] = "Conversion plan: area '{$area->id}' is not filled from the source, so it must not have children";
            }
            if ($area->decisions !== null) {
                $violations[] = "Conversion plan: area '{$area->id}' is not filled from the source, so it must not have decisions";
            }
        }
        return $violations;
    }

    /**
     * @param array<string, string|int|bool> $values klíč → hodnota
     * @param array<string, string> $owners klíč → oblast, která ho způsobem nastavuje (doplňuje se)
     * @return list<string>
     */
    private static function modeParameterViolations(PlanArea $area, string $mode, array $values, array &$owners): array
    {
        if ($area->isSettings()) {
            // Hlásí standardViolations().
            return [];
        }
        $violations = [];
        $allowed = match (AreaMode::tryFrom($mode)) {
            AreaMode::Source => $area->fromSource,
            AreaMode::Manual => true,
            AreaMode::Skip => $area->optional,
            AreaMode::Standard => $area->standard !== null,
            // „Nerozhodnuto“ není způsob, ve kterém by Převést něco nastavoval.
            AreaMode::Undecided, null => null,
        };
        if ($allowed === null) {
            $violations[] = "Conversion plan: area '{$area->id}' has modeParameters for the unknown mode '{$mode}'";
        } elseif (!$allowed) {
            $violations[] = "Conversion plan: area '{$area->id}' has modeParameters for the mode '{$mode}', which it cannot have";
        }
        foreach ($values as $key => $value) {
            $spec = LayerCParameters::SPECS[$key] ?? null;
            if ($spec === null) {
                $violations[] = "Conversion plan: mode parameter '{$key}' of the area '{$area->id}' is not a layer C parameter";
                continue;
            }
            if (!in_array($spec['module'], $area->requiresModules, true)) {
                $violations[] = "Conversion plan: mode parameter '{$key}' of the area '{$area->id}' belongs to the module '{$spec['module']}', which the area does not require";
            }
            try {
                LayerCParameterWriter::normalize($key, $value);
            } catch (\InvalidArgumentException $e) {
                $violations[] = "Conversion plan: mode parameter '{$key}' of the area '{$area->id}' (mode '{$mode}') has an invalid value — {$e->getMessage()}";
            }
            if (isset($owners[$key]) && $owners[$key] !== $area->id) {
                $violations[] = "Conversion plan: mode parameter '{$key}' is set by two areas ('{$owners[$key]}' and '{$area->id}')";
            }
            $owners[$key] ??= $area->id;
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
