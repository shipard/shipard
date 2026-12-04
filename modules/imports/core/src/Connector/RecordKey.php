<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Klíč převoditelného záznamu zdroje a jeho skupina (#185 D116, task
 * import-records U2) — podklad pro „zmizelé“ záznamy a průběh úlohy.
 */
final readonly class RecordKey
{
    public function __construct(
        public string $key,
        public string $group,
    ) {
    }
}
