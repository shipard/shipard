<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/**
 * Stav zdroje převodu (#185 D20) — hodnoty číselníku
 * `imports.core.sourceStates`. Zamčený zdroj další snímek nepřijme.
 */
enum SourceState: string
{
    case Open = 'open';
    case Locked = 'locked';
}
