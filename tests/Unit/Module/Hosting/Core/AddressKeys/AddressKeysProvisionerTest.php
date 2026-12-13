<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\AddressKeys;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeysProvisioner;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedNames;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryAddressKeyDb;

class AddressKeysProvisionerTest extends TestCase
{
    private InMemoryAddressKeyDb $db;

    protected function setUp(): void
    {
        $this->db = InMemoryAddressKeyDb::create();
    }

    /** @return array<string, array{created: int, existing: int}> */
    private function provision(): array
    {
        $context = new ModuleProvisionContext($this->db, $this->createMock(DataSourceConfig::class), null);
        return new AddressKeysProvisioner()->provision($context);
    }

    public function testFirstRunTakesOverReservedNamesAndDataSourceKeys(): void
    {
        $live = $this->db->addDataSource(['ds_id' => 'abcd-efgh-ijkl-mnop', 'web_id' => 'Firma']);
        $this->db->addDataSource(['ds_id' => 'aaaa-bbbb-cccc-dddd', 'web_id' => null]);
        $this->db->addDataSource(['ds_id' => 'kkkk-kkkk-kkkk-kkkk', 'web_id' => 'kos', 'docState' => 90]);

        $result = $this->provision();

        $reserved = count(ReservedNames::WEB_IDS);
        $this->assertSame([
            'data source address keys' => ['created' => 3, 'existing' => 0],
            'reserved address keys' => ['created' => $reserved, 'existing' => 0],
        ], $result);
        $rows = array_column($this->db->keyRows(), null, 'key');
        $this->assertSame(['kind' => 'webId', 'owner' => 'dataSources', 'owner_id' => $live], array_intersect_key($rows['firma'], ['kind' => 1, 'owner' => 1, 'owner_id' => 1]));
        $this->assertArrayNotHasKey('kos', $rows);
        $this->assertArrayNotHasKey('kkkk-kkkk-kkkk-kkkk', $rows);

        // Druhý běh nic nezaloží.
        $this->assertSame([
            'data source address keys' => ['created' => 0, 'existing' => 3],
            'reserved address keys' => ['created' => 0, 'existing' => $reserved],
        ], $this->provision());
    }

    public function testReservedNameHeldByADataSourceIsLeftAlone(): void
    {
        $this->db->addDataSource(['ds_id' => 'abcd-efgh-ijkl-mnop', 'web_id' => 'home']);

        $result = $this->provision();

        $this->assertSame(['created' => count(ReservedNames::WEB_IDS) - 1, 'existing' => 1], $result['reserved address keys']);
        $this->assertSame('dataSources', array_column($this->db->keyRows(), null, 'key')['home']['owner']);
    }

    public function testDataSourceKeyHeldByAnotherRowFailsTheUpgrade(): void
    {
        $this->db->addDataSource(['ds_id' => 'abcd-efgh-ijkl-mnop', 'web_id' => 'firma']);
        $this->db->addKey('legacyDataSources', 5, 'alias', 'firma');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("'firma' of data source row 1 is held by legacyDataSources row 5");
        $this->provision();
    }
}
