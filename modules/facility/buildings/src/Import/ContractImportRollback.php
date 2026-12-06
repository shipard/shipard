<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings\Import;

/**
 * Vrácení transakce aplikátoru bez chyby: kontrola bez zápisu a neúspěšný
 * výsledek nesmí nic nechat. `NestedTransaction` vrací práci jen výjimkou —
 * tahle nese výsledek ven a {@see ContractImportApplier} ji hned chytá.
 *
 * @internal
 */
final class ContractImportRollback extends \RuntimeException
{
    public function __construct(public readonly ContractImportResult $result)
    {
        parent::__construct('Contract import rolled back.');
    }
}
