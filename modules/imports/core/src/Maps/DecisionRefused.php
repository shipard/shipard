<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Rozhodnutí o položce mapy nejde provést (#185 task U7, U8) — položka není
 * ve stavu, který akce čeká, cíl neexistuje, nebo založení záznamu v cíli
 * neprošlo validací. Zpráva je v jazyce uživatele a položka zůstává beze
 * změny.
 */
final class DecisionRefused extends \RuntimeException
{
}
