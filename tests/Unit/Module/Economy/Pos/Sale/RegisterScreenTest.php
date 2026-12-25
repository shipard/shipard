<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\Sale\RegisterScreen;
use Shipard\Module\Economy\Pos\Sale\SaleState;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Tests\Unit\Module\Economy\Pos\Device\FakeDeviceSettings;
use Shipard\Tests\Unit\Module\Economy\Pos\FakeButtonAvailability;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Otevření kasy (#222 U9, U17, U24): jen kasy, na kterých jde prodávat,
 * jen tlačítka, která dnes jdou prodat, a rozpracovaný prodej prohlížeče.
 */
class RegisterScreenTest extends TestCase
{
    use PosTestSupport;

    private const string UUID = '11111111-2222-4333-8444-555555555555';
    private const string DEVICE = '0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10';

    private InMemorySaleStore $store;
    private FakeRegisters $registers;
    private FakeButtonAvailability $availability;

    protected function setUp(): void
    {
        $this->store = new InMemorySaleStore();
        $this->registers = new FakeRegisters(
            registers: [
                1 => ['name' => 'Bar', 'pay_card' => 1, 'allow_item_search' => 0, 'allow_price_change' => 1],
                2 => ['name' => 'Sklad', 'docState' => 10],
                3 => ['name' => 'Terasa', 'docState' => 80],
                4 => ['name' => 'Stará', 'docState' => 70],
            ],
            groups: [
                ['id' => 100, 'register' => 1, 'name' => 'Nápoje'],
                ['id' => 101, 'register' => 1, 'name' => 'Vyřazené'],
                ['id' => 102, 'register' => 1, 'name' => 'Prázdná'],
                ['id' => 103, 'register' => 3, 'name' => 'Terasa'],
            ],
            buttons: [
                ['id' => 1, 'button_group' => 100, 'item' => 10, 'label' => '', 'color' => 'blue', 'ask' => 'none'],
                ['id' => 2, 'button_group' => 100, 'item' => 11, 'label' => 'Různé', 'color' => 'gray', 'ask' => 'price'],
                ['id' => 3, 'button_group' => 100, 'item' => 11, 'label' => 'Bez ceny', 'color' => 'gray', 'ask' => 'none'],
                ['id' => 4, 'button_group' => 101, 'item' => 12, 'label' => '', 'color' => 'gray', 'ask' => 'none'],
                ['id' => 5, 'button_group' => 103, 'item' => 10, 'label' => '', 'color' => 'gray', 'ask' => 'none'],
            ],
        );
        $this->availability = $this->availability([
            10 => self::item(),
            11 => self::item(['code' => 'RUZNE', 'name' => 'Různé zboží', 'sales_price_with_vat' => null]),
            12 => self::item(['code' => 'STARE', 'name' => 'Staré zboží', 'docState' => 70]),
        ]);
    }

    /**
     * @param array<string, array<string, mixed>> $devices `deviceId` → řádek zařízení
     * @param array{id?: int, partner?: ?int}|null $terminal výchozí terminál pokladny
     */
    private function screen(array $devices = [], ?array $terminal = ['id' => 3, 'partner' => 8]): RegisterScreen
    {
        return new RegisterScreen(
            $this->registers,
            $this->store,
            $this->availability,
            Texts::of($this->posConfig()),
            $this->payables($terminal),
            new FakeDeviceSettings($devices),
        );
    }

    public function testRegistersToChooseFromAreThoseThatSell(): void
    {
        $this->assertSame([
            'registers' => [
                ['id' => 1, 'name' => 'Bar', 'cashDesk' => 'Pokladna'],
                ['id' => 3, 'name' => 'Terasa', 'cashDesk' => 'Pokladna'],
            ],
            'fixed' => null,
            'fixedUnavailable' => false,
            'deviceCashDesk' => null,
        ], $this->screen()->registers());
    }

    public function testRegisterOfTheDeviceIsFixedAndTheOnlyOneOffered(): void
    {
        // Pokladna zařízení kasu nepřebíjí (U23): kasa 3 se otevře, i když
        // zařízení nese pokladnu, ke které nepatří.
        $offer = $this->screen([self::DEVICE => [
            'pos_register' => 3, 'cash_desk' => 9, 'cash_desk_name' => 'Jiná', 'cash_desk_state' => 40,
        ]])->registers(self::DEVICE);

        $this->assertSame([['id' => 3, 'name' => 'Terasa', 'cashDesk' => 'Pokladna']], $offer['registers']);
        $this->assertSame(3, $offer['fixed']);
        $this->assertFalse($offer['fixedUnavailable']);
        $this->assertNull($offer['deviceCashDesk']);
    }

    public function testRegisterOfTheDeviceThatDoesNotSellCountsAsEmptyAndTheOfferSaysSo(): void
    {
        // 2 = Koncept, 4 = archiv, 99 = zmizela resetem zdroje dat.
        foreach ([2, 4, 99] as $register) {
            $offer = $this->screen([self::DEVICE => ['pos_register' => $register]])->registers(self::DEVICE);

            $this->assertSame([1, 3], array_column($offer['registers'], 'id'), "kasa {$register}");
            $this->assertNull($offer['fixed']);
            $this->assertTrue($offer['fixedUnavailable']);
        }
    }

    public function testCashDeskOfTheDeviceOnlyNarrowsTheOffer(): void
    {
        $this->registers->registers[1]['cash_desk'] = 7;
        $this->registers->registers[3]['cash_desk'] = 8;
        $device = ['cash_desk' => 8, 'cash_desk_name' => 'Letní', 'cash_desk_state' => 40];

        $offer = $this->screen([self::DEVICE => $device])->registers(self::DEVICE);
        $this->assertSame([3], array_column($offer['registers'], 'id'));
        $this->assertNull($offer['fixed'], 'pokladna kasu neurčuje — jedinou kasu otevře až pořadí výběru');
        $this->assertSame('Letní', $offer['deviceCashDesk']);

        // Kasa zařízení mimo provoz + pokladna: zúžení platí dál.
        $offer = $this->screen([self::DEVICE => $device + ['pos_register' => 4]])->registers(self::DEVICE);
        $this->assertSame([3], array_column($offer['registers'], 'id'));
        $this->assertTrue($offer['fixedUnavailable']);

        // Pokladna bez kasy k prodeji: prázdná nabídka, která říká proč.
        $empty = ['cash_desk' => 9, 'cash_desk_name' => 'Sklad', 'cash_desk_state' => 40];
        $offer = $this->screen([self::DEVICE => $empty])->registers(self::DEVICE);
        $this->assertSame([], $offer['registers']);
        $this->assertSame('Sklad', $offer['deviceCashDesk']);
    }

    public function testDeviceTheServerDoesNotKnowChangesNothing(): void
    {
        $screen = $this->screen([self::DEVICE => ['pos_register' => 3]]);
        $plain = $this->screen()->registers();

        $this->assertSame($plain, $screen->registers('99999999-52a4-4f0e-9a43-6f2d1c7e8a10'), 'neznámé zařízení');
        $this->assertSame($plain, $screen->registers('není uuid'));
        $this->assertSame($plain, $screen->registers(null));
        $this->assertSame($plain, $screen->registers(['pole']));
    }

    public function testOpenSendsRegisterSettingsAndOnlySellableButtons(): void
    {
        $data = $this->screen()->open(1, null, 'CZK', self::TODAY);

        $this->assertSame([
            'id' => 1, 'name' => 'Bar', 'payCash' => true, 'payCard' => true, 'cardRefusal' => null,
            'showPaymentButtons' => true, 'allowItemSearch' => false, 'allowPriceChange' => true,
            'receiptPrint' => 'onRequest', 'receiptWidth' => 80, 'openDrawer' => false,
        ], $data['register']);
        $this->assertSame([], $data['quickCash'], 'bez bankovek od volajícího tlačítka nejsou');
        $this->assertTrue($data['vatPayer']);
        $this->assertSame('CZK', $data['currency']);
        $this->assertSame(self::TODAY, $data['today']);
        $this->assertNull($data['sale']);

        // Skupina jen s neprodejným tlačítkem a prázdná skupina zmizí (U9).
        $this->assertSame(['Nápoje'], array_column($data['groups'], 'name'));
        $this->assertSame([
            ['id' => 1, 'item' => 10, 'text' => 'Káva', 'unit' => 'ks', 'color' => 'blue', 'ask' => 'none', 'price' => 45.0],
            ['id' => 2, 'item' => 11, 'text' => 'Různé', 'unit' => 'ks', 'color' => 'gray', 'ask' => 'price', 'price' => null],
        ], $data['groups'][0]['buttons']);
        $this->assertCount(1, $this->availability->queries, 'položky tlačítek jedním dotazem');
    }

    public function testRegisterOutsideSellingStatesDoesNotOpen(): void
    {
        foreach ([2, 4, 99] as $registerId) {
            try {
                $this->screen()->open($registerId, null, 'CZK', self::TODAY);
                $this->fail("kasa {$registerId} se nesmí otevřít");
            } catch (MiniAppInputException $e) {
                $this->assertSame('register_unavailable', $e->details[0]['code']);
                $this->assertSame('Na této kase teď prodávat nejde.', $e->details[0]['message']);
            }
        }
        $this->assertSame(['Terasa'], array_column($this->screen()->open(3, null, 'CZK', self::TODAY)['groups'], 'name'));
    }

    public function testOpenReturnsTheSaleInProgressOfThisRegister(): void
    {
        $row = ['key' => 'a', 'item' => 10, 'button' => 1, 'text' => 'Káva', 'unit' => 'ks', 'quantity' => 2.0, 'unitPrice' => 45.0, 'amount' => 90.0, 'priceSource' => 'item'];
        $this->store->put(self::UUID, 1, [$row], 4);

        $sale = $this->screen()->open(1, self::UUID, 'CZK', self::TODAY)['sale'];

        $this->assertSame([
            'uuid' => self::UUID, 'state' => 'open', 'revision' => 4, 'rows' => [$row], 'total' => 90.0,
            'payables' => [
                'cash' => ['enabled' => true, 'amount' => 90.0],
                'card' => ['enabled' => true, 'amount' => 90.0, 'reason' => null],
            ],
        ], $sale);
    }

    public function testSaleInProgressCarriesWhatIsToBePaidByEachMethod(): void
    {
        $row = ['key' => 'a', 'item' => 10, 'button' => 1, 'text' => 'Káva', 'unit' => 'ks', 'quantity' => 1.0, 'unitPrice' => 45.5, 'amount' => 45.5, 'priceSource' => 'operator'];
        $this->store->put(self::UUID, 1, [$row], 1);

        $payables = $this->screen()->open(1, self::UUID, 'CZK', self::TODAY)['sale']['payables'];

        // Hotovost v korunách na celé koruny, karta na haléře (U30).
        $this->assertSame(46.0, $payables['cash']['amount']);
        $this->assertSame(45.5, $payables['card']['amount']);
    }

    public function testCardThatCannotBeUsedSaysWhy(): void
    {
        $this->store->put(self::UUID, 1, [], 1);

        $data = $this->screen(terminal: null)->open(1, self::UUID, 'CZK', self::TODAY);

        $this->assertSame('Pokladna této kasy nemá výchozí platební terminál.', $data['register']['cardRefusal']);
        $this->assertFalse($data['sale']['payables']['card']['enabled']);
        $this->assertSame($data['register']['cardRefusal'], $data['sale']['payables']['card']['reason']);

        // Kasa, která kartu nepřijímá, důvod nemá — karta se prostě nenabízí.
        $this->assertNull($this->screen(terminal: null)->open(3, null, 'CZK', self::TODAY)['register']['cardRefusal']);
    }

    public function testOpenSendsQuickNotesAndReceiptPrintMode(): void
    {
        $this->registers->registers[1]['receipt_print'] = 'always';
        $this->registers->registers[1]['open_drawer'] = 1;

        $data = $this->screen()->open(1, null, 'CZK', self::TODAY, [100, 200, 500]);

        $this->assertSame([100.0, 200.0, 500.0], $data['quickCash']);
        $this->assertSame('always', $data['register']['receiptPrint']);
        $this->assertSame(80, $data['register']['receiptWidth'], 'kasa bez hodnoty má 80 mm');

        $this->registers->registers[1]['receipt_width'] = '58';
        $this->assertSame(58, $this->screen()->open(1, null, 'CZK', self::TODAY)['register']['receiptWidth']);
        $this->assertTrue($data['register']['openDrawer'], 'zásuvka při hotovosti (U41)');
    }

    public function testSaleOfAnotherRegisterAndUnknownSaleAreNotReturned(): void
    {
        $this->store->put(self::UUID, 3, [], 1);

        $this->assertNull($this->screen()->open(1, self::UUID, 'CZK', self::TODAY)['sale']);
        $this->assertNull($this->screen()->open(1, '99999999-2222-4333-8444-555555555555', 'CZK', self::TODAY)['sale']);
    }

    public function testFinishedSaleOpensWithTheResultOfThePayment(): void
    {
        // Obnovená stránka po zaplacení: prodej se otevře s výsledkem, ne jako prázdný (U34).
        $this->store->put(self::UUID, 1, [], 2, SaleState::DONE);
        $this->store->sales[self::UUID] += [
            'doc' => 501, 'docNumber' => 'PR-501', 'method' => 'cash', 'paid' => 106.0, 'completed' => '2026-12-24 18:30:00',
        ];

        $this->assertSame(
            [
                'uuid' => self::UUID, 'state' => 'done',
                'paid' => ['docId' => 501, 'docNumber' => 'PR-501', 'method' => 'cash', 'amount' => 106.0, 'completedAt' => '2026-12-24 18:30:00'],
            ],
            $this->screen()->open(1, self::UUID, 'CZK', self::TODAY)['sale'],
        );
    }
}
