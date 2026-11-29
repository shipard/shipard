<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Load;

/**
 * Načtení snímku selhalo: nová databáze i seznam příloh jsou smazané,
 * snímek je ve stavu `failed` a předchozí aktivní snímek zůstal beze změny.
 */
final class RawLoadFailed extends \RuntimeException
{
    public function __construct(public readonly int $snapshotId, string $reason, ?\Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }
}
