<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Kdy jde oblast převést (#185 task U5) — čisté pravidlo nad stavem plánu:
 * způsob „ze zdroje“, mapa je aktuální a krok je odemčený. Neschválené
 * položky převod nezastaví — jen se nepřevádějí.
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
            $area->map === null || $area->stale || $area->diff === null => AreaRuleException::STALE,
            default => null,
        };
    }
}
