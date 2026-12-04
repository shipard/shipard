<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

/**
 * Kdy systémový druh seedu v tabulce „chybí“ (#185 D108) — režim
 * {@see ItemKindsProvisioner}.
 */
enum ItemKindsRule
{
    /**
     * Chybí, když ho nedrží řádek se stejným systémovým kódem ani kódem
     * **a zároveň** jeho typ položky nemá žádný druh mimo koš. Pravidlo
     * `ds-upgrade`: zdroj dat s druhy na míru (převedenými ze zdroje)
     * nedostane vedle nich druh stejného významu.
     */
    case ByType;

    /**
     * Chybí, když ho nedrží řádek se stejným systémovým kódem ani kódem.
     * Pravidlo plniče převodu „výchozí Shipardu“: systémové druhy vzniknou
     * vždy, vedou na ně návrhy map.
     */
    case ByCode;
}
