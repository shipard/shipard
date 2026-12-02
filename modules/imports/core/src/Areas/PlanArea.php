<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Oblast plánu převodu (#185 D67, task U1) — jednotka převodu. Čistá data
 * z cfgItemu `imports.core.conversionPlan`; pravidla hlídá
 * {@see ConversionPlanRules}.
 *
 * Dva druhy (`kind`):
 *
 * - `table` — jedna cílová tabulka se závislými tabulkami a nejvýš jedna
 *   mapa konektoru,
 * - `settings` (D73) — oblast **bez tabulky a mapy**: vyjmenované parametry
 *   vrstvy C (`parameters`), které konektor navrhuje přes
 *   `Connector\SettingsSource` a Převést je zapíše cestou Nastavení.
 */
final readonly class PlanArea
{
    public const KIND_TABLE = 'table';
    public const KIND_SETTINGS = 'settings';

    /** Druhy oblastí, které plán zná. */
    public const KINDS = [self::KIND_TABLE, self::KIND_SETTINGS];

    /** Rozhodnutí položek se odvozují z prvního převáděného roku (etapa 3b). */
    public const DECISIONS_FIRST_YEAR = 'firstYear';

    /** Hodnoty `decisions`, které plán zná. */
    public const DECISIONS = [self::DECISIONS_FIRST_YEAR];

    /**
     * @param string $name název v jazyce konfigurace
     * @param string|null $table cílová tabulka oblasti; `null` u oblasti `settings`
     * @param string $step id kroku, do kterého oblast patří
     * @param bool $optional smí mít způsob „nepřevádí se“
     * @param list<string> $requiresModules bez těchto modulů se oblast nezobrazí
     * @param list<PlanChild> $children závislé tabulky — jejich řádky se
     *        zakládají a srovnávají s nadřazeným záznamem
     * @param string|null $decisions kdo o položkách mapy rozhoduje místo
     *        člověka (`DECISIONS_*`); `null` = člověk, položku po položce
     * @param string $kind druh oblasti (`KIND_*`)
     * @param list<string> $parameters klíče vrstvy C oblasti `settings`
     *        v pořadí plánu
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $table,
        public string $step,
        public bool $optional = false,
        public array $requiresModules = [],
        public array $children = [],
        public ?string $decisions = null,
        public string $kind = self::KIND_TABLE,
        public array $parameters = [],
    ) {
    }

    /** Oblast bez tabulky — parametry zdroje dat. */
    public function isSettings(): bool
    {
        return $this->kind === self::KIND_SETTINGS;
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
