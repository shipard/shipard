<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/** Zdroj převodu neexistuje nebo nemá aktivní snímek — není z čeho číst. */
final class RawSnapshotUnavailable extends \RuntimeException
{
}
