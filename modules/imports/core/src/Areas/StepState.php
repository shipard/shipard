<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Stav kroku plánu převodu (#185 D66, task U4): zamčený, dokud není hotový
 * některý krok z `requires`; jinak nejhorší stav jeho oblastí.
 */
enum StepState: string
{
    case Locked = 'locked';
    case Undecided = 'undecided';
    case Stale = 'stale';
    case Mismatch = 'mismatch';
    case ToDecide = 'toDecide';
    /** Oblast kroku stojí na konfliktu kódu položky mapy (#225 D12, D19). */
    case Conflict = 'conflict';
    /** Oblasti kroku zbývají nálezy, které převést nejdou (#225 D19). */
    case Findings = 'findings';
    case ToConvert = 'toConvert';
    case LockedToConvert = 'lockedToConvert';
    case Ready = 'ready';
    case Done = 'done';

    /**
     * @param bool $unlocked všechny kroky z `requires` jsou hotové
     * @param list<AreaState> $areas stavy oblastí kroku
     * @param bool $extraDone podmínka kroku mimo oblasti (první převáděný rok u `setup`)
     */
    public static function of(bool $unlocked, array $areas, bool $extraDone = true): self
    {
        if (!$unlocked) {
            return self::Locked;
        }
        $worst = AreaState::Done;
        foreach ($areas as $state) {
            if ($state->rank() < $worst->rank()) {
                $worst = $state;
            }
        }
        if ($worst === AreaState::Done) {
            // Krok bez vlastní podmínky je hotový s oblastmi.
            return $extraDone ? self::Done : self::Undecided;
        }
        return self::from($worst->value);
    }
}
