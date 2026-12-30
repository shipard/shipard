<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;

/**
 * Stav jedné oblasti převodu u zdroje převodu ({@see PlanStatus}).
 */
final readonly class AreaStatus
{
    /**
     * @param array<string, mixed>|null $row řádek evidence oblasti
     * @param array<string, mixed>|null $map řádek mapy oblasti u zdroje převodu;
     *        oblast `settings` mapu nemá
     * @param bool $hasDefinition konektor zdroje oblast umí dodat: má pro ni
     *        mapu, u oblasti `settings` navrhuje parametry (`SettingsSource`),
     *        u oblasti `records` dodává záznamy (`RecordSource`)
     * @param bool $stale mapa oblasti není aktuální; u oblasti `settings` ve
     *        způsobu `source` nejdou přečíst návrhy zdroje
     * @param AreaDiff|null $diff plán převodu — ve způsobu `source` s mapou
     *        a ve způsobu `standard` nad schválenými „založit“ (D91);
     *        u oblasti `settings` i ve způsobu `manual` (nerozhodnuté parametry)
     * @param SettingsRead|null $settings plán převodu oblasti `settings` po
     *        parametrech, nebo důvod, proč ho spočítat nejde
     * @param StandardPlan|null $standard co oblasti chybí mimo mapu — výchozí
     *        data Shipardu a parametry podle způsobu (D84); `null` = způsob
     *        oblasti nic takového nemá
     * @param int $mapPending položky mapy ve snímku, které v oblasti
     *        plněné ručně čekají na rozhodnutí (D86)
     * @param int $lineageRows řádky cílové tabulky s původem z položek mapy
     *        v oblasti, která se ze zdroje neplní (D89) — stav `mismatch`
     * @param RecordsRead|null $records podklad stavu oblasti `records` ve
     *        způsobu „ze zdroje“ — skupiny záznamů zdroje a výsledky po
     *        záznamech, nebo důvod, proč ho přečíst nejde
     * @param int $targetMissingEntries položky mapy schválené „zmapovat“ na
     *        cíl, který v cílové tabulce není (#195 D151) — jen u oblasti
     *        bez plánu převodu (způsob „ručně“); s plánem je počet v něm
     *        ({@see targetMissing()})
     * @param MapCounts|null $counts počty položek mapy oblasti — z nich
     *        položky bez rozhodnutí, na které převod nečeká (#225 D4)
     */
    public function __construct(
        public PlanArea $area,
        public ?array $row,
        public AreaMode $mode,
        public bool $locked,
        public ?array $map,
        public bool $hasDefinition,
        public bool $stale,
        public ?AreaDiff $diff,
        public AreaState $state,
        public ?SettingsRead $settings = null,
        public ?StandardPlan $standard = null,
        public int $mapPending = 0,
        public int $lineageRows = 0,
        public ?RecordsRead $records = null,
        public int $targetMissingEntries = 0,
        public ?MapCounts $counts = null,
    ) {
    }

    /**
     * Položky mapy ve snímku bez rozhodnutí, na které převod **nečeká**, ale
     * nabízejí se (#225 D4): odkazuje na ně jen něco, co smí vzniknout i bez
     * nich. Stav oblasti nemění — řekne je rada a řádek oblasti.
     */
    public function optionalToDecide(): int
    {
        return $this->counts?->optional ?? 0;
    }

    /**
     * Nabízené návrhy mapy, které jde schválit jedním tlačítkem (#225 D11)
     * — záložka „S návrhem“. Jdou před Převést i Hotovo, i když na ně
     * převod nečeká.
     */
    public function proposalsToApprove(): int
    {
        return $this->entriesOffered() ? array_sum($this->counts->offeredProposed ?? []) : 0;
    }

    /** Nabízené položky mapy bez návrhu (#225 D9, D11) — záložka „K výběru“. */
    public function offeredToChoose(): int
    {
        return $this->entriesOffered() ? (int) $this->counts?->offeredUnmapped : 0;
    }

    /**
     * Nabízí oblast položky své mapy k rozhodnutí dřív než Převést a Hotovo?
     * Jen odemčená oblast, o jejíchž položkách rozhoduje člověk, ve stavu,
     * kdy rozhodovat jde — a s doplněnými výchozími daty: do té doby má
     * první Převést (návrh „stejný kód“ potřebuje doplněné řádky).
     */
    private function entriesOffered(): bool
    {
        return $this->counts !== null && $this->map !== null && !$this->locked
            && !$this->area->hasDerivedDecisions()
            && in_array($this->state, [AreaState::ToDecide, AreaState::ToConvert, AreaState::Ready], true)
            && ($this->standard === null || $this->standard->isSettled());
    }

    /** Položky mapy ve snímku bez rozhodnutí, které vybraný rozsah převodu nepotřebuje (#225 D4). */
    public function unneeded(): int
    {
        return $this->counts?->unneeded ?? 0;
    }

    /**
     * Kolik zápisů by Převést udělal — podle mapy i z výchozích dat
     * a parametrů způsobu; u oblasti záznamů kolik jich na převod čeká.
     */
    public function operations(): int
    {
        return ($this->diff?->operations() ?? 0) + ($this->standard?->operations() ?? 0) + ($this->records?->toConvert() ?? 0);
    }

    /** Nálezy, které Převést nevyřeší — plánu převodu, výchozích dat i záznamů; bez plánu i položky bez cíle. */
    public function findings(): int
    {
        return ($this->diff?->findings() ?? 0) + ($this->standard?->findings() ?? 0) + ($this->records?->findings() ?? 0)
            + ($this->diff === null ? $this->targetMissingEntries : 0);
    }

    /**
     * Položky mapy schválené „zmapovat“ na cíl, který v cílové tabulce není
     * (#195 D151): z plánu převodu, u oblasti bez plánu (způsob „ručně“)
     * z evidence mapy.
     */
    public function targetMissing(): int
    {
        return $this->diff?->count(AreaDiffGroup::TargetMissing) ?? $this->targetMissingEntries;
    }

    /**
     * Položky bez cíle, které čekají na nové rozhodnutí (#195 D152) — až
     * když Převést nemá co dělat (žádný zápis podle mapy, výchozí data
     * i parametry způsobu doplněné): ve způsobu „výchozí Shipardu“ cíl
     * „stejného kódu“ doplní až výchozí data, po přestavbě je doplní fáze
     * převodu. **Jediné místo pravidla „nejdřív Převést“** pro tento nález:
     * stav, rada, hlášky i počet oblastí pro Převést vše jdou odsud, ne
     * z {@see targetMissing()}.
     */
    public function targetMissingToDecide(): int
    {
        return $this->operations() === 0 && ($this->standard === null || $this->standard->isSettled())
            ? $this->targetMissing()
            : 0;
    }

    /**
     * Konflikty kódu položek mapy (#225 D12, D19) — schválené „založit“,
     * jehož kód drží jiný záznam. Počítají se **bez ohledu na ostatní
     * nálezy i zápisy**; konflikt parametru oblasti `settings` mezi nimi
     * není. Vedle Převést jsou vedlejším tlačítkem.
     */
    public function conflicts(): int
    {
        return $this->diff?->keyConflicts() ?? 0;
    }

    /**
     * Konflikty kódu, na kterých oblast **stojí** (#225 D12, D19): Převést
     * nemá co zapsat (žádný zápis, výchozí data i parametry způsobu
     * doplněné). **Jediné místo pravidla** pro stav `conflict`, radu, hlášky
     * i počet oblastí pro Převést vše — obdoba {@see targetMissingToDecide()}.
     * U hotové oblasti znamená „nejdřív odemknout“.
     */
    public function conflictsToResolve(): int
    {
        return $this->operations() === 0 && ($this->standard === null || $this->standard->isSettled())
            ? $this->conflicts()
            : 0;
    }

    /**
     * Nálezy, které **nejdou převést** (#225 D19): nálezy plánu mimo
     * konflikty kódu a položky bez cíle ({@see AreaDiff::stuckFindings()})
     * a nálezy výchozích dat (plnič, který doplnit nemůže, konflikt
     * parametru způsobu). Oblast záznamů má vlastní nálezy a radu.
     */
    public function stuckFindings(): int
    {
        return ($this->diff?->stuckFindings() ?? 0) + ($this->standard?->findings() ?? 0);
    }

    /**
     * Nálezy, na kterých oblast **stojí** (#225 D19): Převést nemá co
     * zapsat. **Jediné místo pravidla** pro stav `findings`, radu a štítek;
     * u hotové oblasti znamená „nejdřív odemknout“.
     */
    public function findingsToShow(): int
    {
        return $this->operations() === 0 ? $this->stuckFindings() : 0;
    }

    /**
     * Má oblast u zdroje převodu z čeho brát: řádek mapy, u oblasti
     * `settings` konektor s návrhy parametrů, u oblasti `records` konektor
     * se záznamy?
     */
    public function hasSource(): bool
    {
        return $this->area->isSettings() || $this->area->isRecords() ? $this->hasDefinition : $this->map !== null;
    }

    /**
     * Oblast záznamů, která není vyrovnaná — běh Převést nebo Zkontrolovat
     * má co dělat. Na rozdíl od {@see operations()} počítá i nálezy: ty jsou
     * výsledky posledního běhu a po změně rozhodnutí je přepíše až další běh.
     */
    public function recordsPending(): bool
    {
        return $this->area->isRecords() && $this->records !== null && !$this->records->isSettled();
    }

    /** Čas posledního potvrzeného Převést. */
    public function convertedAt(): mixed
    {
        return $this->row['converted_at'] ?? null;
    }

    /**
     * Nálezy posledního běhu Převést, které plán převodu nezná (zápis,
     * který selhal; řádek, který se po zápisu stále liší) — jen dokud má
     * oblast co převádět. Jakmile cíl rozhodnutím odpovídá, už neplatí.
     *
     * @return list<array{kind: string, sourceKey: string, label: string, message: string}>
     */
    public function convertFindings(): array
    {
        return in_array($this->state, [AreaState::ToConvert, AreaState::LockedToConvert], true)
            ? AreaStore::convertFindingsOf($this->row)
            : [];
    }

    /**
     * Způsob, který pro oblast navrhuje zdroj (D82) — jen dokud se liší od
     * zvoleného; u nerozhodnuté oblasti tedy vždy, když zdroj něco navrhl.
     */
    public function proposedMode(): ?AreaMode
    {
        $proposed = AreaStore::proposedModeOf($this->row);
        return $proposed === $this->mode ? null : $proposed;
    }

    /** O co zdroj návrh způsobu opírá; prázdné bez návrhu. */
    public function proposedReason(): string
    {
        return $this->proposedMode() === null ? '' : AreaStore::proposedReasonOf($this->row);
    }

    /** Položky ve snímku, o kterých ještě není rozhodnuto. */
    public function toDecide(): int
    {
        return $this->diff?->count(AreaDiffGroup::ToDecide) ?? 0;
    }

    /**
     * Zamčená oblast, které nový snímek přinesl hodnoty k rozhodnutí —
     * zůstává hotová, přehled na ně jen upozorní (U7).
     */
    public function hasNewValues(): bool
    {
        return $this->locked && $this->toDecide() > 0;
    }
}
