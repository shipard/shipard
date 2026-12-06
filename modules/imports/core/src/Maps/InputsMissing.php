<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * „Založit“ nejde schválit — položce chybí povinný vstup založení
 * (#185 D127). Hromadná schválení takovou položku přeskočí a v souhrnu
 * řeknou, kolik jich bylo a co chybí.
 */
final class InputsMissing extends DecisionRefused
{
    /** @param list<string> $columns sloupce cílové tabulky, které chybí */
    public function __construct(string $message, public readonly array $columns)
    {
        parent::__construct($message);
    }
}
