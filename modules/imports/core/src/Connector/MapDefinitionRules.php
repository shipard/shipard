<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Database\TableDefinition;

/**
 * Pravidla definic map konektoru (#185 task U2): id map jsou v konektoru
 * unikátní a cílová tabulka existuje a má přirozený klíč (`exchangeKey`) —
 * bez něj by cíl položky nešel uložit tak, aby přežil přestavbu (D29).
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

            $target = $tables[$map->targetTable] ?? null;
            if ($target === null) {
                $violations[] = "Import connector '{$kind}': map '{$map->id}' targets unknown table '{$map->targetTable}'";
            } elseif ($target->exchangeKey === null || $target->exchangeKey === '') {
                $violations[] = "Import connector '{$kind}': target table '{$map->targetTable}' of map '{$map->id}' has no exchangeKey";
            }
        }
        return $violations;
    }
}
