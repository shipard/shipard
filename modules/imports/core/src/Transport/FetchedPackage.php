<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

/**
 * Balík stažený přenosem (#185 task U1): kde leží lokálně a pod jakým id ho
 * zná zdroj — podle něj ho přenos na zdroji uklidí.
 */
final readonly class FetchedPackage
{
    public function __construct(
        /** Id balíku na straně zdroje. */
        public string $remoteId,
        /** Lokální adresář balíku (`manifest.json`, dump, seznam příloh). */
        public string $dir,
        public int $files = 0,
        public int $bytes = 0,
    ) {
    }
}
