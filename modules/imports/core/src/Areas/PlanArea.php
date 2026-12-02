<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Oblast plánu převodu (#185 D67, task U1) — jednotka převodu: jedna cílová
 * tabulka a nejvýš jedna mapa konektoru. Čistá data z cfgItemu
 * `imports.core.conversionPlan`; pravidla hlídá {@see ConversionPlanRules}.
 */
final readonly class PlanArea
{
    /**
     * @param string $name název v jazyce konfigurace
     * @param string $table cílová tabulka oblasti
     * @param string $step id kroku, do kterého oblast patří
     * @param bool $optional smí mít způsob „nepřevádí se“
     * @param list<string> $requiresModules bez těchto modulů se oblast nezobrazí
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $table,
        public string $step,
        public bool $optional = false,
        public array $requiresModules = [],
    ) {
    }
}
