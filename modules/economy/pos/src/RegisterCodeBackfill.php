<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Dibi\Connection;
use Shipard\Core\Database\RecordCodeBackfill;

/**
 * Doplní kód (#224 U1) kasám, které ho nemají — pravidlem
 * {@see RegisterCodeGenerator}: kód z názvu, živé kasy před košem.
 *
 * Volá ho provisioner doplňku ({@see RegisterCodeProvisioner}) při
 * `ds-upgrade`: kasy z doby před zavedením sloupce a kasy založené mimo
 * `Document`. Idempotentní, bez vlastní transakce
 * ({@see RecordCodeBackfill}).
 */
final class RegisterCodeBackfill
{
    public function __construct(
        private readonly Connection $db,
    ) {}

    /** @return int počet doplněných kódů */
    public function run(): int
    {
        $generator = new RegisterCodeGenerator($this->db);
        return RecordCodeBackfill::run(
            $this->db,
            RegisterCodeGenerator::TABLE,
            ['name'],
            $generator->generate(...),
        );
    }
}
