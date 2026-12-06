<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Maps\MapPolicy;

/**
 * Pravidla definic map konektoru (#185 task U2): id map jsou v konektoru
 * unikátní a cílová tabulka existuje a má přirozený klíč (`exchangeKey`) —
 * bez něj by cíl položky nešel uložit tak, aby přežil přestavbu (D29).
 * Cílová tabulka musí umět nést původ záznamu (`source_kind` + `source_ref`
 * v kontraktním tvaru, D70) — bez něj by řádky založené převodníkem nešly
 * odlišit od řádků lidí (D71).
 * Mapa se připojuje k oblasti plánu převodu (D66, D67): oblast v plánu
 * existuje, má stejnou cílovou tabulku a konektor na ni má nejvýš jednu
 * mapu. Mapa pro oblast, kterou plán zdroje dat nemá (krok vypnutého
 * modulu, D125), pravidla oblasti ani chybějící cílovou tabulkou neporušuje
 * — obnova ji přeskočí ({@see PlanScope}).
 * Mapa volitelné oblasti nesmí mít výchozí politiku `skip` —
 * „nepřevádí se“ je rozhodnutí člověka, ne výchozí stav. Oblast, kterou
 * zdroj převodu neplní (`fromSource: false`, D85), mapu mít nesmí.
 * Konektor s obraty účtů ({@see AccountTurnoverSource}, D43) musí jako mapu
 * účtů jmenovat některou ze svých map — jinak by převodní můstek neměl
 * obraty k čemu přiřadit.
 * Vstupy založení mapy (D127) hlídá {@see CreateInputRules}.
 * Konektor se záznamy ({@see RecordSource}, D113) smí plnit jen oblast
 * záznamů plánu ve formátu, který plán říká ({@see RecordSourceRules}).
 * Obnova map s porušeným pravidlem neproběhne; totéž volá test konektoru.
 */
final class MapDefinitionRules
{
    /**
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @param ConversionPlan $plan plán převodu, jak ho vidí zdroj dat
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(string $kind, ImportConnector $connector, array $tables, ConversionPlan $plan): array
    {
        $violations = [];
        $seen = [];
        $areas = [];
        foreach ($connector->maps() as $map) {
            if (!$map instanceof MapDefinition) {
                $violations[] = "Import connector '{$kind}': maps() must return MapDefinition objects";
                continue;
            }
            if (isset($seen[$map->id])) {
                $violations[] = "Import connector '{$kind}': map '{$map->id}' is defined twice";
            }
            $seen[$map->id] = true;

            // Oblast, kterou plán zdroje dat nemá (krok vypnutého modulu),
            // není porušení — obnova mapu přeskočí ({@see PlanScope}, D125).
            $area = $plan->area($map->areaId());
            if ($area !== null) {
                if (isset($areas[$area->id])) {
                    $violations[] = "Import connector '{$kind}': area '{$area->id}' has two maps ('{$areas[$area->id]}' and '{$map->id}')";
                }
                $areas[$area->id] = $map->id;
                if ($area->isSettings()) {
                    $violations[] = "Import connector '{$kind}': map '{$map->id}' joins the settings area '{$area->id}' — its values come from SettingsSource, not from a map";
                } elseif ($area->isRecords()) {
                    $violations[] = "Import connector '{$kind}': map '{$map->id}' joins the records area '{$area->id}' — its records come from RecordSource, not from a map";
                } elseif (!$area->fromSource) {
                    $violations[] = "Import connector '{$kind}': map '{$map->id}' joins the area '{$area->id}', which is not filled from the source";
                } elseif ($area->table !== $map->targetTable) {
                    $violations[] = "Import connector '{$kind}': map '{$map->id}' targets '{$map->targetTable}', but its area '{$area->id}' targets '{$area->table}'";
                }
                if ($area->optional && $map->defaultPolicy === MapPolicy::Skip) {
                    $violations[] = "Import connector '{$kind}': map '{$map->id}' of the optional area '{$area->id}' must not default to the policy 'skip'";
                }
            }

            // Tabulku mapy mimo plán nese typicky týž vypnutý modul jako její
            // oblast — chybějící tabulka je porušení jen u mapy, kterou
            // obnova nepřeskočí. Tabulku, která ve zdroji dat je, hlídají
            // pravidla klíče a původu i u mapy mimo plán.
            $target = $tables[$map->targetTable] ?? null;
            if ($target === null) {
                if ($area !== null) {
                    $violations[] = "Import connector '{$kind}': map '{$map->id}' targets unknown table '{$map->targetTable}'";
                }
            } elseif ($target->exchangeKey === null || $target->exchangeKey === '') {
                $violations[] = "Import connector '{$kind}': target table '{$map->targetTable}' of map '{$map->id}' has no exchangeKey";
            } elseif (!RecordLineage::has($map->targetTable, $target)) {
                $violations[] = "Import connector '{$kind}': target table '{$map->targetTable}' of map '{$map->id}' has no record lineage (source_kind + source_ref)";
            }
            array_push($violations, ...CreateInputRules::violations($kind, $map, $area, $tables, $plan));
        }
        if ($connector instanceof AccountTurnoverSource && !isset($seen[$connector->accountsMapId()])) {
            $violations[] = "Import connector '{$kind}': accountsMapId() names the map '{$connector->accountsMapId()}', which the connector does not have";
        }
        if ($connector instanceof RecordSource) {
            array_push($violations, ...RecordSourceRules::definitionViolations($kind, $connector->recordDefinitions(), $plan));
        }
        return $violations;
    }
}
