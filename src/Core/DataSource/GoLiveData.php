<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

/** Co se při přechodu do ostrého provozu stane s daty (#56 D13, U10). */
enum GoLiveData: string
{
    /** Data zůstanou. */
    case Keep = 'keep';
    /** Zdroj dat začne ostrý provoz prázdný — reset včetně nastavení firmy (U18). */
    case Empty = 'empty';
}
