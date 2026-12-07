<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;

/**
 * Pravidla návrhů způsobu oblasti od konektoru (#185 D82) — čistá funkce:
 *
 * - návrh je {@see AreaModeProposal},
 * - oblast je v plánu převodu a je **volitelná** — u povinné oblasti není
 *   o čem rozhodovat,
 * - způsob je „ze zdroje“, nebo „nepřevádí se“; „ze zdroje“ jen tehdy, když
 *   konektor má mapu oblasti (jinak by návrh nešel zvolit) a oblast způsob
 *   „ze zdroje“ má — ne oblast, které zdroj dodává jen hodnoty navíc
 *   k výchozím datům (`sourceMode: false`, D137),
 * - oblast je navržená nejvýš jednou,
 * - důvod není prázdný a vejde se do evidence oblastí.
 *
 * Porušení pravidel je chyba konektoru: obnova map ji hlásí jako
 * `LogicException` a nic z návrhů nezapíše.
 */
final class AreaModeSourceRules
{
    /**
     * @param mixed $proposals výsledek `AreaModeSource::areaModeProposals()`
     * @param ConversionPlan $plan plán převodu, jak ho vidí zdroj dat
     * @param list<string> $mapAreas oblasti, pro které má konektor mapu (`MapDefinition::areaId()`)
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(string $kind, mixed $proposals, ConversionPlan $plan, array $mapAreas): array
    {
        if (!is_array($proposals) || !array_is_list($proposals)) {
            return ["Import connector '{$kind}': areaModeProposals() must return a list"];
        }
        $violations = [];
        $seen = [];
        foreach ($proposals as $proposal) {
            if (!$proposal instanceof AreaModeProposal) {
                $violations[] = "Import connector '{$kind}': areaModeProposals() must return AreaModeProposal objects";
                continue;
            }
            // Návrh pro oblast mimo plán zdroje dat obnova zahodí ({@see PlanScope}, D125).
            $area = $plan->area($proposal->area);
            if ($area === null) {
                continue;
            }
            if (!$area->optional) {
                $violations[] = "Import connector '{$kind}': proposed mode of the area '{$proposal->area}', which is not optional";
            }
            if (isset($seen[$proposal->area])) {
                $violations[] = "Import connector '{$kind}': mode of the area '{$proposal->area}' is proposed twice";
            }
            $seen[$proposal->area] = true;
            if (!in_array($proposal->mode, [AreaMode::Source, AreaMode::Skip], true)) {
                $violations[] = "Import connector '{$kind}': proposed mode '{$proposal->mode->value}' of the area '{$proposal->area}' is neither 'source' nor 'skip'";
            } elseif ($proposal->mode === AreaMode::Source && !$area->allowsSourceMode()) {
                $violations[] = "Import connector '{$kind}': proposed mode 'source' of the area '{$proposal->area}', which cannot be converted from the source";
            } elseif ($proposal->mode === AreaMode::Source && !in_array($proposal->area, $mapAreas, true)) {
                $violations[] = "Import connector '{$kind}': proposed mode 'source' of the area '{$proposal->area}', for which the connector has no map";
            }
            if (trim($proposal->reason) === '') {
                $violations[] = "Import connector '{$kind}': proposed mode of the area '{$proposal->area}' has no reason";
            } elseif (mb_strlen($proposal->reason) > AreaModeProposal::REASON_MAX_LENGTH) {
                $violations[] = "Import connector '{$kind}': reason of the proposed mode of the area '{$proposal->area}' is longer than "
                    . AreaModeProposal::REASON_MAX_LENGTH . ' characters';
            }
        }
        return $violations;
    }
}
