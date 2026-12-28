<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Module\Economy\Accounting\Actions\SetItemAccountAction;
use Shipard\Module\Economy\Items\ItemsViewer;
use Shipard\Module\Economy\Items\ItemsWithoutAccount;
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

    // ── Účetní položky bez účtu (#225 D9) ──────────────────────────────────

    /** @var list<string> dotazy seznamu */
    private array $queries = [];

    /**
     * Viewer nad tabulkou položek se sloupcem účtu (rozšíření účetnictví)
     * a s akcí výběru účtu mezi akcemi aktivních modulů.
     *
     * @param bool $account má tabulka sloupec účtu
     * @param bool $action je akce výběru mezi akcemi aktivních modulů
     */
    private function accountViewer(bool $account = true, bool $action = true): ItemsViewer
    {
        $this->queries = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturn(null);
        $db->method('fetchAll')->willReturnCallback(function (string $sql): array {
            $this->queries[] = $sql;
            return [];
        });

        $columns = [
            ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'primaryKey' => true],
            ['id' => 'code', 'name' => 'Code', 'type' => 'varchar', 'length' => 40],
            ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
            ['id' => 'item_kind', 'name' => 'Item kind', 'type' => 'int', 'nullable' => true],
        ];
        if ($account) {
            $columns[] = ['id' => ItemsWithoutAccount::COLUMN, 'name' => 'Accounting account', 'type' => 'int', 'nullable' => true];
        }

        $viewer = new ItemsViewer($db, 'economy_items');
        $viewer->setConfig(ConfigRuntimeFactory::fromItems([]));
        $viewer->setTables(['economy_items' => TableDefinition::fromArray(['name' => 'economy_items', 'tableId' => 999, 'columns' => $columns])]);
        $viewer->setUiExtensions(ModuleUiExtensions::fromModules($action ? [ModuleDefinition::fromArray([
            'id'            => 'economy.accounting',
            'name'          => 'Accounting',
            'recordActions' => [['id' => 'setAccount', 'table' => 'economy_items', 'class' => SetItemAccountAction::class]],
        ])] : []));
        $viewer->setRecordActionUser(5, false);
        return $viewer;
    }

    /** @return array<string, mixed> */
    private static function accountRow(int $type, int $docState, ?int $account = null): array
    {
        return ['id' => 7, 'code' => 'U7', 'name' => 'Služby', 'item_type' => $type, 'docState' => $docState, 'kind_name' => 'Účetní',
            'sales_price_no_vat' => null, 'sales_price_with_vat' => null, 'unit_shortcut' => null,
            ItemsWithoutAccount::COLUMN => $account,
            'account_number' => $account !== null ? '518100' : null,
            'account_name' => $account !== null ? 'Služby' : null];
    }

    public function testFilterShowsLiveAccountingItemsWithoutAnAccount(): void
    {
        $viewer = $this->accountViewer();

        $filters = $viewer->getFilters();
        $this->assertSame(['account'], array_column($filters, 'id'));
        $this->assertSame('account', $filters[0]['keyword']);
        $this->assertSame([['value' => 'missing', 'label' => 'Accounting without an account']], $filters[0]['options']);

        $viewer->selectRows(null, [['id' => 'account', 'value' => 'missing']], 0);
        $this->assertStringContainsString(ItemsWithoutAccount::condition('i.'), $this->queries[0]);
        $this->assertSame(
            '(i.`item_type` = 2 AND COALESCE(i.`accounting_account`, 0) = 0 AND i.`docState` IN (10, 40, 80))',
            ItemsWithoutAccount::condition('i.'),
            'živá účetní položka s prázdným účtem',
        );

        $viewer->selectRows(null, [['id' => 'account', 'value' => 'other']], 0);
        $this->assertStringNotContainsString('COALESCE', $this->queries[1], 'neznámá hodnota filtru nefiltruje');
    }

    public function testWithoutTheAccountColumnThereIsNoFilterNorColumn(): void
    {
        $viewer = $this->accountViewer(account: false);

        $this->assertSame([], $viewer->getFilters());
        $this->assertSame(['code', 'name', 'kind', 'price'], array_column((array) $viewer->getGridColumns(), 'id'));

        $viewer->selectRows(null, [['id' => 'account', 'value' => 'missing']], 0);
        $this->assertStringNotContainsString(ItemsWithoutAccount::COLUMN, $this->queries[0], 'zdroj dat bez účetnictví sloupec nemá');
        $this->assertArrayNotHasKey('account', $viewer->renderGridRow(self::accountRow(2, 40))['cells']);
    }

    public function testGridHasTheAccountColumnAndListStaysTheDefault(): void
    {
        $viewer = $this->accountViewer();

        $this->assertSame(['code', 'name', 'kind', 'price', 'account'], array_column((array) $viewer->getGridColumns(), 'id'));
        $this->assertSame('list', $viewer->getDefaultLayout());

        $row = $viewer->renderGridRow(self::accountRow(2, 40));
        $this->assertSame(7, $row['id']);
        $this->assertSame(['code' => 'U7', 'name' => 'Služby', 'kind' => 'Účetní', 'price' => null], array_diff_key($row['cells'], ['account' => true]));
    }

    public function testAccountIsAChoiceOnlyOnLiveAccountingItems(): void
    {
        $viewer = $this->accountViewer();

        $empty = $viewer->renderGridRow(self::accountRow(2, 40))['cells']['account'];
        $this->assertSame([
            'action'      => ['id' => SetItemAccountAction::ID, 'target' => ['table' => 'economy_items', 'recordId' => 7]],
            'field'       => SetItemAccountAction::FIELD,
            'lookup'      => ['table' => SetItemAccountAction::ACCOUNTS, 'filter' => SetItemAccountAction::LOOKUP_FILTER],
            'value'       => null,
            'resolved'    => null,
            'placeholder' => 'Choose an account',
        ], $empty['choice']);

        $filled = $viewer->renderGridRow(self::accountRow(2, 10, 31))['cells']['account'];
        $this->assertSame(31, $filled['choice']['value']);
        $this->assertSame(['primary' => '518100 — Služby'], $filled['choice']['resolved']);

        $this->assertNull($viewer->renderGridRow(self::accountRow(0, 40))['cells']['account'], 'zboží účet nenese');
        $this->assertSame('518100 — Služby', $viewer->renderGridRow(self::accountRow(2, 70, 31))['cells']['account'], 'archiv jen text');
        $this->assertNull($viewer->renderGridRow(self::accountRow(2, 90))['cells']['account'], 'koš bez výběru');
    }

    public function testWithoutTheActionTheAccountIsPlainText(): void
    {
        $viewer = $this->accountViewer(action: false);

        $this->assertNull($viewer->renderGridRow(self::accountRow(2, 40))['cells']['account']);
        $this->assertSame('518100 — Služby', $viewer->renderGridRow(self::accountRow(2, 40, 31))['cells']['account']);
    }
}
