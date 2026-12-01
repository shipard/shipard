<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

/**
 * Krok přenosu selhal (#185 task U1) — zdroj neodpověděl, stažení se
 * přerušilo, protistrana požadavek odmítla. Zpráva je věta pro člověka.
 */
final class TransportFailed extends \RuntimeException
{
}
