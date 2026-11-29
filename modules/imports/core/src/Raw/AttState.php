<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/**
 * Stav příloh snímku (#185 D28) — hodnoty číselníku `imports.core.attStates`.
 * `none` = balík seznam příloh nenesl; `unchecked` nastavuje načtení snímku,
 * `complete` / `incomplete` kontrola `raw-att-check`.
 */
enum AttState: string
{
    case None = 'none';
    case Unchecked = 'unchecked';
    case Complete = 'complete';
    case Incomplete = 'incomplete';
}
