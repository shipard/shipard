<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Units;

use Dibi\Connection;
use Shipard\Core\Database\RecordCodeBackfill;

/**
 * Doplní kód (#185 D138) jednotkám, které ho nemají — pravidlem
 * {@see UnitCodeGenerator}: systémová jednotka svůj systémový kód, ostatní
 * kód ze zkratky, živé jednotky před košem.
 *
 * Volá ho `ds-upgrade` (vždy, i pod `skipProvisioning`): jednotky z doby
 * před zavedením sloupce a jednotky založené mimo `Document`. Idempotentní,
 * bez vlastní transakce ({@see RecordCodeBackfill}).
 */
final class UnitCodeBackfill
{
    public function __construct(
        private readonly Connection $db,
    ) {}

    /** @return int počet doplněných kódů */
    public function run(): int
    {
        $generator = new UnitCodeGenerator($this->db);
        return RecordCodeBackfill::run(
            $this->db,
            UnitCodeGenerator::TABLE,
            ['shortcut', 'name', 'system_code'],
            $generator->generate(...),
        );
    }
}
