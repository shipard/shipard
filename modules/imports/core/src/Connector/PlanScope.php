<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Co z konektoru patří do plánu **zdroje dat** (#185 D125) — jediné místo
 * pravidla. Konektor neví, které moduly zdroj dat má: mapa, záznamy nebo
 * návrh způsobu pro oblast, kterou plán zdroje dat nemá (krok přidává
 * vypnutý modul), nejsou chyba konektoru. Obnova je přeskočí a řekne to
 * v souhrnu; uložené položky dříve obnovené mapy se nemění.
 *
 * Totéž platí pro závislé řádky (D157): tabulku, kterou plán se všemi
 * moduly u oblasti má, ale plán zdroje dat ji vypustil, protože jí chybí
 * modul ({@see PlanArea::$hiddenChildren}), obnova zahodí. Tabulka, kterou
 * oblast nezná ani tak, zůstává porušením {@see SourceChildrenRules}.
 *
 * Překlep v id oblasti tak chybou není — hlídají ho testy konektoru proti
 * plánu se zapnutými moduly a řádek souhrnu obnovy.
 */
final class PlanScope
{
    /** Má plán zdroje dat oblast? */
    public static function has(ConversionPlan $plan, string $areaId): bool
    {
        return $plan->area($areaId) !== null;
    }

    /**
     * Hodnota bez závislých řádků tabulek, které plán zdroje dat u oblasti
     * vypustil kvůli modulu — ty se neukládají ani nekontrolují.
     *
     * @param PlanArea|null $area oblast mapy v plánu zdroje dat
     */
    public static function children(SourceValue $value, ?PlanArea $area): SourceValue
    {
        if ($value->createChildren === null || $area === null || $area->hiddenChildren === []) {
            return $value;
        }
        $children = array_diff_key($value->createChildren, array_flip($area->hiddenChildren));
        if (count($children) === count($value->createChildren)) {
            return $value;
        }
        return new SourceValue(
            key: $value->key,
            label: $value->label,
            stats: $value->stats,
            sameCodeCandidate: $value->sameCodeCandidate,
            createValues: $value->createValues,
            createChildren: $children,
            createBlocked: $value->createBlocked,
            createArchived: $value->createArchived,
        );
    }

    /**
     * Mapy konektoru, jejichž oblast plán zdroje dat má.
     *
     * @return list<MapDefinition>
     */
    public static function maps(ImportConnector $connector, ConversionPlan $plan): array
    {
        return array_values(array_filter(
            $connector->maps(),
            static fn (mixed $map): bool => $map instanceof MapDefinition && self::has($plan, $map->areaId()),
        ));
    }

    /**
     * Mapy konektoru mimo plán zdroje dat — obnova je přeskočí.
     *
     * @return list<array{map: string, area: string}>
     */
    public static function skippedMaps(ImportConnector $connector, ConversionPlan $plan): array
    {
        $skipped = [];
        foreach ($connector->maps() as $map) {
            if ($map instanceof MapDefinition && !self::has($plan, $map->areaId())) {
                $skipped[] = ['map' => $map->id, 'area' => $map->areaId()];
            }
        }
        return $skipped;
    }

    /**
     * Návrhy způsobu oblastí, které plán zdroje dat má.
     *
     * @param list<AreaModeProposal> $proposals
     * @return list<AreaModeProposal>
     */
    public static function modeProposals(array $proposals, ConversionPlan $plan): array
    {
        return array_values(array_filter(
            $proposals,
            static fn (AreaModeProposal $proposal): bool => self::has($plan, $proposal->area),
        ));
    }
}
