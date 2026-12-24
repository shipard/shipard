<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Items\ItemsViewer;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Cena položky v seznamu: se symbolem domácí měny (#133 D65, krok 2.5 — kód
 * z nastavení `economy.homeCurrency`, symbol z `world.base.currencies`, bez
 * symbolu kód měny, bez nastavené měny jen číslo) a s označením, o kterou
 * cenu jde (#223 — cena s DPH má přednost, neplátce má cenu jedinou).
 * Nastavení se čte jednou na instanci, ne pro každý řádek.
 */
class ItemsViewerTest extends TestCase
{
    /** @var array<string, int> klíč nastavení → počet čtení */
    private array $settingReads = [];

    private function viewer(?string $homeCurrency, ?bool $vatAgenda = null): ItemsViewer
    {
        $this->settingReads = [];

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(function (string $sql, string $key) use ($homeCurrency, $vatAgenda): ?string {
            $this->settingReads[$key] = ($this->settingReads[$key] ?? 0) + 1;
            $value = $key === 'economy.vatAgenda' ? $vatAgenda : $homeCurrency;
            return $value !== null ? json_encode($value) : null;
        });

        $viewer = new ItemsViewer($db, 'economy_items');
        $viewer->setConfig(ConfigRuntimeFactory::fromItems([
            'world.base.currencies' => [
                'czk' => ['alpha3' => 'CZK', 'symbol' => 'Kč'],
                'eur' => ['alpha3' => 'EUR', 'symbol' => '€'],
                'xxx' => ['alpha3' => 'XXX'],
            ],
        ]));
        return $viewer;
    }

    /** @return array<string, mixed> */
    private static function row(int $id, ?string $price, ?string $unit = 'ks', ?string $priceWithVat = null): array
    {
        return ['id' => $id, 'code' => 'P' . $id, 'name' => 'Položka', 'item_type' => 0, 'docState' => 10,
            'sales_price_no_vat' => $price, 'sales_price_with_vat' => $priceWithVat, 'unit_shortcut' => $unit];
    }

    public function testPriceCarriesHomeCurrencySymbol(): void
    {
        $this->assertSame('1 250,50 Kč excl. VAT / ks', $this->viewer('czk')->renderRow(self::row(1, '1250.50'))['t3']);
        $this->assertSame('12,00 € excl. VAT', $this->viewer('EUR')->renderRow(self::row(1, '12', null))['t3']);
    }

    public function testCurrencyWithoutSymbolFallsBackToCode(): void
    {
        $this->assertSame('5,00 XXX excl. VAT / ks', $this->viewer('xxx')->renderRow(self::row(1, '5'))['t3']);
        $this->assertSame('5,00 USD excl. VAT / ks', $this->viewer('usd')->renderRow(self::row(1, '5'))['t3'], 'měna mimo číselník');
    }

    public function testWithoutHomeCurrencyOnlyNumber(): void
    {
        $this->assertSame('5,00 excl. VAT / ks', $this->viewer(null)->renderRow(self::row(1, '5'))['t3']);
        $this->assertSame('5,00 excl. VAT', $this->viewer('')->renderRow(self::row(1, '5', null))['t3']);
        $this->assertNull($this->viewer('czk')->renderRow(self::row(1, null))['t3'], 'bez ceny žádný řádek');
    }

    public function testPriceWithVatTakesPrecedenceAndSaysWhichPriceItIs(): void
    {
        $viewer = $this->viewer('czk');

        $this->assertSame('35,00 Kč incl. VAT / ks', $viewer->renderRow(self::row(1, null, 'ks', '35.0000'))['t3']);
        $this->assertSame('35,00 Kč incl. VAT / ks', $viewer->renderRow(self::row(2, '31.2500', 'ks', '35.0000'))['t3'], 'obě ceny — s DPH');
        $this->assertSame('31,25 Kč excl. VAT / ks', $viewer->renderRow(self::row(3, '31.2500'))['t3'], 'dopočtená cena se neukazuje');
        $this->assertSame('0,00 Kč incl. VAT', $viewer->renderRow(self::row(4, '10', null, '0.0000'))['t3'], 'nula je vyplněná cena');
    }

    public function testNonPayerHasOnePriceWithoutLabel(): void
    {
        $viewer = $this->viewer('czk', false);

        $this->assertSame('5,00 Kč / ks', $viewer->renderRow(self::row(1, '5'))['t3']);
        $this->assertSame('6,05 Kč incl. VAT / ks', $viewer->renderRow(self::row(2, '5', 'ks', '6.05'))['t3'], 'cena s DPH z dřívějška se označí vždy');

        $this->assertSame('5,00 Kč excl. VAT / ks', $this->viewer('czk', true)->renderRow(self::row(1, '5'))['t3'], 'plátce');
    }

    public function testSettingsAreReadOncePerInstance(): void
    {
        $viewer = $this->viewer('czk');
        foreach ([1, 2, 3] as $id) {
            $viewer->renderRow(self::row($id, '10'));
        }
        $this->assertEquals(['economy.homeCurrency' => 1, 'economy.vatAgenda' => 1], $this->settingReads);

        $viewer = $this->viewer(null);
        $viewer->renderRow(self::row(1, '10'));
        $viewer->renderRow(self::row(2, '10'));
        $this->assertSame(1, $this->settingReads['economy.homeCurrency'], 'i nenastavená měna se zjišťuje jednou');
        $this->assertSame(1, $this->settingReads['economy.vatAgenda'], 'i nenastavená agenda DPH se zjišťuje jednou');
    }
}
