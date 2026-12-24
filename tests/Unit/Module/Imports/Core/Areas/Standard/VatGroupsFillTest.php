<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Standard;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\Standard\StandardContext;
use Shipard\Module\Imports\Core\Areas\Standard\StandardKeys;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Areas\Standard\VatGroupsFill;

/**
 * Plnič `vatGroups` (#223 U34, U35) nad `VatGroupsProvisioner`: `missing()`
 * jen čte a hlásí totéž, co `fill()` doplní. Kompilát je složený ze
 * skutečné konfigurace DPH — pět základních skupin Česka — a čte se
 * v jazyce výchozích dat zdroje dat, jako v `ds-upgrade`.
 */
final class VatGroupsFillTest extends TestCase
{
    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_test_vatgroups_' . uniqid();
        mkdir($this->dsDir . '/config/configuration', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (['cs', 'en'] as $language) {
            @unlink($this->compiledFile($language));
        }
        @unlink($this->dsDir . '/config/main.json');
        @rmdir($this->dsDir . '/config/configuration');
        @rmdir($this->dsDir . '/config');
        @rmdir($this->dsDir);
    }

    private function compiledFile(string $language): string
    {
        return $this->dsDir . '/config/configuration/compiled.' . $language . '.json';
    }

    /** Zkompiluje číselník zemí a konfiguraci DPH Česka ze skutečných definic modulů. */
    private function compile(string ...$languages): void
    {
        $modules = dirname(__DIR__, 7) . '/modules';
        $items = [
            'world.base.countries' => JsoncParser::parseFile($modules . '/world/base/config/countries.jsonc'),
            'world.vat.cz'         => JsoncParser::parseFile($modules . '/world/vat/config/vat-cz.jsonc'),
        ];
        foreach ($languages as $language) {
            file_put_contents(
                $this->compiledFile($language),
                json_encode(['items' => ConfigLocalizer::localize($items, $language)]),
            );
        }
    }

    /**
     * Spojení nad skupinami v `$store`: provisioner hledá řádek podle
     * systémového kódu nebo kódu a vkládá chybějící.
     *
     * @param \ArrayObject<string, mixed> $store
     * @param list<array<string, mixed>> $existing
     */
    private function db(\ArrayObject $store, array $existing = []): DataSourceConnection
    {
        $store['rows'] = $existing;
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(static function (string $sql, mixed ...$params) use ($store): ?array {
            foreach ($store['rows'] as $row) {
                if (($row['system_code'] ?? null) === $params[0] || ($row['code'] ?? null) === $params[0]) {
                    return ['id' => $row['id']];
                }
            }
            return null;
        });
        $db->method('insertRow')->willReturnCallback(static function (string $table, array $data) use ($store): int {
            $id = count($store['rows']) + 1;
            $store['rows'] = [...$store['rows'], ['id' => $id, '_table' => $table] + $data];
            return $id;
        });
        return $db;
    }

    public function testFillCreatesTheFiveBaseGroupsAndTheSecondRunNothing(): void
    {
        $this->compile('cs');
        $store = new \ArrayObject();
        $context = new StandardContext($this->db($store), null, $this->dsDir, 'cs', 'cz');
        $fill = new VatGroupsFill();
        $codes = ['standard', 'reduced', 'exemptWithCredit', 'exempt', 'outOfScope'];

        $missing = $fill->missing($context);
        $this->assertSame([null, 5, $codes], [$missing->blocked, $missing->count, $missing->keys]);
        $this->assertSame([], $store['rows'], 'missing() jen čte');

        $this->assertSame(5, $fill->fill($context));
        $this->assertTrue($fill->missing($context)->isSettled());
        $this->assertSame(0, $fill->fill($context), 'druhý běh nic');

        $this->assertSame($codes, array_column($store['rows'], 'system_code'));
        $this->assertSame($codes, array_column($store['rows'], 'code'), 'kód = systémový kód — na něj odkazují položky');
        $this->assertSame(
            ['economy_items_vat_groups', 'Mimo DPH', 50, 40],
            [$store['rows'][4]['_table'], $store['rows'][4]['name'], $store['rows'][4]['sort_order'], $store['rows'][4]['docState']],
        );
        $this->assertArrayNotHasKey('source_kind', $store['rows'][0], 'řádky plniče nemají původ');
    }

    public function testExistingGroupsAreNeitherChangedNorDuplicated(): void
    {
        $this->compile('cs');
        $store = new \ArrayObject();
        $context = new StandardContext(
            $this->db($store, [
                // Archivovaná základní skupina nechybí; vlastní skupina drží kód `exempt`.
                ['id' => 1, 'name' => 'Základní', 'code' => 'standard', 'system_code' => 'standard', 'docState' => 70],
                ['id' => 2, 'name' => 'Moje osvobozené', 'code' => 'exempt', 'system_code' => null, 'docState' => 40],
            ]),
            null,
            $this->dsDir,
            'cs',
            'cz',
        );
        $fill = new VatGroupsFill();

        $this->assertSame(['reduced', 'exemptWithCredit', 'outOfScope'], $fill->missing($context)->keys);
        $this->assertSame(3, $fill->fill($context));
        $this->assertSame([70, 'Moje osvobozené'], [$store['rows'][0]['docState'], $store['rows'][1]['name']]);
    }

    public function testGroupsAreNamedInTheLanguageOfDefaultData(): void
    {
        $this->compile('cs', 'en');
        $store = new \ArrayObject();
        $this->assertSame(5, new VatGroupsFill()->fill(new StandardContext($this->db($store), null, $this->dsDir, 'en', 'cz')));
        $this->assertSame('Outside the scope of VAT', $store['rows'][4]['name']);
    }

    public function testContextOfADataSourceTakesTheLanguageOfDsUpgrade(): void
    {
        // #223 U35: český zdroj dat bez `defaultLanguage` má jazyk rozhraní `en`,
        // ale výchozí data česky — plnič zakládá totéž co `ds-upgrade`.
        $this->compile('cs', 'en');
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created'       => '2026-03-12T10:00:00+01:00',
        ]));
        $dsConfig = new DataSourceConfig($this->dsDir);
        $this->assertSame('en', $dsConfig->getDefaultLanguage());

        $store = new \ArrayObject();
        $context = StandardContext::forDataSource($this->db($store), $dsConfig);
        $this->assertSame(['cs', 'cz'], [$context->dataSourceLanguage, $context->country]);

        $this->assertSame(5, new VatGroupsFill()->fill($context));
        $this->assertSame(
            ['Základní sazba', 'Mimo DPH'],
            [$store['rows'][0]['name'], $store['rows'][4]['name']],
        );
    }

    public function testCountryWithoutVatConfigurationHasNothingToFill(): void
    {
        $this->compile('cs');
        $store = new \ArrayObject();
        $context = new StandardContext($this->db($store), null, $this->dsDir, 'cs', 'sk');
        $fill = new VatGroupsFill();

        $this->assertTrue($fill->missing($context)->isSettled(), 'země bez skupin — oblast je vyrovnaná');
        $this->assertSame(0, $fill->fill($context));
    }

    public function testWithoutTheConfigurationOrTheCountryTheFillIsBlocked(): void
    {
        $store = new \ArrayObject();
        $fill = new VatGroupsFill();
        $blocked = function (string $case, StandardContext $context) use ($fill): void {
            $this->assertSame(StandardMissing::BLOCKED_NO_SEED, $fill->missing($context)->blocked, $case);
            $this->assertSame(0, $fill->fill($context), $case);
        };

        $blocked('kontext bez adresáře', new StandardContext($this->db($store), country: 'cz'));
        $blocked('konfigurace není zkompilovaná', new StandardContext($this->db($store), null, $this->dsDir, 'cs', 'cz'));

        $this->compile('cs');
        $blocked('kontext bez země', new StandardContext($this->db($store), null, $this->dsDir));
        $blocked('konfigurace jen v jiném jazyce', new StandardContext($this->db($store), null, $this->dsDir, 'en', 'cz'));
        $this->assertSame([], $store['rows']);
    }

    public function testOwnConfigurationReplacesTheOneOfTheDataSource(): void
    {
        $this->compile('en');
        $store = new \ArrayObject();
        $fill = new VatGroupsFill(ConfigRuntime::load($this->dsDir, 'en'));

        $this->assertCount(5, $fill->missing(new StandardContext($this->db($store), country: 'cz'))->keys);
    }

    public function testFillGivesNoKeysOfDefaultData(): void
    {
        // Oblast Daňové skupiny mapu nemá — klíče výchozích dat nikdo nečte.
        $this->assertNotInstanceOf(StandardKeys::class, new VatGroupsFill());
    }
}
