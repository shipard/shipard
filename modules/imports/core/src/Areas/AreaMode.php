<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Způsob plnění oblasti převodu (#185 D67, task U3) — sloupec `mode`
 * tabulky `imports_core_areas`, texty v cfgItem `imports.core.areaModes`.
 */
enum AreaMode: string
{
    /** Člověk ještě nerozhodl — oblast blokuje svůj krok. */
    case Undecided = 'undecided';
    /** Oblast se nepřevádí; jen u volitelné oblasti. Mapa má politiku `skip`. */
    case Skip = 'skip';
    /** Cílovou tabulku plní Převést podle mapy zdroje převodu. */
    case Source = 'source';
    /** Cílovou tabulku plní lidé, převodník do ní nezapisuje. */
    case Manual = 'manual';
    /**
     * Cílovou tabulku plní výchozí data Shipardu (D84) — plnič oblasti
     * (`standard` v plánu). Jen u oblasti, která plnič má.
     */
    case Standard = 'standard';

    /** Způsoby, které jde zvolit — `undecided` je jen výchozí stav. */
    public static function choices(): array
    {
        return [self::Source, self::Standard, self::Manual, self::Skip];
    }
}
