<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Kdy jde oblast převést (#185 task U5) — čisté pravidlo nad stavem plánu:
 * způsob „ze zdroje“, mapa je aktuální a krok je odemčený; ve způsobu
 * „výchozí Shipardu“ (D84) stačí odemčený krok. Neschválené
 * položky převod nezastaví — jen se nepřevádějí. U oblasti `settings` (D73)
 * je místo mapy potřeba, aby šly přečíst návrhy zdroje; u oblasti `records`
 * (D113) konektor se záznamy, aktuální mapy odkazovaných oblastí a čitelný
 * snímek.
 *
 * Oblast s daty z jiného způsobu (`mismatch`, D89) převést nejde — řádky
 * převedené z mapy v oblasti, která se ze zdroje už neplní, srovná jen
 * Přestavět z rozhodnutí.
 *
 * **Zámek převodu nebrání** (D72): Hotovo zamyká rozhodnutí a Převést
 * aplikuje jen je — zamčenou oblast tak jde po Přestavět z rozhodnutí postavit znovu.
 */
final class AreaConvertRules
{
    /** @return string|null kód pravidla ({@see AreaRuleException}), null = převést jde */
    public static function violation(AreaStatus $area, StepStatus $step): ?string
    {
        return match (true) {
            // Data z jiného způsobu (D89) srovná jen Přestavět z rozhodnutí.
            $area->state === AreaState::Mismatch => AreaRuleException::MISMATCH,
            !in_array($area->mode, [AreaMode::Source, AreaMode::Standard], true) => AreaRuleException::NOT_SOURCE,
            $step->state === StepState::Locked => AreaRuleException::STEP_LOCKED,
            // Výchozí data Shipardu mapu nepotřebují — plnič čte jen cíl.
            $area->mode === AreaMode::Standard => null,
            // Oblast záznamů (D113) mapu ani plán převodu nemá.
            $area->area->isRecords() => match (true) {
                !$area->hasSource() => AreaRuleException::RECORDS_NOT_SUPPORTED,
                $area->records?->problem !== null => AreaRuleException::RECORDS_UNAVAILABLE,
                $area->stale => AreaRuleException::STALE,
                default => null,
            },
            !$area->hasSource() || $area->stale || $area->diff === null => $area->area->isSettings()
                ? ($area->settings?->problem ?? AreaRuleException::NO_SETTINGS_SOURCE)
                : AreaRuleException::STALE,
            default => null,
        };
    }
}
