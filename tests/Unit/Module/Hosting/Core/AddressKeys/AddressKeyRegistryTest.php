<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\AddressKeys;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Core\AddressKeys\KeyCollision;
use Shipard\Module\Hosting\Core\AddressKeys\KeyTakenException;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryAddressKeyDb;

class AddressKeyRegistryTest extends TestCase
{
    private InMemoryAddressKeyDb $db;
    private AddressKeyRegistry $registry;

    protected function setUp(): void
    {
        $this->db = InMemoryAddressKeyDb::create();
        $this->registry = new AddressKeyRegistry($this->db);
        $this->db->addKey('reserved', 0, 'reserved', 'www');
        $this->db->addKey('dataSources', 7, 'dsId', 'abcd-efgh-ijkl-mnop');
        $this->db->addKey('dataSources', 7, 'webId', 'firma');
    }

    public function testCollisionsSkipOwnRowAndKeepRequestedOrder(): void
    {
        $collisions = $this->registry->collisions('legacyDataSources', 3, ['volne', 'firma', 'www', 'firma', '']);

        $this->assertCount(2, $collisions);
        $this->assertContainsOnlyInstancesOf(KeyCollision::class, $collisions);
        $this->assertSame(['firma', 'www'], array_map(static fn (KeyCollision $c): string => $c->key, $collisions));
        $this->assertSame('dataSources', $collisions[0]->owner);
        $this->assertSame(7, $collisions[0]->ownerId);
        $this->assertSame('webId', $collisions[0]->kind);
        $this->assertFalse($collisions[0]->isReserved());
        $this->assertTrue($collisions[1]->isReserved());

        $this->assertSame([], $this->registry->collisions('dataSources', 7, ['firma', 'abcd-efgh-ijkl-mnop']));
        $this->assertSame([], $this->registry->collisions('dataSources', 7, []));
    }

    public function testReplaceAddsRemovesAndRetypesOnlyWhatChanged(): void
    {
        $this->registry->replace('dataSources', 7, [
            ['kind' => 'dsId', 'key' => 'abcd-efgh-ijkl-mnop'],
            ['kind' => 'webId', 'key' => 'nova'],
        ]);

        $this->assertSame([
            ['key' => 'abcd-efgh-ijkl-mnop', 'kind' => 'dsId', 'owner' => 'dataSources', 'owner_id' => 7],
            ['key' => 'nova', 'kind' => 'webId', 'owner' => 'dataSources', 'owner_id' => 7],
            ['key' => 'www', 'kind' => 'reserved', 'owner' => 'reserved', 'owner_id' => 0],
        ], $this->db->keyRows());

        // Stejný klíč, jiný druh → jen update; opakování beze změny.
        $this->registry->replace('dataSources', 7, [
            ['kind' => 'dsId', 'key' => 'abcd-efgh-ijkl-mnop'],
            ['kind' => 'alias', 'key' => 'nova'],
        ]);
        $before = $this->db->keys;
        $this->registry->replace('dataSources', 7, [
            ['kind' => 'dsId', 'key' => 'abcd-efgh-ijkl-mnop'],
            ['kind' => 'alias', 'key' => 'nova'],
        ]);
        $this->assertSame($before, $this->db->keys);
        $this->assertSame('alias', $this->db->keyRows()[1]['kind']);
    }

    public function testReplaceKeepsNumericKeysAsStrings(): void
    {
        // gid starého systému z číslic je jako klíč pole int — do registru jde řetězec.
        $this->registry->replace('legacyDataSources', 3, [['kind' => 'sourceId', 'key' => '12345678901234'], ['kind' => 'alias', 'key' => '777']]);

        $rows = array_values(array_filter($this->db->keyRows(), static fn (array $r): bool => $r['owner'] === 'legacyDataSources'));
        $this->assertSame(['12345678901234', '777'], array_column($rows, 'key'));
    }

    public function testReplaceWithTakenKeyThrows(): void
    {
        $this->expectException(KeyTakenException::class);
        $this->expectExceptionMessage("'www'");
        $this->registry->replace('dataSources', 7, [['kind' => 'webId', 'key' => 'www']]);
    }

    public function testReleaseRemovesAllKeysOfTheRow(): void
    {
        $this->registry->release('dataSources', 7);

        $this->assertSame(['www'], array_column($this->db->keyRows(), 'key'));
    }

    public function testClaimOutcomes(): void
    {
        $this->assertSame('created', $this->registry->claim('reserved', 0, 'reserved', 'hq'));
        $this->assertSame('existing', $this->registry->claim('reserved', 0, 'reserved', 'hq'));
        $this->assertSame('taken', $this->registry->claim('reserved', 0, 'reserved', 'firma'));
        $this->assertSame('existing', $this->registry->claim('dataSources', 7, 'alias', 'firma'));
        $this->assertSame('alias', $this->registry->collisions('x', 0, ['firma'])[0]->kind);
        $this->assertCount(4, $this->db->keys);
    }

    public function testRowsAreOrderedByOwnerRowAndKey(): void
    {
        $this->assertSame(
            ['abcd-efgh-ijkl-mnop', 'firma', 'www'],
            array_column($this->registry->rows(), 'key'),
        );
        $this->assertSame(['id', 'key', 'kind', 'owner', 'owner_id'], array_keys($this->registry->rows()[0]));
    }
}
