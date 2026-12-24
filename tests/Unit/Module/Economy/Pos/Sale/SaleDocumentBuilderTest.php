<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\Sale\SaleDocumentBuilder;
use Shipard\Module\Economy\Pos\Sale\SaleState;
use Shipard\Module\Economy\Pos\Sale\StoredSale;

/**
 * Pokyn prodejky z prodeje kasy (#222 D7, U36): kasa říká pokladnu, úhradu,
 * datum, režim DPH a z řádků položku, text, množství a cenu — kód DPH,
 * jednotku, pohyb, číslo ani autora neposílá.
 */
class SaleDocumentBuilderTest extends TestCase
{
    private const string UUID = '11111111-2222-4333-8444-555555555555';

    private static function sale(): StoredSale
    {
        return new StoredSale(self::UUID, 1, SaleState::OPEN, [
            ['key' => 'a', 'item' => 10, 'button' => 1, 'text' => 'Espresso', 'unit' => 'ks', 'quantity' => 2.0, 'unitPrice' => 45.0, 'amount' => 90.0, 'priceSource' => 'item'],
            // Cena od obsluhy a desetinné množství.
            ['key' => 'b', 'item' => 11, 'button' => null, 'text' => 'Sýr na váhu', 'unit' => 'kg', 'quantity' => 0.235, 'unitPrice' => 389.9, 'amount' => 91.63, 'priceSource' => 'operator'],
        ], 3, 181.63);
    }

    public function testReceiptOfAVatPayerCarriesPricesWithVat(): void
    {
        $instruction = SaleDocumentBuilder::build(self::sale(), 4, 'cash', 182.0, true, '2026-12-24');

        $this->assertSame([
            'format'        => 'shpd.docs.document',
            'formatVersion' => '1.0',
            'source'        => ['kind' => 'pos', 'ref' => self::UUID],
            'docType'       => 'cashRegisterDocument',
            'cashDesk'      => 4,
            'dates'         => ['issueDate' => '2026-12-24'],
            'payment'       => ['method' => 'cash'],
            'vat'           => ['mode' => 'fromTotal'],
            'rows'          => [
                ['item' => 10, 'description' => 'Espresso', 'quantity' => 2.0, 'unitPrice' => 45.0],
                ['item' => 11, 'description' => 'Sýr na váhu', 'quantity' => 0.235, 'unitPrice' => 389.9],
            ],
            // Viděná částka je kontrolní součet — jiná částka dokladu ho odmítne (U35).
            'totals'        => ['totalAmount' => 182.0],
            'applyOptions'  => ['targetDocState' => 40],
        ], $instruction);
    }

    public function testReceiptOfANonPayerIsWithoutVat(): void
    {
        $instruction = SaleDocumentBuilder::build(self::sale(), 4, 'card', 181.63, false, '2026-12-24');

        $this->assertSame(['mode' => 'none'], $instruction['vat']);
        $this->assertSame(['method' => 'card'], $instruction['payment']);
        $this->assertSame(['totalAmount' => 181.63], $instruction['totals']);
    }

    public function testWhatTheInstructionLeavesToTheDocument(): void
    {
        $instruction = SaleDocumentBuilder::build(self::sale(), 4, 'cash', 182.0, true, '2026-12-24');

        // Číslo dává řada pokladny, autora přihlášený uživatel, měnu pokladna.
        foreach (['docNumber', 'numberSeries', 'currency', 'customer', 'partner'] as $key) {
            $this->assertArrayNotHasKey($key, $instruction);
        }
        $this->assertArrayNotHasKey('author', $instruction['applyOptions']);
        // Kód DPH, jednotku a pohyb doplní pokyn z karty položky.
        foreach ($instruction['rows'] as $row) {
            $this->assertSame(['item', 'description', 'quantity', 'unitPrice'], array_keys($row));
        }
    }
}
