<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Kdo se služby {@see DataSourceAddons} ptá (#216 D5).
 *
 *  - `App` — stránka Doplňky: `AddonsController` a `shpd-ds ds-module`
 *    spuštěný stránkou (`--change=<id>`). Modul s `offer: none`
 *    ({@see AddonOffer}) tudy měnit nejde a vypnutý se nenabízí;
 *  - `Console` — `shpd-ds ds-module` z konzole (správce serveru, agent
 *    hostingu): pole `offer` ho neomezuje.
 *
 * Ostatní pravidla (druh modulu, politika serveru, předpoklad) platí pro oba
 * kanály stejně.
 */
enum AddonChannel
{
    case App;
    case Console;
}
