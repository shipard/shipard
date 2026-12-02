<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Výsledek akce Převzít úvodní nastavení ze zdroje ({@see SetupFromSource}).
 */
final readonly class SetupFromSourceResult
{
    /**
     * @param list<PlanArea> $taken oblasti, které dostaly způsob „ze zdroje“
     * @param list<AreaConvertResult> $results převod oblastí kroku Úvodní nastavení
     * @param int $approved kolik návrhů map převzatých oblastí se schválilo (D81)
     * @param list<string> $warnings návrhy, které schválit nešly (`položka: důvod`)
     */
    public function __construct(
        public array $taken,
        public array $results,
        public int $approved = 0,
        public array $warnings = [],
    ) {
    }

    /** Všechny návrhy se schválily a převod proběhl bez nálezů a nic se nevrátilo. */
    public function isClean(): bool
    {
        if ($this->warnings !== []) {
            return false;
        }
        foreach ($this->results as $result) {
            if (!$result->written || !$result->isClean()) {
                return false;
            }
        }
        return true;
    }
}
