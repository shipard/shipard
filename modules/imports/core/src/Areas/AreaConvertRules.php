<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Kdy jde oblast převést (#185 task U5) — čisté pravidlo nad stavem plánu:
 * způsob „ze zdroje“, mapa je aktuální a krok je odemčený. Neschválené
 * položky převod nezastaví — jen se nepřevádějí. U oblasti `settings` (D73)
 * je místo mapy potřeba, aby šly přečíst návrhy zdroje.
 *
 * **Zámek převodu nebrání** (D72): Hotovo zamyká rozhodnutí a Převést
 * aplikuje jen je — zamčenou oblast tak jde po Začít znovu postavit znovu.
 */
final class AreaConvertRules
{
    /** @return string|null kód pravidla ({@see AreaRuleException}), null = převést jde */
    public static function violation(AreaStatus $area, StepStatus $step): ?string
    {
        return match (true) {
            $area->mode !== AreaMode::Source => AreaRuleException::NOT_SOURCE,
            $step->state === StepState::Locked => AreaRuleException::STEP_LOCKED,
            !$area->hasSource() || $area->stale || $area->diff === null => $area->area->isSettings()
                ? ($area->settings?->problem ?? AreaRuleException::NO_SETTINGS_SOURCE)
                : AreaRuleException::STALE,
            default => null,
        };
    }
}
