<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Maps\MapPolicy;

/**
 * Pravidla definic map konektoru (#185 task U2): id map jsou v konektoru
 * unikátní a cílová tabulka existuje a má přirozený klíč (`exchangeKey`) —
 * bez něj by cíl položky nešel uložit tak, aby přežil přestavbu (D29).
 * Cílová tabulka musí umět nést původ záznamu (`source_kind` + `source_ref`
 * v kontraktním tvaru, D70) — bez něj by řádky založené převodníkem nešly
 * odlišit od řádků lidí (D71).
 * Volitelná mapa (D41) nesmí mít výchozí politiku `skip` — vypnutí je
 * rozhodnutí člověka v úvodním nastavení, ne výchozí stav.
 * Konektor s obraty účtů ({@see AccountTurnoverSource}, D43) musí jako mapu
 * účtů jmenovat některou ze svých map — jinak by převodní můstek neměl
 * obraty k čemu přiřadit.
 * Obnova map s porušeným pravidlem neproběhne; totéž volá test konektoru.
 */
final class MapDefinitionRules
{
    /**
     * @param array<string, TableDefinition> $tables tabulky zdroje dat
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(string $kind, ImportConnector $connector, array $tables): array
    {
        $violations = [];
        $seen = [];
        foreach ($connector->maps() as $map) {
            if (!$map instanceof MapDefinition) {
                $violations[] = "Import connector '{$kind}': maps() must return MapDefinition objects";
                continue;
            }
            if (isset($seen[$map->id])) {
                $violations[] = "Import connector '{$kind}': map '{$map->id}' is defined twice";
            }
            $seen[$map->id] = true;

            if ($map->optional && $map->defaultPolicy === MapPolicy::Skip) {
                $violations[] = "Import connector '{$kind}': optional map '{$map->id}' must not default to the policy 'skip'";
            }

            $target = $tables[$map->targetTable] ?? null;
            if ($target === null) {
                $violations[] = "Import connector '{$kind}': map '{$map->id}' targets unknown table '{$map->targetTable}'";
            } elseif ($target->exchangeKey === null || $target->exchangeKey === '') {
                $violations[] = "Import connector '{$kind}': target table '{$map->targetTable}' of map '{$map->id}' has no exchangeKey";
            } elseif (!RecordLineage::has($map->targetTable, $target)) {
                $violations[] = "Import connector '{$kind}': target table '{$map->targetTable}' of map '{$map->id}' has no record lineage (source_kind + source_ref)";
            }
        }
        if ($connector instanceof AccountTurnoverSource && !isset($seen[$connector->accountsMapId()])) {
            $violations[] = "Import connector '{$kind}': accountsMapId() names the map '{$connector->accountsMapId()}', which the connector does not have";
        }
        return $violations;
    }
}
