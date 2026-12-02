<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Oblast plánu převodu (#185 D67, task U1) — jednotka převodu: jedna cílová
 * tabulka se závislými tabulkami a nejvýš jedna mapa konektoru. Čistá data
 * z cfgItemu `imports.core.conversionPlan`; pravidla hlídá
 * {@see ConversionPlanRules}.
 */
final readonly class PlanArea
{
    /** Rozhodnutí položek se odvozují z prvního převáděného roku (etapa 3b). */
    public const DECISIONS_FIRST_YEAR = 'firstYear';

    /** Hodnoty `decisions`, které plán zná. */
    public const DECISIONS = [self::DECISIONS_FIRST_YEAR];

    /**
     * @param string $name název v jazyce konfigurace
     * @param string $table cílová tabulka oblasti
     * @param string $step id kroku, do kterého oblast patří
     * @param bool $optional smí mít způsob „nepřevádí se“
     * @param list<string> $requiresModules bez těchto modulů se oblast nezobrazí
     * @param list<PlanChild> $children závislé tabulky — jejich řádky se
     *        zakládají a srovnávají s nadřazeným záznamem
     * @param string|null $decisions kdo o položkách mapy rozhoduje místo
     *        člověka (`DECISIONS_*`); `null` = člověk, položku po položce
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $table,
        public string $step,
        public bool $optional = false,
        public array $requiresModules = [],
        public array $children = [],
        public ?string $decisions = null,
    ) {
    }

    /** Závislá tabulka oblasti podle názvu. */
    public function child(string $table): ?PlanChild
    {
        foreach ($this->children as $child) {
            if ($child->table === $table) {
                return $child;
            }
        }
        return null;
    }

    /** Rozhodnutí položek neschvaluje člověk — jdou jen číst. */
    public function hasDerivedDecisions(): bool
    {
        return $this->decisions !== null;
    }
}
