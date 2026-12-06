<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Krok plánu převodu (#185 D66, task U1): oblasti, které se převádějí
 * spolu, a kroky, které musí být hotové dřív (`requires`).
 */
final readonly class PlanStep
{
    /**
     * @param string $name název v jazyce konfigurace
     * @param list<string> $requires id kroků, které musí být hotové dřív
     * @param list<PlanArea> $areas oblasti v pořadí plánu
     * @param string|null $module id modulu, který krok do plánu přidal
     *        (`importPlanSteps`, #185 D125); `null` = krok plánu převodníku
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $order = 0,
        public array $requires = [],
        public array $areas = [],
        public ?string $module = null,
    ) {
    }
}
