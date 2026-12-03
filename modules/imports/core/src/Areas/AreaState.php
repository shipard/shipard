<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Stav oblasti převodu (#185 D67, task U4) — **dopočítává se**, uložený je
 * jen způsob a zámek. Pořadí případů je pořadí „nejhoršího“ stavu kroku:
 * čím dřív, tím dál je oblast od hotové.
 *
 * **Hotovo zamyká rozhodnutí, ne převod** (D72): zamčená oblast ze zdroje
 * je hotová, až když cíl odpovídá jejím rozhodnutím. Po Začít znovu je
 * proto `lockedToConvert`, dokud ji Převést nepostaví znovu.
 */
enum AreaState: string
{
    /** Způsob není zvolený. */
    case Undecided = 'undecided';
    /** Mapa oblasti není aktuální — nejdřív Obnovit mapy. */
    case Stale = 'stale';
    /** Položky ve snímku čekají na rozhodnutí. */
    case ToDecide = 'toDecide';
    /** Cíl neodpovídá rozhodnutím, nebo má konflikty — Převést. */
    case ToConvert = 'toConvert';
    /** Zamčeno, ale cíl neodpovídá rozhodnutím, nebo má konflikty — Převést. */
    case LockedToConvert = 'lockedToConvert';
    /** Převedeno (nebo není co převádět) a jde zamknout. */
    case Ready = 'ready';
    /** Zamčeno a převedeno — Hotovo. */
    case Done = 'done';

    /** Čím menší, tím horší. */
    public function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }

    /**
     * @param bool $hasMap oblast má řádek mapy u otevřeného zdroje převodu;
     *        u oblasti `settings` konektor s návrhy parametrů
     * @param bool $stale mapa oblasti není aktuální; u oblasti `settings`
     *        nejdou přečíst návrhy zdroje
     * @param AreaDiff|null $diff plán převodu oblasti ve způsobu `source`;
     *        ve způsobu `manual` ho má jen oblast `settings` — nerozhodnuté
     *        parametry čekají na člověka v Nastavení
     */
    public static function of(AreaMode $mode, bool $locked, bool $hasMap, bool $stale, ?AreaDiff $diff): self
    {
        if ($locked) {
            // Nové položky snímku (k rozhodnutí) zamčenou oblast neotevřou.
            return match (true) {
                $mode !== AreaMode::Source => self::Done,
                !$hasMap || $stale || $diff === null => self::Stale,
                !$diff->isSettled() => self::LockedToConvert,
                default => self::Done,
            };
        }
        return match ($mode) {
            AreaMode::Undecided => self::Undecided,
            AreaMode::Skip => self::Ready,
            AreaMode::Manual, AreaMode::Standard => $diff !== null && $diff->count(AreaDiffGroup::ToDecide) > 0 ? self::ToDecide : self::Ready,
            AreaMode::Source => match (true) {
                !$hasMap || $stale || $diff === null => self::Stale,
                $diff->count(AreaDiffGroup::ToDecide) > 0 => self::ToDecide,
                !$diff->isSettled() => self::ToConvert,
                default => self::Ready,
            },
        };
    }
}
