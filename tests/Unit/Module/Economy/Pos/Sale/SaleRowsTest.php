<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\Sale\SaleRows;
use Shipard\Module\Economy\Pos\Sale\SaleRowsResult;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Tests\Unit\Module\Economy\Pos\FakeButtonAvailability;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Řádky prodeje (#222 U16, U19, U20): cenu určuje server, cenu od obsluhy
 * bere jen kde smí, známý řádek si cenu a text drží, množství má meze.
 */
class SaleRowsTest extends TestCase
{
    use PosTestSupport;

    private const array BUTTONS = [
        1 => ['item' => 10, 'label' => '', 'ask' => 'none'],
        2 => ['item' => 10, 'label' => 'Espresso', 'ask' => 'quantity'],
        3 => ['item' => 11, 'label' => 'Různé', 'ask' => 'price'],
        4 => ['item' => 10, 'label' => 'Káva za jinou cenu', 'ask' => 'price'],
    ];

    /** @return array<int, array<string, mixed>> */
    private static function items(): array
    {
        return [
            10 => self::item(),
            11 => self::item(['code' => 'RUZNE', 'name' => 'Různé zboží', 'sales_price_with_vat' => null]),
            12 => self::item(['code' => 'STARE', 'name' => 'Staré zboží', 'docState' => 70]),
            13 => self::item(['code' => 'CAJ', 'name' => 'Čaj', 'vat_group' => 2, 'sales_price_no_vat' => '100.0000', 'sales_price_with_vat' => null, 'unit_shortcut' => 'l']),
        ];
    }

    /** @param ?array<int, array<string, mixed>> $items */
    private function rows(
        bool $allowPriceChange = false,
        bool $vatPayer = true,
        ?FakeButtonAvailability $availability = null,
        ?array $items = null,
        bool $allowItemSearch = true,
    ): SaleRows {
        return new SaleRows(
            $availability ?? $this->availability($items ?? self::items(), $vatPayer),
            self::BUTTONS,
            $allowPriceChange,
            Texts::of($this->posConfig()),
            $allowItemSearch,
        );
    }

    /** @return list<string> */
    private static function codes(SaleRowsResult $result): array
    {
        return array_map(static fn (array $e): string => $e['field'] . ':' . $e['code'], $result->errors);
    }

    public function testNewRowGetsThePriceTextAndUnitFromTheServer(): void
    {
        $result = $this->rows()->confirm([
            ['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => 2],
            ['key' => 'b', 'item' => 10, 'button' => 2, 'quantity' => '0.5'],
            ['key' => 'c', 'item' => 13, 'quantity' => 1],
        ], []);

        $this->assertTrue($result->isValid(), implode(', ', self::codes($result)));
        $this->assertSame([
            'key' => 'a', 'item' => 10, 'button' => 1, 'text' => 'Káva', 'unit' => 'ks',
            'quantity' => 2.0, 'unitPrice' => 45.0, 'amount' => 90.0, 'priceSource' => 'item',
        ], $result->rows[0]);
        $this->assertSame('Espresso', $result->rows[1]['text'], 'text tlačítka má přednost před názvem položky');
        $this->assertSame(22.5, $result->rows[1]['amount']);
        // Řádek z hledání: bez tlačítka, cena bez DPH dopočtená sazbou 12 %.
        $this->assertNull($result->rows[2]['button']);
        $this->assertSame('Čaj', $result->rows[2]['text']);
        $this->assertSame('l', $result->rows[2]['unit']);
        $this->assertSame(112.0, $result->rows[2]['unitPrice']);
        $this->assertSame(224.5, $result->total);
    }

    public function testNonPayerSellsForTheOnlyPriceOfTheItem(): void
    {
        $result = $this->rows(vatPayer: false)->confirm([
            ['key' => 'a', 'item' => 13, 'quantity' => 2],
        ], []);

        $this->assertTrue($result->isValid());
        $this->assertSame(100.0, $result->rows[0]['unitPrice']);
        $this->assertSame(200.0, $result->total);
    }

    public function testPriceSentByTheBrowserEqualToTheItemPriceIsNotAnOperatorPrice(): void
    {
        $result = $this->rows()->confirm([['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => 1, 'price' => 45]], []);

        $this->assertTrue($result->isValid());
        $this->assertSame('item', $result->rows[0]['priceSource']);
    }

    public function testOperatorPriceIsRefusedWhereTheRegisterDoesNotAllowIt(): void
    {
        $result = $this->rows()->confirm([['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => 1, 'price' => 1]], []);

        $this->assertSame(['rows.0.price:price_not_allowed'], self::codes($result));
        $this->assertSame([], $result->rows, 's chybou se nepotvrdí nic');
        $this->assertSame('Cenu této položky na této kase měnit nejde.', $result->errors[0]['message']);
    }

    public function testOperatorPriceIsAcceptedOnARegisterThatAllowsIt(): void
    {
        $result = $this->rows(allowPriceChange: true)->confirm([['key' => 'a', 'item' => 10, 'quantity' => 2, 'price' => '39.90']], []);

        $this->assertTrue($result->isValid());
        $this->assertSame(39.9, $result->rows[0]['unitPrice']);
        $this->assertSame(79.8, $result->rows[0]['amount']);
        $this->assertSame('operator', $result->rows[0]['priceSource']);
    }

    public function testButtonAskingForThePriceTakesItEvenWithoutThePermission(): void
    {
        $result = $this->rows()->confirm([
            ['key' => 'a', 'item' => 11, 'button' => 3, 'quantity' => 1, 'price' => 120],
            ['key' => 'b', 'item' => 10, 'button' => 4, 'quantity' => 1, 'price' => 30],
        ], []);

        $this->assertTrue($result->isValid(), implode(', ', self::codes($result)));
        $this->assertSame([120.0, 30.0], array_column($result->rows, 'unitPrice'));
        $this->assertSame(['operator', 'operator'], array_column($result->rows, 'priceSource'));
        $this->assertSame('Různé', $result->rows[0]['text']);
    }

    public function testItemWithoutPriceNeedsThePriceFromTheOperator(): void
    {
        $missing = $this->rows()->confirm([['key' => 'a', 'item' => 11, 'quantity' => 1]], []);
        $this->assertSame(['rows.0.price:price_required'], self::codes($missing));

        // Položka bez ceny z hledání: cenu dá obsluha i bez oprávnění měnit ceny.
        $given = $this->rows()->confirm([['key' => 'a', 'item' => 11, 'quantity' => 1, 'price' => 15]], []);
        $this->assertTrue($given->isValid());
        $this->assertSame('operator', $given->rows[0]['priceSource']);
    }

    public function testKnownRowKeepsItsPriceAndTextAfterTheItemChanges(): void
    {
        $availability = $this->availability(self::items());
        $first = $this->rows(availability: $availability)->confirm([['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => 1]], []);

        // Položka mezitím zdraží, přejmenuje se a pak skončí v archivu.
        $changed = self::items();
        $changed[10] = self::item(['name' => 'Káva velká', 'sales_price_with_vat' => '60.0000', 'docState' => 70]);
        $later = $this->availability($changed);

        $second = $this->rows(availability: $later)->confirm([['key' => 'a', 'item' => 10, 'quantity' => 3]], $first->rows);

        $this->assertTrue($second->isValid(), implode(', ', self::codes($second)));
        $this->assertSame('Káva', $second->rows[0]['text']);
        $this->assertSame(45.0, $second->rows[0]['unitPrice']);
        $this->assertSame(135.0, $second->rows[0]['amount']);
        $this->assertSame(1, $second->rows[0]['button'], 'tlačítko řádku zůstává, i když ho uložení neposílá');
        $this->assertSame([], $later->queries, 'známý řádek stav položky nečte');
    }

    public function testKnownRowTakesANewPriceOnlyFromWhoMayChangeIt(): void
    {
        $stored = $this->rows()->confirm([
            ['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => 1],
            ['key' => 'b', 'item' => 11, 'button' => 3, 'quantity' => 1, 'price' => 120],
        ], [])->rows;

        $refused = $this->rows()->confirm([
            ['key' => 'a', 'item' => 10, 'quantity' => 1, 'price' => 40],
            ['key' => 'b', 'item' => 11, 'quantity' => 1, 'price' => 120],
        ], $stored);
        $this->assertSame(['rows.0.price:price_not_allowed'], self::codes($refused));

        // Řádek, kterému cenu dala obsluha, ji smí dostat znovu; stejná cena není změna.
        $again = $this->rows()->confirm([
            ['key' => 'a', 'item' => 10, 'quantity' => 1, 'price' => 45],
            ['key' => 'b', 'item' => 11, 'quantity' => 2, 'price' => 99.5],
        ], $stored);
        $this->assertTrue($again->isValid(), implode(', ', self::codes($again)));
        $this->assertSame('item', $again->rows[0]['priceSource']);
        $this->assertSame(99.5, $again->rows[1]['unitPrice']);

        $allowed = $this->rows(allowPriceChange: true)->confirm([['key' => 'a', 'item' => 10, 'quantity' => 1, 'price' => 40]], $stored);
        $this->assertSame(40.0, $allowed->rows[0]['unitPrice']);
        $this->assertSame('operator', $allowed->rows[0]['priceSource']);
    }

    public function testKnownRowCannotChangeItsItem(): void
    {
        $stored = $this->rows()->confirm([['key' => 'a', 'item' => 10, 'quantity' => 1]], [])->rows;
        $result = $this->rows()->confirm([['key' => 'a', 'item' => 13, 'quantity' => 1]], $stored);

        $this->assertSame(['rows.0.item:item_changed'], self::codes($result));
    }

    public function testNewRowWithAnItemThatCannotBeSoldIsRefused(): void
    {
        $result = $this->rows()->confirm([
            ['key' => 'a', 'item' => 12, 'quantity' => 1],
            ['key' => 'b', 'item' => 999, 'quantity' => 1],
        ], []);

        $this->assertSame(['rows.0.item:item_itemArchived', 'rows.1.item:item_itemMissing'], self::codes($result));
        $this->assertSame('Položku nejde prodat: položka je v archivu.', $result->errors[0]['message']);
    }

    public function testButtonMustBelongToTheRegisterAndTheItem(): void
    {
        $result = $this->rows()->confirm([
            ['key' => 'a', 'item' => 10, 'button' => 99, 'quantity' => 1],
            ['key' => 'b', 'item' => 13, 'button' => 1, 'quantity' => 1],
        ], []);

        $this->assertSame(['rows.0.button:invalid', 'rows.1.button:invalid'], self::codes($result));
    }

    public function testRegisterWithoutSearchTakesNewRowsOnlyFromItsButtons(): void
    {
        $rows = $this->rows(allowItemSearch: false);
        $known = $this->rows()->confirm([['key' => 'k', 'item' => 13, 'quantity' => 1]], [])->rows;

        $result = $rows->confirm([
            ['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => 1],
            ['key' => 'b', 'item' => 13, 'quantity' => 1],
        ], []);
        $this->assertSame(['rows.1.button:button_required'], self::codes($result));
        $this->assertSame('Tato kasa prodává jen ze svých tlačítek.', $result->errors[0]['message']);

        // Řádek, který server už zná (hledání vypnuli uprostřed prodeje), zůstává.
        $kept = $rows->confirm([['key' => 'k', 'item' => 13, 'quantity' => 2]], $known);
        $this->assertTrue($kept->isValid(), implode(', ', self::codes($kept)));
        $this->assertSame(224.0, $kept->total);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badQuantities(): iterable
    {
        yield 'nula' => [0];
        yield 'záporné' => [-1];
        yield 'čtyři desetinná místa' => [1.2345];
        yield 'řetězec se čtyřmi místy' => ['0.0001'];
        yield 'nad mezí' => [100000];
        yield 'text' => ['dva'];
        yield 'chybí' => [null];
        yield 'pravdivostní hodnota' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badQuantities')]
    public function testQuantityOutOfBoundsIsRefused(mixed $quantity): void
    {
        $result = $this->rows()->confirm([['key' => 'a', 'item' => 10, 'quantity' => $quantity]], []);

        $this->assertSame(['rows.0.quantity:invalid_quantity'], self::codes($result));
    }

    public function testQuantityHasUpToThreeDecimalsAndAmountComesFromTheRowCalculator(): void
    {
        $result = $this->rows()->confirm([['key' => 'a', 'item' => 10, 'quantity' => 0.333]], []);

        $this->assertTrue($result->isValid());
        $this->assertSame(0.333, $result->rows[0]['quantity']);
        $this->assertSame(14.99, $result->rows[0]['amount'], '0,333 × 45 = 14,985 → 14,99');
    }

    public function testBadPriceIsRefused(): void
    {
        foreach ([0, -5, 1.234, 'abc', 10000000] as $price) {
            $result = $this->rows(allowPriceChange: true)->confirm([['key' => 'a', 'item' => 10, 'quantity' => 1, 'price' => $price]], []);
            $this->assertSame(['rows.0.price:invalid_price'], self::codes($result), var_export($price, true));
        }
    }

    public function testRowKeysAreRequiredAndUnique(): void
    {
        $result = $this->rows()->confirm([
            ['item' => 10, 'quantity' => 1],
            ['key' => 'má mezeru', 'item' => 10, 'quantity' => 1],
            ['key' => 'a', 'item' => 10, 'quantity' => 1],
            ['key' => 'a', 'item' => 10, 'quantity' => 1],
            'řádek',
        ], []);

        $this->assertSame(
            ['rows.0.key:invalid', 'rows.1.key:invalid', 'rows.3.key:duplicate', 'rows.4:invalid'],
            self::codes($result),
        );
    }

    public function testInputMustBeAListWithinTheRowLimit(): void
    {
        $this->assertSame(['rows:invalid'], self::codes($this->rows()->confirm(null, [])));
        $this->assertSame(['rows:invalid'], self::codes($this->rows()->confirm(['a' => []], [])));

        $many = [];
        for ($i = 0; $i <= SaleRows::MAX_ROWS; $i++) {
            $many[] = ['key' => 'k' . $i, 'item' => 10, 'quantity' => 1];
        }
        $tooMany = $this->rows()->confirm($many, []);
        $this->assertSame(['rows:too_many_rows'], self::codes($tooMany));
        $this->assertSame('Prodej smí mít nejvýš 100 řádků.', $tooMany->errors[0]['message']);

        array_pop($many);
        $this->assertTrue($this->rows()->confirm($many, [])->isValid());
    }

    public function testEmptySaleIsValid(): void
    {
        $result = $this->rows()->confirm([], []);

        $this->assertTrue($result->isValid());
        $this->assertSame(0.0, $result->total);
    }

    public function testNewItemsAreLoadedWithOneQuery(): void
    {
        $availability = $this->availability(self::items());
        $this->rows(availability: $availability)->confirm([
            ['key' => 'a', 'item' => 10, 'quantity' => 1],
            ['key' => 'b', 'item' => 13, 'quantity' => 1],
            ['key' => 'c', 'item' => 10, 'quantity' => 1],
        ], []);

        $this->assertSame([[10, 13]], $availability->queries);
    }

    public function testSameComparesKeysItemsQuantitiesAndPrices(): void
    {
        $rows = $this->rows()->confirm([
            ['key' => 'a', 'item' => 10, 'quantity' => 1],
            ['key' => 'b', 'item' => 13, 'quantity' => 2],
        ], [])->rows;

        $this->assertTrue(SaleRows::same($rows, SaleRows::normalize(json_decode((string) json_encode($rows), true))), 'JSON z databáze dá stejné řádky');
        $this->assertFalse(SaleRows::same($rows, array_reverse($rows)));
        $this->assertFalse(SaleRows::same($rows, [$rows[0]]));
        $changed = $rows;
        $changed[1]['quantity'] = 3.0;
        $this->assertFalse(SaleRows::same($rows, $changed));
    }
}
