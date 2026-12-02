<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Stav jednoho kroku plánu převodu s jeho oblastmi ({@see PlanStatus}).
 */
final readonly class StepStatus
{
    /** @param list<AreaStatus> $areas oblasti kroku v pořadí plánu */
    public function __construct(
        public PlanStep $step,
        public StepState $state,
        public array $areas,
    ) {
    }

    /** První oblast kroku, která ještě není hotová. */
    public function firstOpenArea(): ?AreaStatus
    {
        foreach ($this->areas as $area) {
            if ($area->state !== AreaState::Done) {
                return $area;
            }
        }
        return null;
    }
}
