<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;

/**
 * Stav oblasti převodu (#185 D67, task U4) — **dopočítává se**, uložený je
 * jen způsob a zámek. Stav `conflict` (#225 D12, D19) má odemčená oblast,
 * kde Převést nemá co zapsat a zbývá konflikt kódu položky mapy; stav
 * `findings` oblast, které bez zápisů zbývají jen jiné nálezy. **`toConvert`
 * znamená vždy, že Převést má co zapsat** — jinak by oblast neměla tlačítko.
 * Pořadí případů je pořadí „nejhoršího“ stavu kroku:
 * čím dřív, tím dál je oblast od hotové.
 *
 * **Hotovo zamyká rozhodnutí, ne převod** (D72): zamčená oblast ze zdroje
 * je hotová, až když cíl odpovídá jejím rozhodnutím. Po přestavbě je
 * proto `lockedToConvert`, dokud ji Převést nepostaví znovu.
 */
enum AreaState: string
{
    /** Způsob není zvolený. */
    case Undecided = 'undecided';
    /** Mapa oblasti není aktuální — nejdřív Obnovit mapy. */
    case Stale = 'stale';
    /**
     * Data z jiného způsobu (D89): oblast se neplní ze zdroje, ale cílová
     * tabulka má řádky převedené z položek její mapy — změna způsobu se
     * do dat promítne až po Přestavět z rozhodnutí.
     */
    case Mismatch = 'mismatch';
    /** Položky ve snímku čekají na rozhodnutí. */
    case ToDecide = 'toDecide';
    /**
     * Převést nemá co zapsat a zbývá konflikt kódu položky mapy (#225 D12,
     * D19) — řeší ho člověk u položky, další Převést nic nezmění. Jiné
     * nálezy vedle něj na stavu nic nemění. Jen odemčená oblast s tabulkou;
     * má-li Převést co zapsat, je oblast `toConvert`.
     */
    case Conflict = 'conflict';
    /**
     * Převést nemá co zapsat, konflikt kódu oblast nemá a zbývají nálezy,
     * které převést nejdou (#225 D19): blokace konektoru, nevyřešený odkaz,
     * zmizelý závislý řádek, výchozí data, která doplnit nejdou, konflikt
     * parametru. Co s nimi, říká plán převodu oblasti.
     */
    case Findings = 'findings';
    /** Cíl neodpovídá rozhodnutím a Převést má co zapsat. */
    case ToConvert = 'toConvert';
    /** Zamčeno, ale cíl neodpovídá rozhodnutím, nebo má nálezy — Převést, nebo odemknout. */
    case LockedToConvert = 'lockedToConvert';
    /** Převedeno (nebo není co převádět) a jde zamknout. */
    case Ready = 'ready';
    /**
     * Zamčeno a převedeno — Hotovo. Oblast, která se nepřevádí (způsob
     * `skip`), je hotová i bez zámku (#225 D2): nikoho nezdrží a Hotovo se
     * u ní nenabízí.
     */
    case Done = 'done';

    /** Čím menší, tím horší. */
    public function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }

    /**
     * Způsoby, ve kterých oblast převod z mapy nestaví — řádky s původem
     * z její mapy do ní nepatří (D89). Ve způsobu „výchozí Shipardu“ jsou
     * výjimkou řádky schválených „založit“ (D91) — volající je nepočítá.
     * Nerozhodnutá oblast ne: nejdřív volba způsobu.
     */
    public static function watchesLineage(AreaMode $mode): bool
    {
        return in_array($mode, [AreaMode::Skip, AreaMode::Manual, AreaMode::Standard], true);
    }

    /**
     * @param bool $hasMap oblast má řádek mapy u otevřeného zdroje převodu;
     *        u oblasti `settings` konektor s návrhy parametrů
     * @param bool $stale mapa oblasti není aktuální; u oblasti `settings`
     *        nejdou přečíst návrhy zdroje
     * @param AreaDiff|null $diff plán převodu oblasti ve způsobu `source`
     *        a — nad schválenými „založit“ — ve způsobu `standard` (D91);
     *        ve způsobu `manual` ho má jen oblast `settings` — nerozhodnuté
     *        parametry čekají na člověka v Nastavení
     * @param StandardPlan|null $standard co oblasti chybí mimo mapu: výchozí
     *        data Shipardu a parametry podle způsobu (D84). Ve způsobu
     *        „ze zdroje“ je oblast vyrovnaná až s nimi; ve způsobu „výchozí
     *        Shipardu“ rozhodují samy
     * @param int $mapPending položky mapy ve snímku, které v oblasti
     *        plněné ručně čekají na rozhodnutí (D86): nerozhodnuté a ty se
     *        schváleným „založit“, které tam neplatí
     * @param int $lineageRows řádky cílové tabulky s původem z položek mapy
     *        oblasti (D89) — v oblasti, která se ze zdroje neplní, znamenají
     *        stav `mismatch`, i když je zamčená; ve způsobu `standard` bez
     *        řádků schválených „založit“ (D91)
     * @param int $targetMissing položky mapy schválené „zmapovat“ na cíl,
     *        který v cílové tabulce není (#195 D151, D152) — platí jen pro
     *        oblast bez plánu převodu (způsob „ručně“), s plánem se počet
     *        bere z něj. Oblast s nimi je k rozhodnutí a zamčená k převedení
     *        — ale až když Převést nemá co dělat: ve způsobu „výchozí
     *        Shipardu“ cíl „stejného kódu“ doplní výchozí data
     */
    public static function of(
        AreaMode $mode,
        bool $locked,
        bool $hasMap,
        bool $stale,
        ?AreaDiff $diff,
        ?StandardPlan $standard = null,
        int $mapPending = 0,
        int $lineageRows = 0,
        int $targetMissing = 0,
    ): self {
        if ($lineageRows > 0 && self::watchesLineage($mode)) {
            return self::Mismatch;
        }
        $filled = $standard === null || $standard->isSettled();
        // Jediný zdroj počtu položek bez cíle: plán převodu, kde ho oblast má.
        $targetMissing = $diff === null ? $targetMissing : $diff->count(AreaDiffGroup::TargetMissing);
        if ($locked) {
            // Nové položky snímku (k rozhodnutí) zamčenou oblast neotevřou.
            return match (true) {
                // Výchozí data a vlastní záznamy ze schválených „založit“ (D91).
                $mode === AreaMode::Standard => $filled && ($diff === null || $diff->isSettled()) ? self::Done : self::LockedToConvert,
                // Ručně: cíl schváleného „zmapovat“ musí existovat (#195 D152).
                $mode === AreaMode::Manual => $targetMissing > 0 ? self::LockedToConvert : self::Done,
                $mode !== AreaMode::Source => self::Done,
                !$hasMap || $stale || $diff === null => self::Stale,
                !$diff->isSettled() || !$filled => self::LockedToConvert,
                default => self::Done,
            };
        }
        return match ($mode) {
            AreaMode::Undecided => self::Undecided,
            // Vynechaná oblast je hotová bez zámku (#225 D2).
            AreaMode::Skip => self::Done,
            AreaMode::Manual => $mapPending > 0 || ($diff !== null && $diff->count(AreaDiffGroup::ToDecide) > 0) || $targetMissing > 0
                ? self::ToDecide
                : self::Ready,
            // Nejdřív Převést, pak rozhodovat: návrh „stejný kód“ potřebuje doplněné řádky.
            AreaMode::Standard => match (true) {
                $standard !== null && $standard->operations() > 0 => self::ToConvert,
                // Výchozí data doplnit nejdou (blokovaný plnič, konflikt parametru) — Převést to nezmění (D19);
                // vlastní záznamy ale zapíše, mají-li co.
                !$filled => $diff !== null && $diff->operations() > 0 ? self::ToConvert : self::Findings,
                $mapPending > 0 || ($diff !== null && $diff->count(AreaDiffGroup::ToDecide) > 0) => self::ToDecide,
                // Vlastní záznamy navíc k výchozím datům ze schválených „založit“ (D91).
                $diff !== null && $diff->operations() > 0 => self::ToConvert,
                // Cíl „stejného kódu“ nedoplnila ani výchozí data (#195 D152) — rozhodnout znovu.
                $targetMissing > 0 => self::ToDecide,
                // Konflikt kódu vlastního záznamu (#225 D12) — i vedle jiného nálezu (D19).
                $diff !== null && $diff->keyConflicts() > 0 => self::Conflict,
                $diff !== null && !$diff->isSettled() => self::Findings,
                default => self::Ready,
            },
            AreaMode::Source => match (true) {
                !$hasMap || $stale || $diff === null => self::Stale,
                $diff->count(AreaDiffGroup::ToDecide) > 0 => self::ToDecide,
                $diff->operations() > 0 || ($standard !== null && $standard->operations() > 0) => self::ToConvert,
                // Výchozí data oblasti doplnit nejdou — Převést to nezmění (D19).
                !$filled => self::Findings,
                // Schválené „zmapovat“ bez cíle (#195 D152): Převést už nemá co dělat — rozhodnout znovu.
                $targetMissing > 0 => self::ToDecide,
                // Konflikt kódu položky mapy (#225 D12): Převést ho nevyřeší — i vedle jiného nálezu (D19).
                $diff->keyConflicts() > 0 => self::Conflict,
                // Zbývají nálezy, které převést nejdou (D19).
                !$diff->isSettled() => self::Findings,
                default => self::Ready,
            },
        };
    }

    /**
     * Stav oblasti `records` (D119, task import-records U8) — bez mapy
     * a rozhodování po položkách:
     *
     * | Stav | Kdy |
     * |---|---|
     * | `undecided` | způsob není zvolený |
     * | `mismatch` | oblast se nepřevádí, ale má převedené záznamy (D89) |
     * | `done` | oblast se nepřevádí (způsob `skip`, #225 D2) — i bez zámku |
     * | `stale` | konektor záznamy nedodává, mapy odkazovaných oblastí nejsou aktuální, podklad nejde přečíst |
     * | `toConvert` | převoditelné záznamy čekají na převod, nebo mají nález |
     * | `ready` | všechny převoditelné záznamy jsou převedené nebo „nepřevádí se“ a žádný nemá nález |
     * | `done` / `lockedToConvert` | totéž u zamčené oblasti |
     *
     * @param bool $hasSource konektor zdroje záznamy oblasti dodává
     * @param bool $stale mapy odkazovaných oblastí nejsou aktuální, nebo podklad nejde přečíst
     * @param int $converted záznamy oblasti převedené do cíle — u oblasti,
     *        která se nepřevádí, znamenají stav `mismatch`
     */
    public static function ofRecords(AreaMode $mode, bool $locked, bool $hasSource, bool $stale, ?RecordsRead $records, int $converted = 0): self
    {
        if ($mode === AreaMode::Skip) {
            return $converted > 0 ? self::Mismatch : self::Done;
        }
        if ($mode !== AreaMode::Source) {
            return self::Undecided;
        }
        if (!$hasSource || $stale || $records === null) {
            return self::Stale;
        }
        if ($locked) {
            return $records->isSettled() ? self::Done : self::LockedToConvert;
        }
        return $records->isSettled() ? self::Ready : self::ToConvert;
    }
}
