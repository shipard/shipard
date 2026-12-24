<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsUpgradeCommand;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\Items\VatGroupsProvisioner;

/**
 * Jazyk výchozích dat modulů v `ds-upgrade` (#223 U28): zdroj dat bez klíče
 * `defaultLanguage` dostává názvy z provisionerů modulů i názvy druhů míst
 * v jazyce své země, ne anglicky. Kompilát je složený ze skutečných
 * definic modulů (číselník zemí, konfigurace DPH, typy míst).
 */
class DsUpgradeProvisioningLanguageTest extends TestCase
{
    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shipard_dsupg_lang_' . uniqid();
        mkdir($this->dsDir . '/config/configuration', 0755, true);

        $modules = dirname(__DIR__, 4) . '/modules';
        $items = [
            'world.base.countries' => JsoncParser::parseFile($modules . '/world/base/config/countries.jsonc'),
            'world.vat.cz'         => JsoncParser::parseFile($modules . '/world/vat/config/vat-cz.jsonc'),
            'base.places.types'    => JsoncParser::parseFile($modules . '/base/places/config/types.jsonc'),
        ];
        foreach (['cs', 'en'] as $language) {
            file_put_contents(
                $this->dsDir . '/config/configuration/compiled.' . $language . '.json',
                json_encode(['items' => ConfigLocalizer::localize($items, $language)]),
            );
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dsDir . '/config/configuration/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dsDir . '/config/configuration');
        @unlink($this->dsDir . '/config/main.json');
        rmdir($this->dsDir . '/config');
        rmdir($this->dsDir);
    }

    public function testWithoutTheKeyCzechDataSourceGetsCzechNames(): void
    {
        $dsConfig = $this->dsConfig(['country' => 'cz']);

        $names = $this->provisionedVatGroupNames($dsConfig);
        $this->assertCount(5, $names);
        $this->assertSame('Základní sazba', $names[0]);
        $this->assertSame('Snížená sazba', $names[1]);
        $this->assertSame('Mimo DPH', $names[4]);
        $this->assertSame('Budova', $this->command($dsConfig)->placeTypes($this->dsDir, $dsConfig)['building']['name']);
    }

    public function testDeclaredEnglishWinsOverTheCountry(): void
    {
        $dsConfig = $this->dsConfig(['country' => 'cz', 'defaultLanguage' => 'en']);

        $names = $this->provisionedVatGroupNames($dsConfig);
        $this->assertSame('Standard rate', $names[0]);
        $this->assertSame('Reduced rate', $names[1]);
        $this->assertSame('Building', $this->command($dsConfig)->placeTypes($this->dsDir, $dsConfig)['building']['name']);
    }

    /** Země, jejíž hlavní jazyk není jazyk rozhraní, zůstává anglicky. */
    public function testCountryWithoutInterfaceLanguageStaysEnglish(): void
    {
        $dsConfig = $this->dsConfig(['country' => 'sk']);

        $this->assertSame('Building', $this->command($dsConfig)->placeTypes($this->dsDir, $dsConfig)['building']['name']);
    }

    /** @return list<string> názvy skupin, které provisioner založil, v pořadí založení */
    private function provisionedVatGroupNames(DataSourceConfig $dsConfig): array
    {
        $names = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn(null);
        $db->method('insertRow')->willReturnCallback(
            static function (string $table, array $data) use (&$names): int {
                $names[] = (string) $data['name'];
                return count($names);
            },
        );

        $config = $this->command($dsConfig)->moduleConfig($this->dsDir, $dsConfig);
        $this->assertNotNull($config, 'kompilát v jazyce výchozích dat jde načíst');
        new VatGroupsProvisioner()->provision(new ModuleProvisionContext($db, $dsConfig, $config));

        return $names;
    }

    private function command(DataSourceConfig $dsConfig): DsUpgradeCommand
    {
        return new class ($dsConfig) extends DsUpgradeCommand {
            public function moduleConfig(string $dsDir, DataSourceConfig $dsConfig): ?ConfigRuntime
            {
                return $this->loadModuleConfig($dsDir, $dsConfig);
            }

            /** @return array<string, array<string, mixed>> */
            public function placeTypes(string $dsDir, DataSourceConfig $dsConfig): array
            {
                return $this->loadPlaceTypes($dsDir, $dsConfig);
            }
        };
    }

    /** @param array<string, mixed> $extra */
    private function dsConfig(array $extra): DataSourceConfig
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode($extra + [
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created'       => '2026-03-12T10:00:00+01:00',
        ]));
        return new DataSourceConfig($this->dsDir);
    }
}
