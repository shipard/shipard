<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * **Reset oblasti** (#185 D88) — čistá pravidla: kdy se nabízí a co vrací.
 *
 * Reset vrátí oblast na „nerozhodnuto“ a odemkne ji. Protože na jejím
 * kroku stojí navazující kroky, vrací s ní i **zamčené** oblasti kroků,
 * které na kroku oblasti přímo nebo nepřímo závisí — jinak by hotový krok
 * stál na oblasti, o které se teprve rozhoduje. Proto nepotřebuje pravidlo
 * Odemknout „odzadu“ ({@see AreaLockRules::unlockBlockers()}): rozsah je celý.
 */
final class AreaResetRules
{
    /** Je co vracet: oblast má zvolený způsob, nebo je zamčená. */
    public static function available(AreaMode $mode, bool $locked): bool
    {
        return $locked || $mode !== AreaMode::Undecided;
    }

    /**
     * Oblasti, které Reset vrátí: oblast sama a zamčené oblasti navazujících
     * kroků, v pořadí plánu.
     *
     * @param list<string> $lockedAreaIds zamčené oblasti evidence
     * @return list<PlanArea> prázdné = oblast v plánu není
     */
    public static function scope(ConversionPlan $plan, string $areaId, array $lockedAreaIds): array
    {
        $area = $plan->area($areaId);
        if ($area === null) {
            return [];
        }
        return [$area, ...AreaLockRules::unlockBlockers($plan, $areaId, $lockedAreaIds)];
    }
}
