<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Units;

use Dibi\Connection;
use Shipard\Tests\Fixtures\Core\Database\RecordCodeDb;

/**
 * Jednotky v paměti pro testy kódu jednotky (#185 D138): odpovídá na
 * dotazy `UnitCodeGenerator`, `UnitCodeBackfill` a `UnitDocument` nad
 * zadanými řádky.
 */
trait UnitDbTrait
{
    use RecordCodeDb;

    /**
     * @param list<array<string, mixed>> $units řádky `core_units`
     * @param \ArrayObject<string, mixed>|null $store úložiště, když test čte
     *        řádky po běhu zpět ({@see RecordCodeDb})
     */
    private function unitsDb(array $units = [], ?\ArrayObject $store = null): Connection
    {
        $store ??= new \ArrayObject();
        $store['rows'] = $units;
        return $this->recordCodeDb($store, 'quantity');
    }
}
