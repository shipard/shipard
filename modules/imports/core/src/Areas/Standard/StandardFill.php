<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

/**
 * Plnič výchozích dat Shipardu (#185 D84, task U1) — doplní do cílového
 * zdroje dat řádky, které by mimo režim převodu založil `ds-upgrade`.
 *
 * **Volá provisionery modulů**, žádnou kopii jejich pravidel párování nemá:
 * `missing()` stojí na jejich čtecím `plan()`, `fill()` na `provision()`.
 * Řádky plniče nemají původ — patří lidem (D71) — a existující řádek plnič
 * nikdy nemění ani nemaže.
 *
 * Volá ho jen `AreaConverter` (zápis) a čtení stavu plánu; plán na něj
 * odkazuje přes `id` v registru {@see StandardFills}.
 */
interface StandardFill
{
    /**
     * Co by {@see self::fill()} doplnil — **jen čte**. Volá se při každém
     * čtení stavu plánu, proto levně: seed jednou, jeden dotaz na tabulku.
     */
    public function missing(StandardContext $context): StandardMissing;

    /**
     * Doplní chybějící řádky. Plnič, který doplnit nemůže
     * ({@see StandardMissing::$blocked}), nedělá nic.
     *
     * @return int počet doplněných řádků — tolik, kolik hlásilo `missing()`
     */
    public function fill(StandardContext $context): int;
}
