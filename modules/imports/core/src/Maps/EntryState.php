<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Stav položky mapy (#185 task U3) — sloupec `state`, texty a barvy
 * v cfgItem `imports.core.entryStates`.
 */
enum EntryState: string
{
    case Unmapped = 'unmapped';
    case Proposed = 'proposed';
    case Approved = 'approved';
}
