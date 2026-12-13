<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\AddressKeys;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyAudit;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwners;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Core\AddressKeys\DataSourcesKeyOwner;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedKeyOwner;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedNames;
use Shipard\Module\Test\HostingKeys\FixtureKeyOwner;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryAddressKeyDb;

/**
 * Kontrola a obnova registru (#191 D29) nad in-memory registrem
 * s vlastníky jádra a fixturovým vlastníkem (`tests/Fixtures/modules/test/hostingKeys`).
 */
class AddressKeyAuditTest extends TestCase
{
    private InMemoryAddressKeyDb $db;
    private int $ds;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 6) . '/tests/Fixtures/modules/test/hostingKeys/src/FixtureKeyOwner.php';
        FixtureKeyOwner::$keys = [];
        $this->db = InMemoryAddressKeyDb::create();
        $this->ds = $this->db->addDataSource(['ds_id' => 'abcd-efgh-ijkl-mnop', 'web_id' => 'firma']);
        $this->db->addDataSource(['ds_id' => 'kkkk-kkkk-kkkk-kkkk', 'web_id' => 'kos', 'docState' => 90]);
        foreach (ReservedNames::WEB_IDS as $name) {
            $this->db->addKey('reserved', 0, 'reserved', $name);
        }
        $this->db->addKey('dataSources', $this->ds, 'dsId', 'abcd-efgh-ijkl-mnop');
        $this->db->addKey('dataSources', $this->ds, 'webId', 'firma');
    }

    private function audit(bool $withFixture = true): AddressKeyAudit
    {
        $owners = [new DataSourcesKeyOwner(), new ReservedKeyOwner()];
        if ($withFixture) {
            $owners[] = new FixtureKeyOwner();
        }
        return new AddressKeyAudit($this->db, AddressKeyOwners::of($owners), new AddressKeyRegistry($this->db));
    }

    public function testCleanRegistry(): void
    {
        $result = $this->audit()->check();

        $this->assertTrue($result->isClean());
        $this->assertSame(count(ReservedNames::WEB_IDS) + 2, $result->expected);
        $this->assertSame(['applied' => false, 'deleted' => 0, 'created' => 0, 'updated' => 0], $this->audit()->rebuild($result, true));
    }

    public function testMissingOrphanedWrongOwnerAndWrongKind(): void
    {
        FixtureKeyOwner::$keys = [
            ['ownerId' => 3, 'kind' => 'sourceId', 'key' => '12345678901234'],   // chybí
            ['ownerId' => 3, 'kind' => 'alias', 'key' => 'prevzaty'],           // drží cizí řádek → wrongOwner
            ['ownerId' => 3, 'kind' => 'sourceId', 'key' => 'druh'],            // registr má s jiným druhem
        ];
        $this->db->addKey('legacyDataSources', 9, 'alias', 'osirely');          // vlastník mimo konfiguraci
        $this->db->addKey('legacyDataSources', 9, 'alias', 'prevzaty');
        $this->db->addKey('fixture', 3, 'alias', 'druh');

        $result = $this->audit()->check();

        $this->assertFalse($result->isClean());
        $this->assertSame(['12345678901234'], array_column($result->missing, 'key'));
        $this->assertSame(['osirely'], array_column($result->orphaned, 'key'));
        $this->assertSame('prevzaty', $result->wrongOwner[0]['row']['key']);
        $this->assertSame('legacyDataSources', $result->wrongOwner[0]['row']['owner']);
        $this->assertSame('fixture', $result->wrongOwner[0]['expected']['owner']);
        $this->assertSame('druh', $result->wrongKind[0]['row']['key']);
        $this->assertSame('sourceId', $result->wrongKind[0]['expected']['kind']);
        $this->assertSame([], $result->conflicts);
        $this->assertSame(['clean', 'expected', 'missing', 'orphaned', 'wrongOwner', 'wrongKind', 'conflicts'], array_keys($result->toArray()));
    }

    public function testRebuildFixesEverythingAndDryRunWritesNothing(): void
    {
        FixtureKeyOwner::$keys = [
            ['ownerId' => 3, 'kind' => 'sourceId', 'key' => '12345678901234'],
            ['ownerId' => 3, 'kind' => 'sourceId', 'key' => 'druh'],
        ];
        $this->db->addKey('legacyDataSources', 9, 'alias', 'osirely');
        $this->db->addKey('fixture', 3, 'alias', 'druh');
        // Rezervované jméno drží cizí řádek → wrongOwner (a rezervovaný řádek chybí).
        $this->db->keys = array_filter($this->db->keys, static fn (array $r): bool => !($r['key'] === 'www' && $r['owner'] === 'reserved'));
        $this->db->addKey('fixture', 4, 'alias', 'www');

        $audit = $this->audit();
        $before = $this->db->keys;
        $this->assertSame(
            ['applied' => false, 'deleted' => 2, 'created' => 2, 'updated' => 1],
            $audit->rebuild($audit->check(), true),
        );
        $this->assertSame($before, $this->db->keys);

        $this->assertSame(
            ['applied' => true, 'deleted' => 2, 'created' => 2, 'updated' => 1],
            $audit->rebuild($audit->check()),
        );
        $after = $audit->check();
        $this->assertTrue($after->isClean(), json_encode($after->toArray()));
        $rows = array_column($this->db->keyRows(), null, 'key');
        $this->assertSame('reserved', $rows['www']['owner']);
        $this->assertSame('sourceId', $rows['druh']['kind']);
        $this->assertArrayNotHasKey('osirely', $rows);
        $this->assertSame(3, $rows['12345678901234']['owner_id']);
    }

    public function testConflictBetweenOwnersBlocksRebuild(): void
    {
        FixtureKeyOwner::$keys = [['ownerId' => 3, 'kind' => 'alias', 'key' => 'firma']];
        // Konflikt = dva řádky *chtějí* týž klíč; DS ho zároveň drží.
        $audit = new AddressKeyAudit(
            $this->db,
            AddressKeyOwners::of([new DataSourcesKeyOwner(), new FixtureKeyOwner(), new ReservedKeyOwner()]),
            new AddressKeyRegistry($this->db),
        );

        $result = $audit->check();

        $this->assertSame('firma', $result->conflicts[0]['key']);
        $this->assertSame(['dataSources', 'fixture'], array_column($result->conflicts[0]['holders'], 'owner'));
        $this->assertFalse($result->isClean());
        $before = $this->db->keys;
        $this->assertFalse($audit->rebuild($result)['applied']);
        $this->assertSame($before, $this->db->keys);
    }

    public function testKeysOfAnOwnerOutsideConfigurationAreOrphaned(): void
    {
        FixtureKeyOwner::$keys = [['ownerId' => 3, 'kind' => 'alias', 'key' => 'stary']];
        $this->db->addKey('fixture', 3, 'alias', 'stary');

        $this->assertTrue($this->audit()->check()->isClean());
        $without = $this->audit(false)->check();
        $this->assertSame(['stary'], array_column($without->orphaned, 'key'));
    }
}
