<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Module\Economy\Items\VatGroupsProvisioner;

/**
 * Základní daňové skupiny (#223 U4, U10): řádek na skupinu z konfigurace
 * země zdroje dat, druhý běh nic, skupina v koši se nevrací, obsazený kód
 * se nepřepisuje, země bez konfigurace DPH a režim převodu nezaloží nic.
 */
class VatGroupsProvisionerTest extends TestCase
{
    use VatGroupsConfig;

    /**
     * @param list<array<string, mixed>> $rows výchozí obsah tabulky
     * @param array<string, array<string, mixed>> $extraGroups základní skupiny konfigurace navíc
     */
    private function context(
        \stdClass $store,
        array $rows = [],
        string $country = 'cz',
        ProvisioningMode $mode = ProvisioningMode::Standard,
        bool $withConfig = true,
        array $extraGroups = [],
    ): ModuleProvisionContext {
        $store->rows = $rows;

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(
            static function (string $sql, mixed ...$params) use ($store): ?array {
                // Kolace sloupců velikost písmen nerozlišuje; stav řádku se nečte.
                $key = strtolower((string) $params[0]);
                foreach ($store->rows as $row) {
                    if (strtolower((string) ($row['system_code'] ?? '')) === $key
                        || strtolower((string) ($row['code'] ?? '')) === $key
                    ) {
                        return ['id' => $row['id']];
                    }
                }
                return null;
            },
        );
        $db->method('insertRow')->willReturnCallback(
            static function (string $table, array $data) use ($store): int {
                $id = count($store->rows) + 1;
                $store->rows[] = ['id' => $id, '_table' => $table] + $data;
                return $id;
            },
        );

        $dsConfig = $this->createMock(DataSourceConfig::class);
        $dsConfig->method('getCountry')->willReturn($country);
        $dsConfig->method('provisioningMode')->willReturn($mode);

        return new ModuleProvisionContext($db, $dsConfig, $withConfig ? $this->vatGroupsConfig([], $extraGroups) : null);
    }

    public function testEmptyTableGetsEveryBaseGroupOfTheCountry(): void
    {
        $store = new \stdClass();
        $result = new VatGroupsProvisioner()->provision($this->context($store));

        $this->assertSame(['item VAT groups' => ['created' => 2, 'existing' => 0]], $result);
        $this->assertSame(
            [
                [
                    'id' => 1, '_table' => 'economy_items_vat_groups', 'name' => 'Základní',
                    'code' => 'standard', 'system_code' => 'standard', 'sort_order' => 10,
                    'docState' => 40, 'docStateMain' => 3,
                ],
                [
                    'id' => 2, '_table' => 'economy_items_vat_groups', 'name' => 'Snížená',
                    'code' => 'reduced', 'system_code' => 'reduced', 'sort_order' => 20,
                    'docState' => 40, 'docStateMain' => 3,
                ],
            ],
            $store->rows,
        );
    }

    public function testSecondRunChangesNothing(): void
    {
        $store = new \stdClass();
        $provisioner = new VatGroupsProvisioner();
        $provisioner->provision($this->context($store));
        $before = $store->rows;

        $result = $provisioner->provision($this->context($store, $before));

        $this->assertSame(['item VAT groups' => ['created' => 0, 'existing' => 2]], $result);
        $this->assertSame($before, $store->rows);
    }

    public function testGroupInTrashOrArchiveIsNotCreatedAgain(): void
    {
        $store = new \stdClass();
        $rows = [
            ['id' => 1, 'name' => 'Přejmenovaná', 'code' => 'standard', 'system_code' => 'standard', 'docState' => 80],
            ['id' => 2, 'name' => 'Snížená', 'code' => 'reduced', 'system_code' => 'reduced', 'docState' => 90],
        ];

        $result = new VatGroupsProvisioner()->provision($this->context($store, $rows));

        $this->assertSame(['item VAT groups' => ['created' => 0, 'existing' => 2]], $result);
        $this->assertSame($rows, $store->rows, 'existující řádek se nemění');
    }

    public function testCodeHeldByACustomGroupIsNotTakenOver(): void
    {
        $store = new \stdClass();
        $rows = [['id' => 1, 'name' => 'Moje snížená', 'code' => 'Reduced', 'system_code' => null, 'docState' => 40]];

        $result = new VatGroupsProvisioner()->provision($this->context($store, $rows));

        $this->assertSame(['item VAT groups' => ['created' => 1, 'existing' => 1]], $result);
        $this->assertSame(['Reduced', 'standard'], array_column($store->rows, 'code'));
        $this->assertNull($store->rows[0]['system_code'], 'vlastní skupina zůstává vlastní');
    }

    public function testGroupAddedToConfigurationIsAppendedAfterTheExistingOnes(): void
    {
        // #223 D13: zdroj dat se staršími základními skupinami dostane při
        // dalším `ds-upgrade` jen tu novou — s pořadím za ostatními.
        $store = new \stdClass();
        $rows = [
            ['id' => 1, 'name' => 'Základní', 'code' => 'standard', 'system_code' => 'standard', 'sort_order' => 10, 'docState' => 40],
            ['id' => 2, 'name' => 'Moje snížená', 'code' => 'reduced', 'system_code' => 'reduced', 'sort_order' => 20, 'docState' => 70],
        ];
        $extra = ['outOfScope' => ['name' => 'Mimo DPH', 'codes' => [['code' => 'cz-000']]]];

        $result = new VatGroupsProvisioner()->provision($this->context($store, $rows, extraGroups: $extra));

        $this->assertSame(['item VAT groups' => ['created' => 1, 'existing' => 2]], $result);
        $this->assertSame([$rows[0], $rows[1]], array_slice($store->rows, 0, 2), 'existující řádky se nemění');
        $this->assertSame(
            [
                'id' => 3, '_table' => 'economy_items_vat_groups', 'name' => 'Mimo DPH',
                'code' => 'outOfScope', 'system_code' => 'outOfScope', 'sort_order' => 30,
                'docState' => 40, 'docStateMain' => 3,
            ],
            $store->rows[2],
        );
    }

    public function testCountryWithoutVatConfigurationCreatesNothing(): void
    {
        $store = new \stdClass();
        $result = new VatGroupsProvisioner()->provision($this->context($store, country: 'sk'));

        $this->assertSame(['item VAT groups' => ['created' => 0, 'existing' => 0]], $result);
        $this->assertSame([], $store->rows);
    }

    public function testConversionModeCreatesNothing(): void
    {
        $store = new \stdClass();
        $result = new VatGroupsProvisioner()->provision(
            $this->context($store, mode: ProvisioningMode::Conversion),
        );

        $this->assertSame(['item VAT groups' => ['created' => 0, 'existing' => 0]], $result);
        $this->assertSame([], $store->rows);
    }

    public function testPlanNamesTheMissingGroupsAndCreateIgnoresTheMode(): void
    {
        // #223 U34: plnič převodu volá plán a založení přímo — tatáž pravidla
        // (obsazený kód, skupina v koši), jen bez ohledu na režim zdroje dat.
        $store = new \stdClass();
        $context = $this->context($store, [
            ['id' => 1, 'code' => 'reduced', 'system_code' => null, 'docState' => 40],
        ], mode: ProvisioningMode::Conversion, extraGroups: ['zero' => ['name' => 'Nulová', 'codes' => [['code' => 'cz-124']]]]);
        $config = $this->vatGroupsConfig([], ['zero' => ['name' => 'Nulová', 'codes' => [['code' => 'cz-124']]]]);
        $provisioner = new VatGroupsProvisioner();

        $this->assertSame(['standard', 'zero'], $provisioner->plan($context->db, $config, 'cz'));
        $this->assertCount(1, $store->rows, 'plán jen čte');
        $this->assertSame([], $provisioner->plan($context->db, $config, 'sk'), 'země bez konfigurace DPH');

        $this->assertSame(['created' => 2, 'existing' => 1], $provisioner->create($context->db, $config, 'cz'));
        $this->assertSame(
            [['standard', 10], ['zero', 30]],
            array_map(static fn(array $r): array => [$r['system_code'], $r['sort_order']], array_slice($store->rows, 1)),
        );
        $this->assertSame([], $provisioner->plan($context->db, $config, 'cz'));
        $this->assertSame(['created' => 0, 'existing' => 3], $provisioner->create($context->db, $config, 'cz'), 'druhý běh nic');
    }

    public function testLegacyImportStillGetsTheBaseGroups(): void
    {
        $store = new \stdClass();
        $result = new VatGroupsProvisioner()->provision(
            $this->context($store, mode: ProvisioningMode::LegacyImport),
        );

        $this->assertSame(2, $result['item VAT groups']['created']);
    }

    public function testMissingCompiledConfigurationCreatesNothing(): void
    {
        $store = new \stdClass();
        $result = new VatGroupsProvisioner()->provision($this->context($store, withConfig: false));

        $this->assertSame(['item VAT groups' => ['created' => 0, 'existing' => 0]], $result);
    }
}
