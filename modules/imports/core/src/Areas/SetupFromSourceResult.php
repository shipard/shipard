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
     */
    public function __construct(
        public array $taken,
        public array $results,
    ) {
    }

    /** Převod proběhl bez nálezů a nic se nevrátilo. */
    public function isClean(): bool
    {
        foreach ($this->results as $result) {
            if (!$result->written || !$result->isClean()) {
                return false;
            }
        }
        return true;
    }
}
