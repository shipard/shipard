<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Prodejnost položky tlačítka (#222 U9, D13): každý důvod zvlášť, cena,
 * za kterou kasa prodává, neplátce a hromadné načtení.
 */
class ButtonAvailabilityTest extends TestCase
{
    use PosTestSupport;

    public function testLiveItemWithGroupAndPriceCanBeSold(): void
    {
        $state = $this->availability([7 => self::item()])->of(7);

        $this->assertTrue($state->isAvailable());
        $this->assertTrue($state->exists);
        $this->assertSame('Káva', $state->name);
        $this->assertSame('KAVA', $state->code);
        $this->assertSame(45.0, $state->price);
    }

    public function testItemInDraftAndUnderRepairIsStillSold(): void
    {
        $availability = $this->availability([1 => self::item(['docState' => 10]), 2 => self::item(['docState' => 80])]);

        $this->assertNull($availability->of(1)->reason);
        $this->assertNull($availability->of(2)->reason);
    }

    public function testEachReasonOnItsOwn(): void
    {
        $availability = $this->availability([
            1 => self::item(['docState' => 90]),
            2 => self::item(['docState' => 70]),
            3 => self::item(['valid_from' => '2027-01-01']),
            4 => self::item(['valid_to' => '2026-12-23']),
            5 => self::item(['vat_group' => null]),
            6 => self::item(['vat_group' => 5]),
            7 => self::item(['vat_group' => 6]),
            8 => self::item(['sales_price_with_vat' => null]),
            9 => self::item(['vat_group' => 99]),
            // Nulová cena je položka bez ceny.
            10 => self::item(['sales_price_with_vat' => '0.0000', 'sales_price_no_vat' => 0]),
        ]);

        $this->assertSame(ButtonAvailability::ITEM_TRASHED, $availability->of(1)->reason);
        $this->assertSame(ButtonAvailability::ITEM_ARCHIVED, $availability->of(2)->reason);
        $this->assertSame(ButtonAvailability::NOT_YET_VALID, $availability->of(3)->reason);
        $this->assertSame(ButtonAvailability::EXPIRED, $availability->of(4)->reason);
        $this->assertSame(ButtonAvailability::NO_VAT_GROUP, $availability->of(5)->reason);
        $this->assertSame(ButtonAvailability::NO_VAT_CODE, $availability->of(6)->reason);
        $this->assertSame(ButtonAvailability::NO_VAT_RATE, $availability->of(7)->reason);
        $this->assertSame(ButtonAvailability::NO_PRICE, $availability->of(8)->reason);
        $this->assertSame(ButtonAvailability::NO_VAT_CODE, $availability->of(9)->reason, 'skupina, která neexistuje');
        $this->assertSame(ButtonAvailability::NO_PRICE, $availability->of(10)->reason);

        $missing = $availability->of(404);
        $this->assertSame(ButtonAvailability::ITEM_MISSING, $missing->reason);
        $this->assertFalse($missing->exists);
    }

    public function testValidityBoundsAreInclusive(): void
    {
        $availability = $this->availability([
            1 => self::item(['valid_from' => self::TODAY, 'valid_to' => self::TODAY]),
            2 => self::item(['valid_from' => new \DateTimeImmutable('2026-12-25')]),
        ]);

        $this->assertNull($availability->of(1)->reason);
        $this->assertSame(ButtonAvailability::NOT_YET_VALID, $availability->of(2)->reason);
    }

    public function testFirstUnmetConditionIsTheReason(): void
    {
        // Archivovaná položka bez skupiny a bez ceny: rozhoduje stav.
        $state = $this->availability([1 => self::item(['docState' => 70, 'vat_group' => null, 'sales_price_with_vat' => null])])->of(1);

        $this->assertSame(ButtonAvailability::ITEM_ARCHIVED, $state->reason);
    }

    public function testVatReasonIgnoresEverythingButTheVat(): void
    {
        // Úhrada hlídá řádek, který v prodeji už je (U37): archiv, platnost
        // ani cena ji nezajímají, ztracená sazba ano.
        $availability = $this->availability([
            1 => self::item(['docState' => 70, 'sales_price_with_vat' => null]),
            2 => self::item(['docState' => 70, 'vat_group' => null]),
            3 => self::item(['vat_group' => 5]),
            4 => self::item(['vat_group' => 6]),
        ]);

        $this->assertNull($availability->vatReason(1), 'archiv a položka bez ceny sazbu mají');
        $this->assertSame(ButtonAvailability::NO_VAT_GROUP, $availability->vatReason(2));
        $this->assertSame(ButtonAvailability::NO_VAT_CODE, $availability->vatReason(3));
        $this->assertSame(ButtonAvailability::NO_VAT_RATE, $availability->vatReason(4));
        $this->assertNull($availability->vatReason(99), 'položka, která neexistuje — to řekne doklad');

        $nonPayer = $this->availability([2 => self::item(['vat_group' => null])], vatPayer: false);
        $this->assertNull($nonPayer->vatReason(2), 'neplátce daňové skupiny neřeší');
    }

    public function testItemWithoutPriceGoesOnlyOnAButtonAskingForThePrice(): void
    {
        $availability = $this->availability([1 => self::item(['sales_price_with_vat' => null])]);

        $this->assertSame(ButtonAvailability::NO_PRICE, $availability->of(1, 'none')->reason);
        $this->assertSame(ButtonAvailability::NO_PRICE, $availability->of(1, 'quantity')->reason);
        $asking = $availability->of(1, 'price');
        $this->assertNull($asking->reason);
        $this->assertNull($asking->price);
    }

    public function testPayerPriceIsThePriceWithVatComputedWhenMissing(): void
    {
        $availability = $this->availability([
            1 => self::item(['sales_price_with_vat' => '35.0000', 'sales_price_no_vat' => '28.9300']),
            // Snížená sazba 12 %: 31,25 bez DPH = 35,00 s DPH.
            2 => self::item(['vat_group' => 2, 'sales_price_with_vat' => null, 'sales_price_no_vat' => '31.2500']),
        ]);

        $this->assertSame(35.0, $availability->of(1)->price);
        $this->assertSame(35.0, $availability->of(2)->price);
        $this->assertTrue($availability->isVatPayer());
    }

    public function testNonPayerIgnoresTheVatGroupAndHasOnePrice(): void
    {
        $availability = $this->availability([
            1 => self::item(['vat_group' => null, 'sales_price_with_vat' => null, 'sales_price_no_vat' => '20.0000']),
            2 => self::item(['vat_group' => 5]),
            3 => self::item(['vat_group' => null, 'sales_price_with_vat' => null]),
        ], vatPayer: false);

        $this->assertNull($availability->of(1)->reason);
        $this->assertSame(20.0, $availability->of(1)->price);
        $this->assertNull($availability->of(2)->reason, 'skupina bez kódu neplátci nevadí');
        $this->assertSame(45.0, $availability->of(2)->price, 'jediná cena položky, i když je ve sloupci s DPH');
        $this->assertSame(ButtonAvailability::NO_PRICE, $availability->of(3)->reason);
        $this->assertFalse($availability->isVatPayer());
    }

    public function testItemsAreLoadedInBulkAndOnlyOnce(): void
    {
        $availability = $this->availability([1 => self::item(), 2 => self::item(), 3 => self::item()]);

        $availability->preload([1, 2, '3', 0, null, 404]);
        foreach ([1, 2, 3, 404, 1] as $id) {
            $availability->of($id);
        }

        $this->assertSame([[1, 2, 3, 404]], $availability->queries, 'jeden dotaz na všechny položky');
        $availability->of(5);
        $this->assertCount(2, $availability->queries, 'neznámá položka se dotáhne sama');
    }

    public function testEveryReasonHasALabelAndARefusalSentence(): void
    {
        $texts = Texts::of($this->posConfig());

        foreach (ButtonAvailability::REASONS as $reason) {
            $label = ButtonAvailability::reasonLabel($texts, $reason);
            $refusal = ButtonAvailability::refusal($texts, $reason);
            $this->assertNotSame($reason, $label, $reason);
            $this->assertNotSame($reason, $refusal, $reason);
            $this->assertStringEndsWith('.', $refusal, $reason);
        }
        $this->assertSame('bez daňové skupiny', ButtonAvailability::reasonLabel($texts, ButtonAvailability::NO_VAT_GROUP));
        $this->assertSame('no price', ButtonAvailability::reasonLabel(Texts::of(null), ButtonAvailability::NO_PRICE));
    }
}
