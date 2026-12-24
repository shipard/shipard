<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\Sale\RegisterScreen;
use Shipard\Module\Economy\Pos\Sale\SaleState;
use Shipard\Module\Economy\Pos\Texts;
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

    private function screen(): RegisterScreen
    {
        return new RegisterScreen($this->registers, $this->store, $this->availability, Texts::of($this->posConfig()));
    }

    public function testRegistersToChooseFromAreThoseThatSell(): void
    {
        $this->assertSame([
            'registers' => [
                ['id' => 1, 'name' => 'Bar', 'cashDesk' => 'Pokladna'],
                ['id' => 3, 'name' => 'Terasa', 'cashDesk' => 'Pokladna'],
            ],
            'fixed' => null,
        ], $this->screen()->registers());
    }

    public function testOpenSendsRegisterSettingsAndOnlySellableButtons(): void
    {
        $data = $this->screen()->open(1, null, 'CZK', self::TODAY);

        $this->assertSame([
            'id' => 1, 'name' => 'Bar', 'payCash' => true, 'payCard' => true, 'showPaymentButtons' => true,
            'allowItemSearch' => false, 'allowPriceChange' => true,
        ], $data['register']);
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

        $this->assertSame(['uuid' => self::UUID, 'state' => 'open', 'revision' => 4, 'rows' => [$row], 'total' => 90.0], $sale);
    }

    public function testSaleOfAnotherRegisterAndUnknownSaleAreNotReturned(): void
    {
        $this->store->put(self::UUID, 3, [], 1);

        $this->assertNull($this->screen()->open(1, self::UUID, 'CZK', self::TODAY)['sale']);
        $this->assertNull($this->screen()->open(1, '99999999-2222-4333-8444-555555555555', 'CZK', self::TODAY)['sale']);
    }

    public function testFinishedSaleIsReportedWithoutRows(): void
    {
        $this->store->put(self::UUID, 1, [], 2, SaleState::DONE);

        $this->assertSame(
            ['uuid' => self::UUID, 'state' => 'done'],
            $this->screen()->open(1, self::UUID, 'CZK', self::TODAY)['sale'],
        );
    }
}
