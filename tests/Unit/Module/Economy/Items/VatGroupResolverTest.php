<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Items\VatGroupResolution;
use Shipard\Module\Economy\Items\VatGroupResolver;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Daňová skupina → kód DPH k zemi a datu (#223 D3, D11, D12): základní
 * skupina z konfigurace země, vlastní z řádků, meze platnosti včetně,
 * mezera bez kódu a opakovaný dotaz bez databáze.
 */
class VatGroupResolverTest extends TestCase
{
    use VatGroupsConfig;

    private const GROUPS = [
        ['id' => 1, 'name' => 'Základní sazba', 'system_code' => 'standard'],
        ['id' => 2, 'name' => 'Snížená sazba', 'system_code' => 'reduced'],
        // Vlastní skupina „Knihy“ — i v archivu dává kód dál.
        ['id' => 5, 'name' => 'Knihy', 'system_code' => null, 'docState' => 80],
        ['id' => 6, 'name' => ' ', 'system_code' => ''],
    ];

    private const ROWS = [
        ['vat_group' => 5, 'country' => 'cz', 'valid_from' => null, 'valid_to' => '2023-12-31', 'vat_code' => 'cz-311'],
        ['vat_group' => 5, 'country' => 'cz', 'valid_from' => '2024-01-01', 'valid_to' => null, 'vat_code' => 'cz-124'],
        ['vat_group' => 5, 'country' => 'sk', 'valid_from' => null, 'valid_to' => null, 'vat_code' => 'sk-1'],
        ['vat_group' => 6, 'country' => 'cz', 'valid_from' => '2020-01-01', 'valid_to' => '2020-12-31', 'vat_code' => 'cz-121'],
        ['vat_group' => 6, 'country' => 'cz', 'valid_from' => '2022-01-01', 'valid_to' => '2022-12-31', 'vat_code' => 'cz-120'],
    ];

    private function resolver(\stdClass $store): VatGroupResolver
    {
        $store->queries = 0;

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$params) use ($store): array {
                $store->queries++;
                $ids = array_map('intval', (array) $params[0]);
                $source = str_contains($sql, 'vat_group_rows') ? self::ROWS : self::GROUPS;
                $key = str_contains($sql, 'vat_group_rows') ? 'vat_group' : 'id';
                return array_values(array_filter(
                    $source,
                    static fn(array $row): bool => in_array((int) $row[$key], $ids, true),
                ));
            },
        );

        return new VatGroupResolver($db, new VatRateResolver($this->vatGroupsConfig()));
    }

    public function testBaseGroupTakesTheCodeFromCountryConfiguration(): void
    {
        $resolver = $this->resolver($store = new \stdClass());

        $this->assertSame('cz-120', $resolver->resolve(1, 'cz', '2026-12-24')->code);
        $this->assertSame('cz-121', $resolver->resolve(2, 'cz', '2014-12-31')->code);
        $this->assertSame('cz-121', $resolver->resolve(2, 'cz', '2024-01-01')->code);
        $this->assertSame(2, $store->queries, 'dotaz na skupinu, na řádky základní skupiny žádný');
    }

    public function testBaseGroupWithoutCodeOnTheDateGivesNoCode(): void
    {
        $resolver = $this->resolver(new \stdClass());

        foreach (['2015-01-01', '2023-12-31'] as $date) {
            $resolution = $resolver->resolve(2, 'cz', $date);
            $this->assertFalse($resolution->hasCode(), $date);
            $this->assertSame(VatGroupResolution::NO_CODE, $resolution->reason, 'základní sazba se nedosazuje');
        }
        $this->assertSame(VatGroupResolution::NO_CODE, $resolver->resolve(1, 'sk', '2026-01-01')->reason, 'země bez konfigurace DPH');
    }

    public function testCustomGroupTakesTheCodeFromItsRowsWithInclusiveBounds(): void
    {
        $resolver = $this->resolver(new \stdClass());

        $this->assertSame('cz-311', $resolver->resolve(5, 'cz', '2023-12-31')->code);
        $this->assertSame('cz-124', $resolver->resolve(5, 'cz', '2024-01-01')->code);
        $this->assertSame('cz-311', $resolver->resolve(5, 'cz', '1999-01-01')->code, 'prázdné od = bez omezení');
        $this->assertSame('cz-124', $resolver->resolve(5, 'CZ', '2030-06-01T10:00:00')->code, 'země malými písmeny, jen datová část');
        $this->assertSame('sk-1', $resolver->resolve(5, 'sk', '2024-01-01')->code, 'řádky jiné země se nepletou');
    }

    public function testGapBetweenRowsGivesNoCode(): void
    {
        $resolver = $this->resolver(new \stdClass());

        $this->assertSame('cz-121', $resolver->resolve(6, 'cz', '2020-12-31')->code);
        $this->assertSame(VatGroupResolution::NO_CODE, $resolver->resolve(6, 'cz', '2021-06-01')->reason);
        $this->assertSame(VatGroupResolution::NO_CODE, $resolver->resolve(6, 'cz', '2019-12-31')->reason);
        $this->assertSame(VatGroupResolution::NO_CODE, $resolver->resolve(6, 'cz', '2023-01-01')->reason);
        $this->assertSame(VatGroupResolution::NO_CODE, $resolver->resolve(6, 'de', '2020-06-01')->reason);
    }

    public function testUnknownGroupSaysSo(): void
    {
        $resolver = $this->resolver($store = new \stdClass());

        $resolution = $resolver->resolve(99, 'cz', '2026-01-01');
        $this->assertNull($resolution->code);
        $this->assertSame(VatGroupResolution::UNKNOWN_GROUP, $resolution->reason);
        $this->assertSame(VatGroupResolution::UNKNOWN_GROUP, $resolver->resolve(0, 'cz', '2026-01-01')->reason);

        $resolver->resolve(99, 'cz', '2026-01-02');
        $this->assertSame(1, $store->queries, 'neexistující skupina se nehledá podruhé');
    }

    public function testRepeatedQueryDoesNotTouchTheDatabase(): void
    {
        $resolver = $this->resolver($store = new \stdClass());

        $resolver->resolve(5, 'cz', '2023-12-31');
        $this->assertSame(2, $store->queries, 'skupina a její řádky');

        $resolver->resolve(5, 'cz', '2024-01-01');
        $resolver->resolve(5, 'sk', '2024-01-01');
        $this->assertSame(2, $store->queries);
    }

    public function testPreloadLoadsAPageOfGroupsWithTwoQueries(): void
    {
        $resolver = $this->resolver($store = new \stdClass());

        $resolver->preload([1, 2, 5, 6, 99]);
        $this->assertSame(2, $store->queries);

        foreach ([1, 2, 5, 6, 99] as $id) {
            $resolver->resolve($id, 'cz', '2024-01-01');
        }
        $resolver->preload([5, 6]);
        $this->assertSame(2, $store->queries);
    }

    /** U37: kód z jiného období skupiny × kód, který skupina nedává nikdy. */
    public function testCustomGroupGivesACodeEverInAnyPeriodOfTheCountry(): void
    {
        $resolver = $this->resolver(new \stdClass());

        $this->assertTrue($resolver->givesCodeEver(5, 'cz', 'cz-311'), 'kód období do konce roku 2023');
        $this->assertTrue($resolver->givesCodeEver(5, 'CZ', ' cz-124 '), 'kód období od roku 2024');
        $this->assertFalse($resolver->givesCodeEver(5, 'cz', 'cz-120'), 'kód, který skupina nedává');
        $this->assertFalse($resolver->givesCodeEver(5, 'cz', 'sk-1'), 'kód řádku jiné země');
        $this->assertTrue($resolver->givesCodeEver(5, 'sk', 'sk-1'));
        $this->assertFalse($resolver->givesCodeEver(5, 'de', 'cz-311'), 'země bez řádku');
        $this->assertFalse($resolver->givesCodeEver(5, 'cz', ''));
    }

    public function testBaseGroupGivesACodeEverByCountryConfiguration(): void
    {
        $resolver = $this->resolver(new \stdClass());

        $this->assertTrue($resolver->givesCodeEver(1, 'cz', 'cz-120'));
        $this->assertTrue($resolver->givesCodeEver(2, 'cz', 'cz-121'), 'i k datu, kdy skupina kód nemá');
        $this->assertFalse($resolver->givesCodeEver(2, 'cz', 'cz-120'));
        $this->assertFalse($resolver->givesCodeEver(2, 'cz', 'cz-311'));
        $this->assertFalse($resolver->givesCodeEver(1, 'sk', 'cz-120'), 'země bez konfigurace DPH');
        $this->assertFalse($resolver->givesCodeEver(99, 'cz', 'cz-120'), 'skupina, kterou číselník nezná');
    }

    public function testCodeEverAndNameWorkOverLoadedGroupsWithoutAQuery(): void
    {
        $resolver = $this->resolver($store = new \stdClass());

        $resolver->preload([1, 5, 6, 99]);
        $this->assertSame(2, $store->queries);

        $this->assertTrue($resolver->givesCodeEver(5, 'cz', 'cz-311'));
        $this->assertTrue($resolver->givesCodeEver(1, 'cz', 'cz-120'));
        $this->assertSame('Knihy', $resolver->name(5));
        $this->assertSame('Základní sazba', $resolver->name(1));
        $this->assertNull($resolver->name(6), 'prázdný název');
        $this->assertNull($resolver->name(99), 'skupina v číselníku není');
        $this->assertSame(2, $store->queries, 'žádný dotaz navíc');
    }
}
