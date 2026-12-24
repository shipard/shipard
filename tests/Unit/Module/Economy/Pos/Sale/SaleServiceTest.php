<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\Sale\SaleService;
use Shipard\Module\Economy\Pos\Sale\SaleState;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Uložení a zrušení prodeje (#222 U13–U15, U21): první a další uložení,
 * zastaralá revize, souběh dvou oken, opakované odeslání, dokončený prodej,
 * cizí kasa a prodej, který server nezná.
 */
class SaleServiceTest extends TestCase
{
    use PosTestSupport;

    private const string UUID = '11111111-2222-4333-8444-555555555555';

    private InMemorySaleStore $store;
    private FakeRegisters $registers;

    protected function setUp(): void
    {
        $this->store = new InMemorySaleStore();
        $this->registers = new FakeRegisters(
            registers: [1 => [], 2 => [], 3 => ['docState' => 10], 4 => ['docState' => 80], 5 => ['docState' => 70]],
            groups: [['id' => 100, 'register' => 1, 'name' => 'Nápoje']],
            buttons: [['id' => 1, 'button_group' => 100, 'item' => 10, 'label' => 'Espresso', 'color' => 'gray', 'ask' => 'none']],
        );
    }

    private function service(): SaleService
    {
        $items = [
            10 => self::item(),
            11 => self::item(['code' => 'CAJ', 'name' => 'Čaj', 'sales_price_with_vat' => '30.0000']),
        ];
        return new SaleService(
            $this->store,
            $this->registers,
            $this->availability($items),
            Texts::of($this->posConfig()),
            $this->payables(),
        );
    }

    private static function now(string $time = '2026-12-24 10:00:00'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Prague'));
    }

    /** @return list<array<string, mixed>> */
    private static function input(float $coffee = 1, ?float $tea = null): array
    {
        $rows = [['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => $coffee]];
        if ($tea !== null) {
            $rows[] = ['key' => 'b', 'item' => 11, 'quantity' => $tea];
        }
        return $rows;
    }

    public function testFirstSaveCreatesTheSaleWithRevisionOne(): void
    {
        $result = $this->service()->save(self::UUID, 1, 0, self::input(2), 7, self::now());

        $this->assertSame('saved', $result['status']);
        $this->assertSame(self::UUID, $result['sale']['uuid']);
        $this->assertSame(1, $result['sale']['revision']);
        $this->assertSame(90.0, $result['sale']['total']);
        $this->assertSame('Espresso', $result['sale']['rows'][0]['text']);
        $this->assertSame([
            'cash' => ['enabled' => true, 'amount' => 90.0],
            'card' => ['enabled' => false, 'amount' => 90.0, 'reason' => null],
        ], $result['sale']['payables'], 'částky k úhradě potvrzuje server (U30); kasa kartu nepřijímá');
        $this->assertSame(7, $this->store->sales[self::UUID]['user']);
        $this->assertSame(1, $this->store->sales[self::UUID]['register']);
    }

    public function testNextSaveWritesOverTheRevisionItStartsFrom(): void
    {
        $service = $this->service();
        $service->save(self::UUID, 1, 0, self::input(1), 7, self::now());
        $result = $service->save(self::UUID, 1, 1, self::input(1, 2), 7, self::now('2026-12-24 10:05:00'));

        $this->assertSame('saved', $result['status']);
        $this->assertSame(2, $result['sale']['revision']);
        $this->assertSame(105.0, $result['sale']['total']);
        $this->assertSame('2026-12-24 10:05:00', $this->store->sales[self::UUID]['updated']);
        $this->assertSame(2, $this->store->writes);
    }

    public function testStaleRevisionGetsTheServerStateAndOverwritesNothing(): void
    {
        $service = $this->service();
        $service->save(self::UUID, 1, 0, self::input(1), 7, self::now());
        $service->save(self::UUID, 1, 1, self::input(5), 7, self::now());

        // Druhé okno pořád vychází z revize 1 a chce jiné řádky.
        $result = $service->save(self::UUID, 1, 1, self::input(1, 1), 7, self::now());

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(2, $result['sale']['revision']);
        $this->assertSame(5.0, $result['sale']['rows'][0]['quantity']);
        $this->assertCount(1, $this->store->sales[self::UUID]['rows'], 'prohrané uložení nic nepřepsalo');
        $this->assertSame(2, $this->store->writes);
    }

    public function testTwoConcurrentFirstSavesEndWithOneSale(): void
    {
        $service = $this->service();
        // Mezi čtením a zápisem tohoto okna stihne první uložení jiné okno.
        $this->store->beforeWrite = function (InMemorySaleStore $store) use ($service): void {
            $service->save(self::UUID, 1, 0, self::input(3), 8, self::now());
        };

        $result = $service->save(self::UUID, 1, 0, self::input(1, 1), 7, self::now());

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(1, $result['sale']['revision']);
        $this->assertSame(3.0, $result['sale']['rows'][0]['quantity']);
        $this->assertSame(8, $this->store->sales[self::UUID]['user']);
        $this->assertSame(1, $this->store->writes);
    }

    public function testConcurrentSaveBetweenReadAndWriteIsAConflict(): void
    {
        $service = $this->service();
        $service->save(self::UUID, 1, 0, self::input(1), 7, self::now());
        $this->store->beforeWrite = function () use ($service): void {
            $service->save(self::UUID, 1, 1, self::input(4), 8, self::now());
        };

        $result = $service->save(self::UUID, 1, 1, self::input(2), 7, self::now());

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(4.0, $result['sale']['rows'][0]['quantity']);
        $this->assertSame(2, $result['sale']['revision']);
    }

    public function testRepeatedSaveOfTheSameRowsIsSavedWithoutAnotherWrite(): void
    {
        $service = $this->service();
        $first = $service->save(self::UUID, 1, 0, self::input(2), 7, self::now());

        // Odpověď se ztratila, okno posílá totéž znovu — první uložení i další.
        $again = $service->save(self::UUID, 1, 0, self::input(2), 7, self::now());
        $this->assertSame('saved', $again['status']);
        $this->assertSame($first['sale'], $again['sale']);

        $service->save(self::UUID, 1, 1, self::input(2, 1), 7, self::now());
        $repeat = $service->save(self::UUID, 1, 1, self::input(2, 1), 7, self::now());
        $this->assertSame('saved', $repeat['status']);
        $this->assertSame(2, $repeat['sale']['revision']);
        $this->assertSame(2, $this->store->writes, 'opakované odeslání nic nezapsalo');
    }

    public function testFinishedSaleCannotBeSavedOrCancelled(): void
    {
        $this->store->put(self::UUID, 1, [], 3, SaleState::DONE);

        $this->assertSame(['status' => 'done'], $this->service()->save(self::UUID, 1, 3, self::input(1), 7, self::now()));
        $this->assertSame(['status' => 'done'], $this->service()->save(self::UUID, 1, 0, self::input(1), 7, self::now()));
        $this->assertSame(['status' => 'done'], $this->service()->cancel(self::UUID, 1));
        $this->assertSame(SaleState::DONE, $this->store->sales[self::UUID]['state']);
        $this->assertSame(0, $this->store->writes);
    }

    public function testSaleBelongsToTheRegisterThatCreatedIt(): void
    {
        $service = $this->service();
        $service->save(self::UUID, 1, 0, self::input(1), 7, self::now());

        foreach ([
            fn () => $service->save(self::UUID, 2, 1, [], 7, self::now()),
            fn () => $service->save(self::UUID, 2, 0, [], 7, self::now()),
            fn () => $service->cancel(self::UUID, 2),
        ] as $call) {
            try {
                $call();
                $this->fail('cizí kasa prodej nesmí uložit ani zrušit');
            } catch (MiniAppInputException $e) {
                $this->assertSame('sale_register_mismatch', $e->details[0]['code']);
                $this->assertSame('Prodej patří jiné kase.', $e->details[0]['message']);
            }
        }
        $this->assertArrayHasKey(self::UUID, $this->store->sales);
        $this->assertSame(1, $this->store->writes);
    }

    public function testUnknownSaleWithARevisionIsMissing(): void
    {
        $result = $this->service()->save(self::UUID, 1, 4, self::input(1), 7, self::now());

        $this->assertSame(['status' => 'missing'], $result);
        $this->assertSame([], $this->store->sales, 'zrušený prodej se uložením neobnoví');
    }

    public function testSaleDeletedBetweenReadAndWriteIsMissing(): void
    {
        $service = $this->service();
        $service->save(self::UUID, 1, 0, self::input(1), 7, self::now());
        $this->store->beforeWrite = fn (InMemorySaleStore $store) => $store->delete(self::UUID);

        $this->assertSame(['status' => 'missing'], $service->save(self::UUID, 1, 1, self::input(2), 7, self::now()));
    }

    public function testRegisterOutsideSellingStatesDoesNotSave(): void
    {
        foreach ([3, 5, 99] as $registerId) {
            try {
                $this->service()->save(self::UUID, $registerId, 0, [], 7, self::now());
                $this->fail("kasa {$registerId} nesmí prodávat");
            } catch (MiniAppInputException $e) {
                $this->assertSame('register', $e->details[0]['field']);
                $this->assertSame('register_unavailable', $e->details[0]['code']);
            }
        }
        // Kasa V opravě prodává dál (U8).
        $this->assertSame('saved', $this->service()->save(self::UUID, 4, 0, [], 7, self::now())['status']);
    }

    public function testInvalidRowsSaveNothing(): void
    {
        try {
            $this->service()->save(self::UUID, 1, 0, [['key' => 'a', 'item' => 10, 'quantity' => 0]], 7, self::now());
            $this->fail('neplatný řádek');
        } catch (MiniAppInputException $e) {
            $this->assertSame('rows.0.quantity', $e->details[0]['field']);
        }
        $this->assertSame([], $this->store->sales);
    }

    public function testOperatorPriceFollowsTheRegisterSetting(): void
    {
        $rows = [['key' => 'a', 'item' => 10, 'quantity' => 1, 'price' => 40]];
        try {
            $this->service()->save(self::UUID, 1, 0, $rows, 7, self::now());
            $this->fail('kasa 1 cenu měnit nedovoluje');
        } catch (MiniAppInputException $e) {
            $this->assertSame('price_not_allowed', $e->details[0]['code']);
        }

        $this->registers->registers[1] = ['allow_price_change' => 1];
        $this->assertSame(40.0, $this->service()->save(self::UUID, 1, 0, $rows, 7, self::now())['sale']['total']);
    }

    public function testRowWithoutAButtonFollowsTheSearchSettingOfTheRegister(): void
    {
        $rows = [['key' => 'a', 'item' => 11, 'quantity' => 1]];
        $this->assertSame(30.0, $this->service()->save(self::UUID, 1, 0, $rows, 7, self::now())['sale']['total']);

        $this->registers->registers[2] = ['allow_item_search' => 0];
        try {
            $this->service()->save('22222222-2222-4333-8444-555555555555', 2, 0, $rows, 7, self::now());
            $this->fail('kasa 2 prodává jen z tlačítek');
        } catch (MiniAppInputException $e) {
            $this->assertSame('button_required', $e->details[0]['code']);
        }
    }

    public function testButtonOfAnotherRegisterIsNotAccepted(): void
    {
        $this->expectException(MiniAppInputException::class);
        $this->service()->save(self::UUID, 2, 0, self::input(1), 7, self::now());
    }

    public function testCancelRemovesTheSaleAndIsRepeatable(): void
    {
        $service = $this->service();
        $service->save(self::UUID, 1, 0, self::input(1), 7, self::now());

        $this->assertSame(['status' => 'cancelled'], $service->cancel(self::UUID, 1));
        $this->assertSame([], $this->store->sales);
        $this->assertSame(['status' => 'cancelled'], $service->cancel(self::UUID, 1), 'opakované zrušení není chyba');
    }
}
