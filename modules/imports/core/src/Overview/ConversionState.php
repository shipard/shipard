<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

/**
 * Stav převodu jednoho zdroje zhuštěný do toho, podle čeho se určuje další
 * krok (#185 D40, task U2). Čistá data bez databáze — z evidence je skládá
 * {@see ConversionStatus}.
 */
final readonly class ConversionState
{
    /**
     * @param bool $redacted aktivní snímek prošel vymazáním tajemství (D39)
     * @param bool $mapsCurrent mapy konektoru jsou obnovené pro aktivní
     *        snímek a převáděné období
     * @param int $unmapped nezmapované položky čekající na rozhodnutí
     * @param array<string, int> $proposed druh návrhu → počet položek
     *        s návrhem ke schválení
     * @param bool $fetchRunning pro zdroj běží úloha načtení snímku
     * @param bool $fetchFailed poslední načtení snímku selhalo nebo bylo
     *        přerušeno (D61) — od té doby žádné neproběhlo
     */
    public function __construct(
        public bool $hasSnapshot,
        public bool $hasConnector,
        public bool $redacted,
        public bool $yearChosen,
        public bool $mapsCurrent,
        public int $unmapped = 0,
        public array $proposed = [],
        public bool $fetchRunning = false,
        public bool $fetchFailed = false,
    ) {
    }

    /** Položky, o kterých ještě člověk nerozhodl. */
    public function pending(): int
    {
        return $this->unmapped + array_sum($this->proposed);
    }

    /** První nesplněná podmínka v pořadí {@see NextStep}. */
    public function nextStep(): NextStep
    {
        return match (true) {
            $this->fetchRunning => NextStep::FetchRunning,
            $this->fetchFailed => NextStep::FetchFailed,
            !$this->hasSnapshot => NextStep::LoadSnapshot,
            !$this->hasConnector => NextStep::EnableConnector,
            !$this->redacted => NextStep::ReloadSnapshot,
            !$this->yearChosen => NextStep::Setup,
            !$this->mapsCurrent => NextStep::RefreshMaps,
            $this->pending() > 0 => NextStep::Decide,
            default => NextStep::Done,
        };
    }
}
