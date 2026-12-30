<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;

/**
 * Oblast, na které převod právě stojí (#185 D66, task U9): první
 * nedokončená oblast prvního odemčeného nedokončeného kroku. Čistá data —
 * z nich se skládá rada „Další krok“ ({@see \Shipard\Module\Imports\Core\Overview\ConversionState}).
 */
final readonly class AreaFocus
{
    /**
     * @param int|null $recordId id řádku evidence oblasti — cíl odkazu na oblast
     * @param int $toDecide kolik položek mapy oblasti čeká na rozhodnutí
     * @param int $lockedToConvert kolik oblastí celého plánu je zamčených
     *        s cílem, který neodpovídá rozhodnutím (po přestavbě) — víc
     *        než jedna znamená radu Převést vše
     * @param int $takeSetup kolik nerozhodnutých oblastí kroku Úvodní
     *        nastavení umí zdroj dodat ({@see SetupFromSource::candidates()})
     *        — nenulové znamená radu Převzít úvodní nastavení ze zdroje;
     *        mimo krok Úvodní nastavení vždy 0
     * @param AreaMode|null $proposedMode způsob, který pro oblast navrhuje
     *        zdroj (D82) — rada u nerozhodnuté oblasti ho zmíní
     * @param string $proposedReason o co zdroj návrh opírá
     * @param RecordsRead|null $records podklad stavu oblasti záznamů (D119)
     *        — podle něj se radí Zkontrolovat, Převést nebo vyřešit nálezy
     * @param int $targetMissing položky mapy schválené „zmapovat“ na cíl,
     *        který neexistuje, které čekají na nové rozhodnutí (#195 D152,
     *        {@see AreaStatus::targetMissingToDecide()}) — nenulové znamená
     *        radu rozhodnout je znovu, u hotové oblasti odemknout
     * @param int $conflicts konflikty kódu položek mapy, na kterých oblast
     *        stojí (#225 D12, D19, {@see AreaStatus::conflictsToResolve()})
     *        — rada vyřešit je u položek, u hotové oblasti odemknout
     * @param int $proposals nabízené návrhy mapy ke schválení jedním
     *        tlačítkem (#225 D11, {@see AreaStatus::proposalsToApprove()})
     * @param int $toChoose nabízené položky mapy bez návrhu
     *        ({@see AreaStatus::offeredToChoose()})
     * @param int $findings nálezy, které nejdou převést a na kterých oblast
     *        stojí (#225 D19, {@see AreaStatus::findingsToShow()}) — rada
     *        ukázat je v plánu převodu, u hotové oblasti odemknout
     * @param int $otherFindings nálezy, které nejdou převést, vedle
     *        konfliktu ({@see AreaStatus::stuckFindings()}) — Další krok je zmíní
     * @param EntryNoun|null $entryNoun jak Další krok jmenuje, co se
     *        v oblasti rozhoduje (#225 D21) — „14 účtů“ místo „položky mapy“
     */
    public function __construct(
        public string $stepName,
        public string $areaId,
        public string $areaName,
        public AreaState $state,
        public ?int $recordId = null,
        public int $toDecide = 0,
        public int $lockedToConvert = 0,
        public int $takeSetup = 0,
        public ?AreaMode $proposedMode = null,
        public string $proposedReason = '',
        public ?RecordsRead $records = null,
        public int $targetMissing = 0,
        public int $conflicts = 0,
        public int $proposals = 0,
        public int $toChoose = 0,
        public int $findings = 0,
        public int $otherFindings = 0,
        public ?EntryNoun $entryNoun = null,
    ) {
    }
}
