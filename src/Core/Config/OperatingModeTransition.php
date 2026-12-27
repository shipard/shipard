<?php

declare(strict_types=1);

namespace Shipard\Core\Config;

/**
 * Výsledek tabulky přechodů režimu zdroje dat
 * ({@see OperatingMode::transitionTo()}).
 */
enum OperatingModeTransition
{
    /** Zdroj dat v cílovém režimu už je. */
    case Unchanged;

    /** Přechod bez dotazu. */
    case Allowed;

    /** Od té chvíle jdou data smazat — na produkčním serveru potvrzuje člověk. */
    case NeedsConfirmation;

    /** Přechod není dovolený. */
    case Refused;
}
