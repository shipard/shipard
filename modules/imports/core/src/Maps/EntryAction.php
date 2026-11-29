<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Co se s hodnotou zdroje stane (#185 task U3) — sloupec `action` položky
 * mapy, texty v cfgItem `imports.core.entryActions`.
 */
enum EntryAction: string
{
    /** Převést na cíl z `target_ref`. */
    case Map = 'map';
    /** Po schválení založit záznam v cíli a namapovat na něj (D35). */
    case Create = 'create';
    /** Nepřevádět. */
    case Skip = 'skip';
}
