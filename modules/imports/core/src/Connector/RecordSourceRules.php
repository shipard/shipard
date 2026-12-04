<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Pravidla záznamů konektoru pro oblast záznamů (#185 D113, task
 * import-records U2) — čisté funkce.
 *
 * **Definice** ({@see definitionViolations()}): oblast je oblast plánu druhu
 * `records`, konektor ji jmenuje nejvýš jednou a formát souhlasí s plánem.
 * Porušení je chyba konektoru jako u map — hlásí ji obnova map.
 *
 * **Skupiny** ({@see groupViolations()}): seznam {@see RecordGroup}
 * s jedinečnými id.
 *
 * **Záznam** ({@see recordViolations()}):
 *
 * - klíč má 1–60 znaků, skupina není prázdná, popis má nejvýš 100 znaků,
 *   datum je `YYYY-MM-DD`,
 * - záznam nese **buď** pokyn, **nebo** větu blokace,
 * - pokyn nenese `source` — původ (`import.<druh zdroje>`, klíč záznamu)
 *   doplní převodník,
 * - odkaz `{"map", "key"}` kdekoli v pokynu má tvar {@see ValueReference},
 *   mapu konektor má a její oblast je mezi `references` oblasti (D104).
 *
 * Porušení u záznamu **běh nezastaví**: záznam skončí nálezem
 * `records.connectorError`. U map obnova padá celá — u tisíců dokladů by
 * jedna vada zastavila vše.
 */
final class RecordSourceRules
{
    /**
     * @param mixed $definitions výsledek `RecordSource::recordDefinitions()`
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function definitionViolations(string $kind, mixed $definitions, ConversionPlan $plan): array
    {
        if (!is_array($definitions) || !array_is_list($definitions)) {
            return ["Import connector '{$kind}': recordDefinitions() must return a list"];
        }
        $violations = [];
        $seen = [];
        foreach ($definitions as $definition) {
            if (!$definition instanceof RecordDefinition) {
                $violations[] = "Import connector '{$kind}': recordDefinitions() must return RecordDefinition objects";
                continue;
            }
            if (isset($seen[$definition->area])) {
                $violations[] = "Import connector '{$kind}': records of the area '{$definition->area}' are defined twice";
            }
            $seen[$definition->area] = true;
            $area = $plan->area($definition->area);
            if ($area === null) {
                $violations[] = "Import connector '{$kind}': records of the area '{$definition->area}', which the conversion plan does not have";
            } elseif (!$area->isRecords()) {
                $violations[] = "Import connector '{$kind}': records of the area '{$definition->area}', which is not a records area";
            } elseif ($area->format !== $definition->format) {
                $violations[] = "Import connector '{$kind}': records of the area '{$definition->area}' have the format '{$definition->format}', but the plan expects '{$area->format}'";
            }
        }
        return $violations;
    }

    /**
     * Definice konektoru pro oblast; `null` = konektor oblast neplní.
     */
    public static function definitionOf(ImportConnector $connector, string $areaId): ?RecordDefinition
    {
        if (!$connector instanceof RecordSource) {
            return null;
        }
        foreach ($connector->recordDefinitions() as $definition) {
            if ($definition instanceof RecordDefinition && $definition->area === $areaId) {
                return $definition;
            }
        }
        return null;
    }

    /**
     * @param mixed $groups výsledek `RecordSource::recordGroups()`
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function groupViolations(string $kind, mixed $groups): array
    {
        if (!is_array($groups) || !array_is_list($groups)) {
            return ["Import connector '{$kind}': recordGroups() must return a list"];
        }
        $violations = [];
        $seen = [];
        foreach ($groups as $group) {
            if (!$group instanceof RecordGroup) {
                $violations[] = "Import connector '{$kind}': recordGroups() must return RecordGroup objects";
                continue;
            }
            if (isset($seen[$group->id])) {
                $violations[] = "Import connector '{$kind}': record group '{$group->id}' is returned twice";
            }
            $seen[$group->id] = true;
        }
        return $violations;
    }

    /**
     * @param PlanArea $area oblast záznamů, jak ji vidí zdroj dat
     * @param array<string, MapDefinition> $maps mapy konektoru podle id
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function recordViolations(SourceRecord $record, PlanArea $area, array $maps): array
    {
        $violations = [];
        if ($record->key === '' || strlen($record->key) > SourceRecord::KEY_MAX_LENGTH) {
            $violations[] = 'the key must have 1–' . SourceRecord::KEY_MAX_LENGTH . ' characters';
        }
        if ($record->group === '' || strlen($record->group) > RecordGroup::ID_MAX_LENGTH) {
            $violations[] = 'the group must have 1–' . RecordGroup::ID_MAX_LENGTH . ' characters';
        }
        if (mb_strlen($record->label) > SourceRecord::LABEL_MAX_LENGTH) {
            $violations[] = 'the label must have at most ' . SourceRecord::LABEL_MAX_LENGTH . ' characters';
        }
        if ($record->date !== null && !ImportPeriod::isDate($record->date)) {
            $violations[] = 'the date must be YYYY-MM-DD';
        }
        if ($record->blocked !== null) {
            if ($record->payload !== null) {
                $violations[] = 'a blocked record must not carry a payload';
            }
            if (trim($record->blocked) === '') {
                $violations[] = 'blocked must not be an empty string';
            }
            return $violations;
        }
        if ($record->payload === null) {
            $violations[] = 'the record has neither a payload nor a reason why it is blocked';
            return $violations;
        }
        if (array_key_exists('source', $record->payload)) {
            $violations[] = "the payload must not carry 'source' — the converter fills the lineage";
        }
        array_push($violations, ...self::referenceViolations($record->payload, '', $area, $maps));
        return $violations;
    }

    /**
     * Je uzel pokynu odkazem na položku mapy? Pole s klíči právě `map`
     * a `key` — jediné místo, kde se odkaz ve stromu pokynu poznává
     * (pravidla i vyhodnocení).
     */
    public static function isMapReference(mixed $node): bool
    {
        return is_array($node) && count($node) === 2 && array_key_exists('map', $node) && array_key_exists('key', $node);
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, MapDefinition> $maps
     * @return list<string>
     */
    private static function referenceViolations(array $node, string $path, PlanArea $area, array $maps): array
    {
        if (self::isMapReference($node)) {
            try {
                $reference = ValueReference::parse($node);
            } catch (\InvalidArgumentException $e) {
                return ["{$path}: {$e->getMessage()}"];
            }
            $map = $maps[(string) $reference?->map] ?? null;
            if ($map === null) {
                return ["{$path}: refers to the map '{$reference?->map}', which the connector does not have"];
            }
            if (!in_array($map->areaId(), $area->references, true)) {
                return ["{$path}: refers to the map '{$map->id}' of the area '{$map->areaId()}', which the area '{$area->id}' does not name in references"];
            }
            return [];
        }
        $violations = [];
        foreach ($node as $key => $child) {
            if (is_array($child)) {
                array_push($violations, ...self::referenceViolations($child, $path === '' ? (string) $key : "{$path}.{$key}", $area, $maps));
            }
        }
        return $violations;
    }
}
