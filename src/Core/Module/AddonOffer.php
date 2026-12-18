<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Jak se modul nabízí správci zdroje dat — pole `offer` v `module.jsonc`
 * (#216 D4, D5). Smí ho mít doplněk a modul z dalšího kořene.
 *
 *  - `Enable` (výchozí) — správce zdroje dat ho zapíná a vypíná na stránce
 *    Doplňky;
 *  - `None` — jen konzole: stránka Doplňky ho vypnutý neukáže, zapnutý ukáže
 *    bez tlačítek jako spravovaný správcem serveru.
 *
 * Hodnota `request` (doplněk na žádost, D7) je rezervovaná —
 * {@see ModuleDefinition::fromArray()} ji odmítne. Uplatnění je jen
 * v {@see DataSourceAddons} podle kanálu volajícího ({@see AddonChannel}).
 */
enum AddonOffer: string
{
    case Enable = 'enable';
    case None = 'none';
}
