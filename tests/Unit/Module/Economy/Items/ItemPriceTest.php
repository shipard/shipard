<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Items\ItemPrice;

/**
 * Přepočet ceny položky (#223 D6, U8): cena s DPH na 2 místa, bez DPH na 4,
 * tam a zpět beze ztráty a shoda dvou zadaných cen.
 */
class ItemPriceTest extends TestCase
{
    public function testWithVatRoundsToTwoDecimals(): void
    {
        $this->assertSame(121.0, ItemPrice::withVat(100.0, 21.0));
        $this->assertSame(112.0, ItemPrice::withVat(100.0, 12.0));
        $this->assertSame(35.01, ItemPrice::withVat(28.93, 21.0), '35,0053 → 35,01');
        $this->assertSame(0.01, ItemPrice::withVat(0.0049, 21.0), '0,005929 → 0,01');
        $this->assertSame(0.0, ItemPrice::withVat(0.0, 21.0));
    }

    public function testNoVatRoundsToFourDecimals(): void
    {
        $this->assertSame(31.25, ItemPrice::noVat(35.0, 12.0));
        $this->assertSame(28.9256, ItemPrice::noVat(35.0, 21.0), '28,92562 → 28,9256');
        $this->assertSame(82.6446, ItemPrice::noVat(100.0, 21.0));
    }

    public function testZeroRateKeepsThePrice(): void
    {
        $this->assertSame(35.0, ItemPrice::withVat(35.0, 0.0));
        $this->assertSame(35.0, ItemPrice::noVat(35.0, 0.0));
    }

    public function testThereAndBackGivesTheSamePriceWithVat(): void
    {
        foreach ([[35.0, 12.0], [35.0, 21.0], [99.9, 21.0], [1.0, 12.0], [1234.56, 21.0], [0.01, 21.0]] as [$withVat, $pct]) {
            $this->assertSame($withVat, ItemPrice::withVat(ItemPrice::noVat($withVat, $pct), $pct), "{$withVat} při {$pct} %");
        }
    }

    public function testMatchingPrices(): void
    {
        $this->assertTrue(ItemPrice::matches(31.25, 35.0, 12.0));
        $this->assertTrue(ItemPrice::matches(28.9256, 35.0, 21.0), 'cena bez DPH na čtyři místa');
        $this->assertTrue(ItemPrice::matches(28.93, 35.0, 21.0), 'cena bez DPH držená na haléře');
        $this->assertTrue(ItemPrice::matches(100.0, 121.0, 21.0));

        $this->assertFalse(ItemPrice::matches(100.0, 120.0, 21.0));
        $this->assertFalse(ItemPrice::matches(28.90, 35.0, 21.0));
        $this->assertFalse(ItemPrice::matches(31.25, 35.0, 21.0), 'ceny sedí na jinou sazbu');
    }
}
