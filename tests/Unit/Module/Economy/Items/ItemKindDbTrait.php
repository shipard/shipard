<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use Dibi\Connection;
use Shipard\Tests\Fixtures\Core\Database\RecordCodeDb;

/**
 * Druhy položek v paměti pro testy kódu druhu (#185 D105): odpovídá na
 * dotazy `ItemKindCodeGenerator`, `ItemKindCodeBackfill`
 * a `ItemKindDocument` nad zadanými řádky.
 */
trait ItemKindDbTrait
{
    use RecordCodeDb;

    /**
     * @param list<array<string, mixed>> $kinds řádky `economy_items_kinds`
     * @param \ArrayObject<string, mixed>|null $store úložiště, když test čte
     *        řádky po běhu zpět ({@see RecordCodeDb})
     */
    private function kindsDb(array $kinds = [], ?\ArrayObject $store = null): Connection
    {
        $store ??= new \ArrayObject();
        $store['rows'] = $kinds;
        return $this->recordCodeDb($store, 'item_type');
    }
}
