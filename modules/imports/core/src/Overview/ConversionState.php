<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Module\Imports\Core\Areas\AreaFocus;
use Shipard\Module\Imports\Core\Areas\AreaState;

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
     * @param bool $jobRunning pro zdroj běží úloha na pozadí (jakéhokoli druhu)
     * @param bool $rebuildFailed poslední Přestavět z rozhodnutí selhalo nebo bylo
     *        přerušeno (D72) — od té doby žádné nedoběhlo, zdroj dat může
     *        být neúplný
     * @param bool $startOverFailed poslední Začít od začátku selhalo nebo
     *        bylo přerušeno (#196 D146) — totéž; z přestavby a Začít od
     *        začátku rozhoduje ta, která běžela naposled
     * @param bool $fetchFailed poslední načtení snímku selhalo nebo bylo
     *        přerušeno (D61) — od té doby žádné neproběhlo
     * @param bool $sourceLocked zdroj převodu je zamčený
     * @param AreaFocus|null $focus oblast plánu, na které převod stojí
     *        ({@see withFocus()}); `null` = plán je hotový
     */
    public function __construct(
        public bool $hasSnapshot,
        public bool $hasConnector,
        public bool $redacted,
        public bool $yearChosen,
        public bool $mapsCurrent,
        public int $unmapped = 0,
        public array $proposed = [],
        public bool $jobRunning = false,
        public bool $fetchFailed = false,
        public bool $rebuildFailed = false,
        public bool $startOverFailed = false,
        public bool $sourceLocked = false,
        public ?AreaFocus $focus = null,
    ) {
    }

    /**
     * Stav doplněný o oblast plánu, na které převod stojí — plán se čte
     * až nad stavem zdroje ({@see \Shipard\Module\Imports\Core\Areas\PlanStatus::focus()}).
     */
    public function withFocus(?AreaFocus $focus): self
    {
        return new self(...['focus' => $focus] + get_object_vars($this));
    }

    /** Položky map zdroje, o kterých ještě člověk nerozhodl (napříč mapami). */
    public function pending(): int
    {
        return $this->unmapped + array_sum($this->proposed);
    }

    /**
     * První nesplněná podmínka v pořadí {@see NextStep}; za obnovou map
     * rozhoduje oblast plánu, na které převod stojí.
     */
    public function nextStep(): NextStep
    {
        return match (true) {
            $this->jobRunning => NextStep::JobRunning,
            $this->rebuildFailed => NextStep::RebuildFailed,
            $this->startOverFailed => NextStep::StartOverFailed,
            $this->fetchFailed => NextStep::FetchFailed,
            $this->sourceLocked => NextStep::SourceLocked,
            !$this->hasSnapshot => NextStep::LoadSnapshot,
            !$this->hasConnector => NextStep::EnableConnector,
            !$this->redacted => NextStep::ReloadSnapshot,
            !$this->yearChosen => NextStep::Setup,
            !$this->mapsCurrent => NextStep::RefreshMaps,
            $this->focus === null => NextStep::Done,
            // Po přestavbě: jednu hotovou oblast převede Převést u ní, víc Převést vše (D72).
            $this->focus->state === AreaState::LockedToConvert && $this->focus->lockedToConvert > 1 => NextStep::ConvertAll,
            // Co s oblastí, říká rada pro oblast — stejná jako na kartě kroku.
            default => AreaAdvice::of(
                $this->focus->state,
                $this->focus->takeSetup,
                $this->focus->records,
                $this->focus->targetMissing,
                $this->focus->conflicts,
                $this->focus->proposals,
                $this->focus->toChoose,
                $this->focus->findings,
            )?->nextStep() ?? NextStep::LockArea,
        };
    }
}
