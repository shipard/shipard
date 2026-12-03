<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Kdy jde oblast označit **Hotovo** a kdy **Odemknout** (#185 D67, task U7)
 * — čistá pravidla:
 *
 * - Hotovo jen u připravené oblasti (`ready`) v odemčeném kroku,
 * - Odemknout jen tehdy, když žádná oblast v krocích, které na kroku
 *   oblasti přímo nebo nepřímo závisí, není zamčená — jinak by navazující
 *   krok stál na oblasti, která se zase mění.
 */
final class AreaLockRules
{
    /** @return string|null kód pravidla ({@see AreaRuleException}), null = Hotovo jde */
    public static function lockViolation(AreaStatus $area, StepStatus $step): ?string
    {
        return match (true) {
            $area->locked => AreaRuleException::LOCKED,
            $step->state === StepState::Locked => AreaRuleException::STEP_LOCKED,
            $area->state === AreaState::Mismatch => AreaRuleException::MISMATCH,
            $area->state !== AreaState::Ready => AreaRuleException::NOT_READY,
            default => null,
        };
    }

    /**
     * Zamčené oblasti navazujících kroků, které odemčení brání.
     *
     * @param list<string> $lockedAreaIds zamčené oblasti evidence
     * @return list<PlanArea> v pořadí plánu
     */
    public static function unlockBlockers(ConversionPlan $plan, string $areaId, array $lockedAreaIds): array
    {
        $step = $plan->stepOf($areaId);
        if ($step === null) {
            return [];
        }
        $blockers = [];
        foreach ($plan->dependentSteps($step->id) as $dependent) {
            foreach ($dependent->areas as $area) {
                if (in_array($area->id, $lockedAreaIds, true)) {
                    $blockers[] = $area;
                }
            }
        }
        return $blockers;
    }
}
