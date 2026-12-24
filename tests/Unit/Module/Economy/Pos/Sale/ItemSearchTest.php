<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\SearchCondition;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Sale\ItemSearch;
use Shipard\Module\Economy\Pos\Sale\Registers;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Tests\Unit\Module\Economy\Pos\FakeButtonAvailability;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Hledání položek na kase (#222 U25, U26): nalezené položky s cenou
 * a prodejností z `ButtonAvailability`, neprodejná s důvodem, položka bez
 * ceny prodejná, kasa bez hledání nehledá a počet dotazů nezávisí na počtu
 * výsledků. Co dotaz v databázi najde, ověřuje integrační test.
 */
class ItemSearchTest extends TestCase
{
    use PosTestSupport;

    /** @return array<int, array<string, mixed>> */
    private static function items(): array
    {
        return [
            10 => self::item(),
            11 => self::item(['code' => 'RUZNE', 'name' => 'Různé zboží', 'sales_price_with_vat' => null]),
            12 => self::item(['code' => 'STARE', 'name' => 'Staré zboží', 'docState' => 70]),
            13 => self::item(['code' => 'CAJ', 'name' => 'Čaj', 'vat_group' => 2, 'sales_price_no_vat' => '100.0000', 'sales_price_with_vat' => null, 'unit_shortcut' => 'l']),
            14 => self::item(['code' => 'BEZ', 'name' => 'Bez skupiny', 'vat_group' => null]),
        ];
    }

    private function registers(): FakeRegisters
    {
        return new FakeRegisters(registers: [
            1 => ['name' => 'Bar'],
            2 => ['name' => 'Jen tlačítka', 'allow_item_search' => 0],
            3 => ['name' => 'Koncept', 'docState' => 10],
        ]);
    }

    /**
     * @param list<int> $found id, která hledání v databázi najde
     * @param ?array<int, array<string, mixed>> $items
     */
    private function search(array $found, ?FakeButtonAvailability $availability = null, ?array $items = null, bool $vatPayer = true): FoundItemSearch
    {
        $search = new FoundItemSearch(
            null,
            $this->registers(),
            $availability ?? $this->availability($items ?? self::items(), $vatPayer),
            Texts::of($this->posConfig()),
        );
        $search->found = $found;
        return $search;
    }

    public function testFoundItemsCarryPriceUnitAndAvailability(): void
    {
        $result = $this->search([10, 13, 11])->search(1, 'ka', false);

        $this->assertFalse($result['more']);
        $this->assertSame([
            ['id' => 10, 'code' => 'KAVA', 'name' => 'Káva', 'unit' => 'ks', 'price' => 45.0, 'available' => true, 'reason' => null],
            // Cena bez DPH 100 se sníženou sazbou 12 % — kasa prodává s DPH.
            ['id' => 13, 'code' => 'CAJ', 'name' => 'Čaj', 'unit' => 'l', 'price' => 112.0, 'available' => true, 'reason' => null],
            // Položka bez ceny prodat jde — cenu zadá obsluha (U16).
            ['id' => 11, 'code' => 'RUZNE', 'name' => 'Různé zboží', 'unit' => 'ks', 'price' => null, 'available' => true, 'reason' => null],
        ], $result['items']);
    }

    public function testUnavailableItemIsReturnedWithTheReason(): void
    {
        $items = $this->search([12, 14])->search(1, 'STARE', true)['items'];

        $this->assertSame([false, false], array_column($items, 'available'));
        $this->assertSame(['položka je v archivu', 'bez daňové skupiny'], array_column($items, 'reason'));
    }

    public function testNonPayerHasTheSinglePriceOfTheItem(): void
    {
        $items = $this->search([13, 14], vatPayer: false)->search(1, 'caj', false)['items'];

        $this->assertSame([100.0, 45.0], array_column($items, 'price'));
        $this->assertSame([true, true], array_column($items, 'available'), 'neplátce daňovou skupinu neřeší');
    }

    public function testItemThatDisappearedBetweenTheQueriesIsLeftOut(): void
    {
        $items = $this->search([10, 999])->search(1, 'ka', false)['items'];

        $this->assertSame([10], array_column($items, 'id'));
    }

    public function testResultIsCutToTheLimitAndSaysThereIsMore(): void
    {
        $items = [];
        for ($id = 1; $id <= ItemSearch::LIMIT + 5; $id++) {
            $items[$id] = self::item(['code' => 'K' . $id]);
        }
        $search = $this->search(array_keys($items), items: $items);

        $result = $search->search(1, 'ka', false);

        $this->assertSame(ItemSearch::LIMIT + 1, $search->asked[0]['limit'], 'o jednu víc, aby šlo poznat, že jich je víc');
        $this->assertCount(ItemSearch::LIMIT, $result['items']);
        $this->assertTrue($result['more']);
    }

    public function testNumberOfQueriesDoesNotDependOnTheNumberOfResults(): void
    {
        $many = [];
        for ($id = 1; $id <= ItemSearch::LIMIT; $id++) {
            $many[$id] = self::item(['code' => 'K' . $id]);
        }

        $one = $this->availability([1 => self::item()]);
        $this->search([1], $one)->search(1, 'ka', false);

        $thirty = $this->availability($many);
        $result = $this->search(array_keys($many), $thirty)->search(1, 'ka', false);

        $this->assertCount(ItemSearch::LIMIT, $result['items']);
        $this->assertCount(1, $one->queries);
        $this->assertCount(1, $thirty->queries, 'položky se čtou hromadně, ne dotazem na položku');
        $this->assertCount(ItemSearch::LIMIT, $thirty->queries[0]);
    }

    public function testOnlyRegisterWithSearchSearches(): void
    {
        foreach ([2 => 'search_disabled', 3 => 'register_unavailable', 99 => 'register_unavailable'] as $register => $code) {
            $search = $this->search([10]);
            try {
                $search->search($register, 'ka', false);
                $this->fail("kasa {$register} neměla hledat");
            } catch (MiniAppInputException $e) {
                $this->assertSame([['field' => 'register', 'code' => $code]], array_map(
                    static fn (array $d): array => ['field' => $d['field'], 'code' => $d['code']],
                    $e->details,
                ));
                $this->assertSame([], $search->asked, 'do položek se kasa bez hledání nedostane');
            }
        }
        $this->assertSame('Hledání položek je na této kase vypnuté.', $this->refusal(2, 'ka', false)->details[0]['message']);
    }

    public function testSearchTextIsTrimmedAndBounded(): void
    {
        $search = $this->search([10]);
        $search->search(1, "  ka\tva \n", false);
        $search->search(1, '5', true);

        $this->assertSame([
            ['text' => 'ka va', 'exact' => false, 'limit' => ItemSearch::LIMIT + 1],
            ['text' => '5', 'exact' => true, 'limit' => ItemSearch::LIMIT + 1],
        ], $search->asked, 'čtečka smí načíst i jediný znak');

        foreach ([
            'required'  => [[null, false], ['', false], ['   ', true], [['ka'], false], [12, true]],
            'too_short' => [['k', false], [' č ', false]],
            'too_long'  => [[str_repeat('a', ItemSearch::MAX_LENGTH + 1), false], [str_repeat('1', ItemSearch::MAX_LENGTH + 1), true]],
        ] as $code => $cases) {
            foreach ($cases as [$query, $exact]) {
                $this->assertSame('q:' . $code, $this->refusalCode(1, $query, $exact), var_export($query, true));
            }
        }
        $this->assertCount(1, $this->search([10])->search(1, str_repeat('č', ItemSearch::MAX_LENGTH), false)['items'], 'délka se počítá ve znacích');
    }

    public function testTextSearchLooksIntoLiveItemsWithoutAccountingOnes(): void
    {
        [$sql, $params] = $this->capturedQuery('kav', false);

        $this->assertStringContainsString('`item_type` <> %i', $sql);
        $this->assertSame(4, substr_count($sql, 'COLLATE ' . SearchCondition::COLLATION), 'název, kód, SKU a EAN přes SearchCondition');
        $this->assertSame([2, [10, 40, 80], 'kav', 'kav', 'kav', 'kav', 'kav', 'kav', 'kav', ItemSearch::LIMIT + 1], $params);
    }

    public function testExactSearchComparesCodesAndSeesArchivedItems(): void
    {
        [$sql, $params] = $this->capturedQuery('8594000123456', true);

        $this->assertStringContainsString('(`ean` = %s OR `code` = %s OR `sku` = %s)', $sql);
        $this->assertStringNotContainsString('LIKE', $sql);
        $this->assertSame([2, [10, 40, 80, 70], '8594000123456', '8594000123456', '8594000123456', 70, ItemSearch::LIMIT + 1], $params);
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function capturedQuery(string $text, bool $exact): array
    {
        $captured = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->once())->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$params) use (&$captured): array {
                $captured = [$sql, $params];
                return [['id' => '10']];
            },
        );
        $search = new ItemSearch($db, $this->registers(), $this->availability(self::items()), Texts::of($this->posConfig()));

        $this->assertSame([10], array_column($search->search(1, $text, $exact)['items'], 'id'));
        return $captured;
    }

    private function refusal(int $register, mixed $query, bool $exact): MiniAppInputException
    {
        try {
            $this->search([10])->search($register, $query, $exact);
        } catch (MiniAppInputException $e) {
            return $e;
        }
        $this->fail('hledání mělo vstup odmítnout');
    }

    private function refusalCode(int $register, mixed $query, bool $exact): string
    {
        $detail = $this->refusal($register, $query, $exact)->details[0];
        return $detail['field'] . ':' . $detail['code'];
    }
}

/** Hledání, kterému nalezená id dává test; pamatuje si, na co se ptalo. */
final class FoundItemSearch extends ItemSearch
{
    /** @var list<int> */
    public array $found = [];
    /** @var list<array{text: string, exact: bool, limit: int}> */
    public array $asked = [];

    public function __construct(?DataSourceConnection $db, Registers $registers, ButtonAvailability $availability, Texts $texts)
    {
        parent::__construct($db, $registers, $availability, $texts);
    }

    protected function findIds(string $text, bool $exact, int $limit): array
    {
        $this->asked[] = ['text' => $text, 'exact' => $exact, 'limit' => $limit];
        return array_slice($this->found, 0, $limit);
    }
}
