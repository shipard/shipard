<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Core\Exchange\Common\ApplyResult;
use Shipard\Module\Economy\Pos\Sale\SalePayment;
use Shipard\Module\Economy\Pos\Sale\SaleState;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Úhrada prodeje (#222 U33–U38): prodejka a dokončení prodeje jsou jedna
 * transakce, opakovaná i souběžná úhrada vrátí tutéž prodejku, jiná revize
 * nebo částka nic nezaloží a odmítnutá prodejka nechá prodej rozpracovaný.
 */
class SalePaymentTest extends TestCase
{
    use PosTestSupport;

    private const string UUID = '11111111-2222-4333-8444-555555555555';

    private InMemorySaleStore $store;
    private FakeRegisters $registers;
    private FakeSaleDocuments $documents;

    /** @var array<int, array<string, mixed>> položky podle id */
    private array $items;

    protected function setUp(): void
    {
        $this->store = new InMemorySaleStore();
        $this->documents = new FakeSaleDocuments($this->store);
        $this->registers = new FakeRegisters(registers: [
            1 => ['cash_desk' => 4, 'pay_card' => 1],
            2 => ['cash_desk' => 4],
            5 => ['cash_desk' => 4, 'docState' => 70],
        ]);
        $this->items = [
            10 => self::item(),
            11 => self::item(['code' => 'CAJ', 'name' => 'Čaj', 'vat_group' => 2, 'sales_price_with_vat' => '30.0000']),
        ];
    }

    /** @param array{id?: int, partner?: ?int}|null $terminal */
    private function payment(bool $vatPayer = true, ?array $terminal = ['id' => 3, 'partner' => 8]): SalePayment
    {
        return new SalePayment(
            $this->store,
            $this->registers,
            $this->availability($this->items, $vatPayer),
            $this->payables($terminal),
            $this->documents,
            Texts::of($this->posConfig()),
        );
    }

    private static function now(string $time = '2026-12-24 18:30:00'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Prague'));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(float $price = 45.5): array
    {
        return [
            ['key' => 'a', 'item' => 10, 'button' => 1, 'text' => 'Espresso', 'unit' => 'ks', 'quantity' => 1.0, 'unitPrice' => $price, 'amount' => $price, 'priceSource' => 'operator'],
            ['key' => 'b', 'item' => 11, 'button' => null, 'text' => 'Čaj', 'unit' => 'ks', 'quantity' => 2.0, 'unitPrice' => 30.0, 'amount' => 60.0, 'priceSource' => 'item'],
        ];
    }

    /** Prodej za 105,50: hotově 106, kartou 105,50. */
    private function sale(int $register = 1, int $revision = 3): void
    {
        $this->store->put(self::UUID, $register, self::rows(), $revision);
    }

    private function refused(\Closure $pay): MiniAppInputException
    {
        try {
            $pay();
        } catch (MiniAppInputException $e) {
            return $e;
        }
        $this->fail('úhrada měla vstup odmítnout');
    }

    // ── Zaplaceno ───────────────────────────────────────────────────────────

    public function testCashPaymentCreatesTheReceiptAndCompletesTheSale(): void
    {
        $this->sale();

        $result = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame([
            'status' => 'paid',
            'sale'   => [
                'uuid'  => self::UUID,
                'state' => 'done',
                'paid'  => [
                    'docId' => 501, 'docNumber' => 'PR-501', 'method' => 'cash', 'amount' => 106.0,
                    'completedAt' => '2026-12-24 18:30:00',
                ],
            ],
        ], $result);

        $instruction = $this->documents->applied[0];
        $this->assertSame(['kind' => 'pos', 'ref' => self::UUID], $instruction['source']);
        $this->assertSame(4, $instruction['cashDesk'], 'pokladna kasy');
        $this->assertSame(['issueDate' => '2026-12-24'], $instruction['dates'], 'dnešek zdroje dat v okamžiku úhrady');
        $this->assertSame(['method' => 'cash'], $instruction['payment']);
        $this->assertSame(['mode' => 'fromTotal'], $instruction['vat']);
        $this->assertSame(['totalAmount' => 106.0], $instruction['totals'], 'viděná částka je kontrolní součet');
        $this->assertCount(2, $instruction['rows']);

        $stored = $this->store->sales[self::UUID];
        $this->assertSame(SaleState::DONE, $stored['state']);
        $this->assertSame(501, $stored['doc']);
        $this->assertSame('cash', $stored['method']);
        $this->assertSame(106.0, $stored['paid']);
        $this->assertSame(1, $this->store->locked, 'prodej se v transakci čte se zámkem řádku');
        $this->assertSame([1, 1, 0], [$this->documents->locks, $this->documents->unlocks, $this->documents->rollbacks]);
    }

    public function testCardPaymentIsNotRounded(): void
    {
        $this->sale();

        $result = $this->payment()->pay(self::UUID, 1, 3, 'card', 105.5, self::now());

        $this->assertSame('paid', $result['status']);
        $this->assertSame('card', $result['sale']['paid']['method']);
        $this->assertSame(105.5, $result['sale']['paid']['amount']);
        $this->assertSame(['method' => 'card'], $this->documents->applied[0]['payment']);
    }

    public function testNonPayerSellsWithoutVat(): void
    {
        // Neplátce daňové skupiny neřeší — položka bez skupiny úhradu nezastaví.
        $this->items[10]['vat_group'] = null;
        $this->sale();

        $result = $this->payment(vatPayer: false)->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame('paid', $result['status']);
        $this->assertSame(['mode' => 'none'], $this->documents->applied[0]['vat']);
    }

    // ── Opakování a souběh ──────────────────────────────────────────────────

    public function testRepeatedPaymentReturnsTheSameReceipt(): void
    {
        $this->sale();
        $payment = $this->payment();
        $first = $payment->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        // Ztracená odpověď: obrazovka pošle totéž znovu — i s jinou částkou a úhradou.
        $again = $payment->pay(self::UUID, 1, 3, 'cash', 106.0, self::now('2026-12-24 18:31:00'));
        $other = $payment->pay(self::UUID, 1, 1, 'card', 1.0, self::now('2026-12-24 18:32:00'));

        $this->assertSame($first, $again);
        $this->assertSame($first, $other, 'dokončený prodej vrací prodejku, kterou má');
        $this->assertCount(1, $this->documents->applied, 'prodejka vznikla jednou');
        $this->assertCount(1, $this->documents->docs);
        $this->assertSame(1, $this->documents->locks, 'dokončený prodej se nezamyká');
    }

    public function testRepeatedPaymentReturnsTheReceiptWhateverTheStateOfTheRegister(): void
    {
        $this->sale();
        $first = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        // U44: odpověď se ztratila a kasu mezitím někdo dal do archivu, do
        // koše, vrátil do Konceptu — nebo už není vůbec.
        foreach ([70, 90, 10, null] as $state) {
            if ($state === null) {
                unset($this->registers->registers[1]);
            } else {
                $this->registers->registers[1]['docState'] = $state;
            }

            $again = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now('2026-12-24 18:31:00'));

            $this->assertSame($first, $again, 'stav kasy ' . var_export($state, true));
        }
        $this->assertCount(1, $this->documents->applied, 'prodejka vznikla jednou');
        $this->assertSame(1, $this->documents->locks);
    }

    public function testPaidSaleOfAnotherRegisterIsStillAnError(): void
    {
        $this->sale();
        $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        // Kasa, která prodává, i kasa, kterou server nezná.
        foreach ([2, 99] as $register) {
            $e = $this->refused(fn () => $this->payment()->pay(self::UUID, $register, 3, 'cash', 106.0, self::now()));
            $this->assertSame('sale_register_mismatch', $e->details[0]['code'], 'kasa ' . $register);
        }
    }

    public function testOpenSaleStillNeedsARegisterThatSells(): void
    {
        $this->sale();
        $this->registers->registers[1]['docState'] = 70;

        $e = $this->refused(fn () => $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now()));

        $this->assertSame('register_unavailable', $e->details[0]['code']);
        $this->assertSame([], $this->documents->applied);
        $this->assertTrue($this->store->find(self::UUID)?->isOpen(), 'prodej zůstává rozpracovaný');
    }

    public function testPaymentThatLostTheRaceReturnsTheReceiptOfTheWinner(): void
    {
        $this->sale();
        $payment = $this->payment();
        // Tohle volání čeká na zámek, který drží jiné — to mezitím zaplatí.
        $this->documents->whileWaiting = function () use ($payment): void {
            $payment->pay(self::UUID, 1, 3, 'cash', 106.0, self::now('2026-12-24 18:29:59'));
        };

        $result = $payment->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame('paid', $result['status']);
        $this->assertSame(501, $result['sale']['paid']['docId']);
        $this->assertSame('2026-12-24 18:29:59', $result['sale']['paid']['completedAt']);
        $this->assertCount(1, $this->documents->applied, 'druhá prodejka nevznikla');
        $this->assertCount(1, $this->documents->docs);
        $this->assertSame(SaleState::DONE, $this->store->sales[self::UUID]['state']);
        $this->assertSame($this->documents->locks, $this->documents->unlocks);
    }

    public function testPaymentOfASaleBeingPaidElsewhereIsBusy(): void
    {
        $this->sale();
        $this->documents->busy = true;

        $this->assertSame(['status' => 'busy'], $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now()));
        $this->assertSame([], $this->documents->applied);
        $this->assertSame(0, $this->documents->unlocks, 'zámek, který volání nedostalo, neuvolňuje');
        $this->assertSame(SaleState::OPEN, $this->store->sales[self::UUID]['state']);
    }

    public function testSaleChangedBetweenTheCheckAndTheTransactionIsAConflict(): void
    {
        $this->sale();
        // Jiné okno prodej uloží ve chvíli, kdy úhrada čeká na zámek.
        $this->documents->whileWaiting = function (): void {
            $this->store->put(self::UUID, 1, self::rows(50.0), 4);
        };

        $result = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(4, $result['sale']['revision']);
        $this->assertSame(110.0, $result['sale']['payables']['cash']['amount']);
        $this->assertSame([], $this->documents->applied);
        $this->assertSame(1, $this->documents->unlocks);
    }

    // ── Nic nevznikne ───────────────────────────────────────────────────────

    public function testStaleRevisionIsAConflictWithTheStateOfTheServer(): void
    {
        $this->sale(revision: 4);

        $result = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame('conflict', $result['status']);
        $this->assertSame(4, $result['sale']['revision']);
        $this->assertCount(2, $result['sale']['rows']);
        $this->assertSame(106.0, $result['sale']['payables']['cash']['amount']);
        $this->assertSame([], $this->documents->applied);
        $this->assertSame(0, $this->documents->locks);
    }

    public function testAmountTheOperatorDidNotSeeIsAConflict(): void
    {
        $this->sale();
        $payment = $this->payment();

        // Hotově je 106, ne 105,50 — a kartou 105,50, ne 106.
        foreach ([['cash', 105.5], ['card', 106.0], ['cash', 105.99]] as [$method, $amount]) {
            $result = $payment->pay(self::UUID, 1, 3, $method, $amount, self::now());
            $this->assertSame('conflict', $result['status'], "{$method} {$amount}");
            $this->assertSame(106.0, $result['sale']['payables']['cash']['amount']);
            $this->assertSame(105.5, $result['sale']['payables']['card']['amount']);
        }
        $this->assertSame([], $this->documents->applied);
        $this->assertSame(SaleState::OPEN, $this->store->sales[self::UUID]['state']);
    }

    public function testSaleTheServerDoesNotKnowIsMissing(): void
    {
        $this->assertSame(['status' => 'missing'], $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now()));
    }

    public function testItemThatLostItsVatGroupStopsThePaymentAtItsRow(): void
    {
        // Řádek v prodeji je, ale položka mezitím přišla o skupinu (U37);
        // druhá je v archivu — to úhradě nebrání.
        $this->items[11]['vat_group'] = null;
        $this->items[10]['docState'] = 70;
        $this->sale();

        $result = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame([
            'status'  => 'refused',
            'details' => [[
                'field' => 'rows.1', 'code' => 'item_noVatGroup',
                'message' => 'Položku nejde prodat: bez daňové skupiny.',
            ]],
        ], $result);
        $this->assertSame([], $this->documents->applied, 'jinak by se tiše prodala se základní sazbou');
        $this->assertSame(SaleState::OPEN, $this->store->sales[self::UUID]['state']);
    }

    public function testVatGroupWithoutCodeOrRateStopsThePaymentToo(): void
    {
        $this->items[10]['vat_group'] = 5;
        $this->items[11]['vat_group'] = 6;
        $this->sale();

        $result = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame('refused', $result['status']);
        $this->assertSame(
            [['rows.0', 'item_noVatCode'], ['rows.1', 'item_noVatRate']],
            array_map(static fn (array $d): array => [$d['field'], $d['code']], $result['details']),
        );
    }

    public function testRefusedReceiptLeavesTheSaleInProgressAndSaysWhyInTheWordsOfTheDocument(): void
    {
        $this->sale();
        $this->documents->refusal = ApplyResult::error('validation_failed', 'Validace dokladu selhala.', ['_resolve' => ['issues' => [
            ['severity' => 'error', 'path' => 'dates.accountingDate', 'code' => 'fiscal_period_closed', 'message' => 'Účetní období je uzavřené.'],
            ['severity' => 'error', 'path' => 'rows.1.vat.code', 'code' => 'vat_code_missing', 'message' => 'Řádek nemá kód DPH.'],
            ['severity' => 'warning', 'path' => 'rows.0.item', 'code' => 'something', 'message' => 'Jen upozornění.'],
        ]]]);

        $result = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame([
            'status'  => 'refused',
            'details' => [
                ['field' => '_form', 'code' => 'fiscal_period_closed', 'message' => 'Účetní období je uzavřené.'],
                ['field' => 'rows.1', 'code' => 'vat_code_missing', 'message' => 'Řádek nemá kód DPH.'],
            ],
        ], $result);
        $this->assertSame(SaleState::OPEN, $this->store->sales[self::UUID]['state']);
        $this->assertSame([1, 1], [$this->documents->rollbacks, $this->documents->unlocks]);

        // Po nápravě jde tentýž prodej zaplatit.
        $this->documents->refusal = null;
        $this->assertSame('paid', $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now())['status']);
    }

    public function testRefusalWithoutIssuesSaysTheErrorOfTheInstruction(): void
    {
        $this->sale();
        $this->documents->refusal = ApplyResult::error('cash_desk_series_missing', 'Pokladna nemá číselnou řadu prodejek.');

        $result = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame(
            [['field' => '_form', 'code' => 'cash_desk_series_missing', 'message' => 'Pokladna nemá číselnou řadu prodejek.']],
            $result['details'],
        );
    }

    public function testInternalErrorOfTheInstructionIsNotAReasonForTheOperator(): void
    {
        $this->sale();
        $this->documents->refusal = ApplyResult::error('internal_error', 'SQLSTATE[HY000]', [], statusCode: 500);

        try {
            $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());
            $this->fail('vnitřní chyba uložení má skončit výjimkou');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('SQLSTATE[HY000]', $e->getMessage());
        }
        $this->assertSame(SaleState::OPEN, $this->store->sales[self::UUID]['state']);
        $this->assertSame(1, $this->documents->unlocks);
    }

    public function testFailureBetweenTheReceiptAndTheCompletionLeavesNeither(): void
    {
        $this->sale();
        $this->store->failComplete = true;

        try {
            $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());
            $this->fail('nedokončený prodej po vzniku prodejky má skončit výjimkou');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not be completed', $e->getMessage());
        }

        $this->assertCount(1, $this->documents->applied, 'prodejka se uložit zkusila');
        $this->assertSame([], $this->documents->docs, 'a transakce ji vrátila');
        $this->assertSame(SaleState::OPEN, $this->store->sales[self::UUID]['state']);
        $this->assertArrayNotHasKey('doc', $this->store->sales[self::UUID]);
        $this->assertSame([1, 1], [$this->documents->rollbacks, $this->documents->unlocks]);
    }

    public function testReceiptThatComesToAnotherAmountIsNotKept(): void
    {
        // Kontrolní součet pokynu snese haléř; úhrada ne.
        $this->sale();
        $this->documents->computedTotal = 105.99;

        $result = $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now());

        $this->assertSame('refused', $result['status']);
        $this->assertSame('_form', $result['details'][0]['field']);
        $this->assertSame('amount_mismatch', $result['details'][0]['code']);
        $this->assertSame('Prodejka vychází na 105.99, k úhradě bylo 106.00 — nic nevzniklo.', $result['details'][0]['message']);
        $this->assertSame([], $this->documents->docs);
        $this->assertSame(SaleState::OPEN, $this->store->sales[self::UUID]['state']);
    }

    // ── Chyby vstupu ────────────────────────────────────────────────────────

    public function testEmptySaleCannotBePaid(): void
    {
        $this->store->put(self::UUID, 1, [], 1);

        $e = $this->refused(fn () => $this->payment()->pay(self::UUID, 1, 1, 'cash', 0.0, self::now()));

        $this->assertSame('sale_empty', $e->details[0]['code']);
        $this->assertSame('Prázdný prodej zaplatit nejde.', $e->details[0]['message']);
    }

    public function testRegisterThatDoesNotSellCannotTakeAPayment(): void
    {
        $this->sale(register: 5);

        foreach ([5, 99] as $register) {
            $e = $this->refused(fn () => $this->payment()->pay(self::UUID, $register, 3, 'cash', 106.0, self::now()));
            $this->assertSame('register_unavailable', $e->details[0]['code']);
        }
        $this->assertSame([], $this->documents->applied);
    }

    public function testSaleOfAnotherRegisterCannotBePaid(): void
    {
        $this->sale(register: 2);

        $e = $this->refused(fn () => $this->payment()->pay(self::UUID, 1, 3, 'cash', 106.0, self::now()));

        $this->assertSame('sale_register_mismatch', $e->details[0]['code']);
    }

    public function testPaymentTheRegisterDoesNotAcceptIsRefused(): void
    {
        // Kasa 2 kartu nepřijímá.
        $this->sale(register: 2);
        $e = $this->refused(fn () => $this->payment()->pay(self::UUID, 2, 3, 'card', 105.5, self::now()));
        $this->assertSame(['method', 'method_unavailable', 'Tuhle úhradu kasa nepřijímá.'], array_values($e->details[0]));

        // Kasa 1 ji přijímá, ale pokladna nemá terminál — důvod slovy (U32).
        $this->sale();
        $e = $this->refused(fn () => $this->payment(terminal: null)->pay(self::UUID, 1, 3, 'card', 105.5, self::now()));
        $this->assertSame('method_unavailable', $e->details[0]['code']);
        $this->assertSame('Pokladna této kasy nemá výchozí platební terminál.', $e->details[0]['message']);

        $e = $this->refused(fn () => $this->payment()->pay(self::UUID, 1, 3, 'cheque', 105.5, self::now()));
        $this->assertSame(['method', 'invalid'], [$e->details[0]['field'], $e->details[0]['code']]);
        $this->assertSame([], $this->documents->applied);
    }
}
