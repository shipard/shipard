<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Legacy\LegacyKeyOwner;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryLegacyDb;

class LegacyKeyOwnerTest extends TestCase
{
    public function testExpectedKeysSkipTrashAndCarryRowIds(): void
    {
        $db = InMemoryLegacyDb::create();
        $live = $db->addLegacy(['source_id' => '111', 'web_id' => 'firma', 'aliases' => 'firma-old,111']);
        $db->addLegacy(['source_id' => '222', 'web_id' => 'kos', 'docState' => 90]);
        $archived = $db->addLegacy(['source_id' => '333', 'docState' => 80]);

        $keys = iterator_to_array((new LegacyKeyOwner())->expectedKeys($db), false);

        $this->assertSame([
            ['ownerId' => $live, 'kind' => 'sourceId', 'key' => '111'],
            ['ownerId' => $live, 'kind' => 'webId', 'key' => 'firma'],
            ['ownerId' => $live, 'kind' => 'alias', 'key' => 'firma-old'],
            ['ownerId' => $archived, 'kind' => 'sourceId', 'key' => '333'],
        ], $keys);
    }
}
