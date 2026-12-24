<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core\Defaults;

/** Odkud je kód DPH řádku s položkou — viz {@see RowVatCode}. */
enum RowVatCodeSource
{
    /** Daňová skupina položky dala kód. */
    case Group;
    /** Daňová skupina položky k datu sazby kód nemá — řádek zůstává bez kódu. */
    case GroupWithoutCode;
    /** Skupina se nepoužila — výchozí kód nabídky hlavičky. */
    case Default;
}
