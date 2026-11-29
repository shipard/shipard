<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Politika mapy pro hodnoty bez schváleného cíle (#185 D33, task U3) —
 * sloupec `policy` tabulky `imports_core_maps`, texty v cfgItem
 * `imports.core.mapPolicies`. Rozhoduje člověk; obnova map ji nemění.
 */
enum MapPolicy: string
{
    /** Nezmapovaná hodnota se nepřevede a jde do protokolu. */
    case Block = 'block';
    /** Mapa se nepřevádí vůbec („dimenzi nepoužívat“). */
    case Skip = 'skip';
    /** Nezmapovaná hodnota jde na výchozí cíl mapy. */
    case DefaultTarget = 'default';
    /** Stejný kód, pokud v cíli existuje. */
    case Same = 'same';

    /** Tvoří obnova u mapy návrhy? U nepřeváděné mapy ne. */
    public function proposes(): bool
    {
        return $this !== self::Skip;
    }
}
