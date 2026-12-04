<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Dibi\Connection;
use Shipard\Core\Database\RecordCodeBackfill;

/**
 * Doplní kód (#185 D105) druhům položek, které ho nemají — pravidlem
 * {@see ItemKindCodeGenerator}: systémový druh svůj systémový kód, ostatní
 * kód z názvu, živé druhy před košem.
 *
 * Volá ho `ds-upgrade` (vždy, i pod `skipProvisioning`): druhy z doby před
 * zavedením sloupce a druhy založené mimo `Document`. Idempotentní, bez
 * vlastní transakce ({@see RecordCodeBackfill}).
 */
final class ItemKindCodeBackfill
{
    public function __construct(
        private readonly Connection $db,
    ) {}

    /** @return int počet doplněných kódů */
    public function run(): int
    {
        $generator = new ItemKindCodeGenerator($this->db);
        return RecordCodeBackfill::run(
            $this->db,
            ItemKindCodeGenerator::TABLE,
            ['name', 'system_code'],
            $generator->generate(...),
        );
    }
}
