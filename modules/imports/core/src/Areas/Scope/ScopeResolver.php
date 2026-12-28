<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Výpočet rozsahu převodu (#225 D2) — čistá funkce nad plánem, bez databáze.
 *
 * **Jediné místo pravidla „oblast potřebuje oblast“** ({@see needs()}):
 * oblast potřebuje oblasti ze svého `scope.with` a z `references` ty, které
 * nejsou volitelné (`optional`), nebo jsou v `skipWhenNotConverted`. Odkaz
 * do volitelné oblasti smí zůstat prázdný (#185 D115) — a platí to i pro
 * `requiredReferences`: bez pokladen se nepřevedou jen faktury hotově
 * (#185 D144). Totéž pravidlo čte výpočet rozsahu z voleb ({@see resolve()})
 * i otázka, jestli jde oblast nepřevádět ({@see neededBy()}).
 */
final class ScopeResolver
{
    /**
     * Rozsah převodu z voleb uživatele: volby, doplňky a oblasti `always`
     * a k nim — dokud se něco mění — všechno, co oblast v rozsahu potřebuje.
     *
     * @param list<string> $choices vybrané volby a doplňky (id oblastí)
     * @throws \InvalidArgumentException id není oblast plánu, oblast není
     *         volba ani doplněk, nebo doplňku chybí jeho volba
     */
    public static function resolve(ConversionPlan $plan, array $choices): ScopePlan
    {
        $chosen = [];
        foreach ($choices as $id) {
            $area = is_string($id) ? $plan->area($id) : null;
            if ($area === null) {
                $shown = is_string($id) ? $id : '';
                throw new \InvalidArgumentException("The conversion plan has no area '{$shown}'.");
            }
            if (!$area->scope->isSelectable()) {
                throw new \InvalidArgumentException("Area '{$area->id}' is not a choice of the conversion scope.");
            }
            $chosen[$area->id] = true;
        }
        foreach (array_keys($chosen) as $id) {
            $extraOf = $plan->area($id)?->scope->extraOf;
            if ($extraOf !== null && !isset($chosen[$extraOf])) {
                throw new \InvalidArgumentException("Area '{$id}' is an extra of the choice '{$extraOf}', which is not chosen.");
            }
        }

        // id oblasti → množina voleb a doplňků, ze kterých se k ní dojde.
        $origins = [];
        foreach ($plan->areas() as $area) {
            if (isset($chosen[$area->id])) {
                $origins[$area->id] = [$area->id => true];
            } elseif ($area->scope->always) {
                $origins[$area->id] = [];
            }
        }
        do {
            $grown = false;
            foreach ($plan->areas() as $area) {
                if (!isset($origins[$area->id])) {
                    continue;
                }
                foreach (self::needs($plan, $area) as $needed) {
                    $before = isset($origins[$needed]) ? count($origins[$needed]) : -1;
                    $origins[$needed] = ($origins[$needed] ?? []) + $origins[$area->id];
                    $grown = $grown || count($origins[$needed]) !== $before;
                }
            }
        } while ($grown);

        $areas = [];
        $ordered = [];
        foreach ($plan->areas() as $area) {
            if (isset($chosen[$area->id])) {
                $ordered[] = $area->id;
            }
            $reasons = array_map(strval(...), array_keys($origins[$area->id] ?? []));
            $areas[] = new ScopeArea(
                id: $area->id,
                inScope: isset($origins[$area->id]),
                // Důvody v pořadí plánu, ne v pořadí, v jakém se k oblasti došlo.
                reasons: array_values(array_filter(
                    array_map(static fn (PlanArea $candidate): string => $candidate->id, $plan->areas()),
                    static fn (string $id): bool => in_array($id, $reasons, true),
                )),
                chosen: isset($chosen[$area->id]),
                forced: $area->scope->choice && array_diff($reasons, [$area->id]) !== [],
                always: $area->scope->always,
            );
        }
        return new ScopePlan($ordered, $areas);
    }

    /**
     * Oblasti, které oblast potřebuje, aby šla převést.
     *
     * @return list<string> id oblastí plánu, bez opakování
     */
    public static function needs(ConversionPlan $plan, PlanArea $area): array
    {
        $needed = [];
        foreach ($area->scope->with as $id) {
            if ($id !== $area->id && $plan->area($id) !== null) {
                $needed[$id] = true;
            }
        }
        foreach ($area->references as $id) {
            $target = $plan->area($id);
            if ($target !== null && (!$target->optional || in_array($id, $area->skipWhenNotConverted, true))) {
                $needed[$id] = true;
            }
        }
        return array_map(strval(...), array_keys($needed));
    }

    /**
     * Které převáděné oblasti oblast potřebují — nad **skutečnými způsoby**,
     * ne nad uloženým rozsahem. Převádí se oblast s jiným způsobem než
     * „nepřevádí se“; nerozhodnutá se počítá jako převáděná.
     *
     * @param array<string, AreaMode> $modes id oblasti → způsob; chybějící = nerozhodnuto
     * @return list<string> id oblastí v pořadí plánu; prázdné = oblast nikdo nepotřebuje
     */
    public static function neededBy(ConversionPlan $plan, string $areaId, array $modes): array
    {
        $needing = [];
        foreach ($plan->areas() as $area) {
            if ($area->id === $areaId || ($modes[$area->id] ?? AreaMode::Undecided) === AreaMode::Skip) {
                continue;
            }
            if (in_array($areaId, self::needs($plan, $area), true)) {
                $needing[] = $area->id;
            }
        }
        return $needing;
    }
}
