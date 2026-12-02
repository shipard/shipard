<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Stav oblasti převodu (#185 D67, task U4) — **dopočítává se**, uložený je
 * jen způsob a zámek. Pořadí případů je pořadí „nejhoršího“ stavu kroku:
 * čím dřív, tím dál je oblast od hotové.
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
    /** Převedeno (nebo není co převádět) a jde zamknout. */
    case Ready = 'ready';
    /** Zamčeno — Hotovo. */
    case Done = 'done';

    /** Čím menší, tím horší. */
    public function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }

    /**
     * @param bool $hasMap oblast má řádek mapy u otevřeného zdroje převodu
     * @param bool $stale mapa oblasti není aktuální
     * @param AreaDiff|null $diff plán převodu oblasti ve způsobu `source`
     */
    public static function of(AreaMode $mode, bool $locked, bool $hasMap, bool $stale, ?AreaDiff $diff): self
    {
        if ($locked) {
            return self::Done;
        }
        return match ($mode) {
            AreaMode::Undecided => self::Undecided,
            AreaMode::Skip, AreaMode::Manual => self::Ready,
            AreaMode::Source => match (true) {
                !$hasMap || $stale || $diff === null => self::Stale,
                $diff->count(AreaDiffGroup::ToDecide) > 0 => self::ToDecide,
                !$diff->isSettled() => self::ToConvert,
                default => self::Ready,
            },
        };
    }
}
