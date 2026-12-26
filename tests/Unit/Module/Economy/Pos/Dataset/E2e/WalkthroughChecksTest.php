<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Dataset\E2e;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Core\Exchange\Dataset\Verify\CheckResult;
use Shipard\Module\Core\Exchange\Dataset\Verify\CheckStatus;
use Shipard\Module\Economy\Pos\Dataset\E2e\PerformedSales;
use Shipard\Module\Economy\Pos\Dataset\E2e\SalesSnapshot;
use Shipard\Module\Economy\Pos\Dataset\E2e\WalkthroughChecks;

/**
 * Ověření průchodu kasy na serveru (#224 U19) nad umělými daty: dva prodeje
 * scénáře (hotově a kartou) a snímek zdroje dat, který jim odpovídá. Každý
 * test snímek nebo zápis scénáře v jednom místě pokazí a čeká nález právě
 * v té kontrole, které se týká.
 */
final class WalkthroughChecksTest extends TestCase
{
    private const string UUID_CASH = '11111111-2222-4333-8444-555555555555';
    private const string UUID_CARD = '66666666-7777-4888-8999-000000000000';

    /** @return array<string, mixed> */
    private static function performed(): array
    {
        return [
            'sales' => [
                [
                    'step' => 'pos:cash', 'register' => 'HLAVNI', 'method' => 'cash', 'amount' => 47, 'total' => 46.9,
                    'number' => 'P-0001', 'docId' => 11,
                    'rows' => [['item' => 'KOLAC', 'quantity' => 2, 'price' => 20], ['item' => 'SYR', 'quantity' => 0.35, 'price' => 19.7143]],
                ],
                [
                    'step' => 'pos:card', 'register' => 'HLAVNI', 'method' => 'card', 'amount' => 69.9, 'total' => 69.9,
                    'number' => 'P-0002', 'docId' => 12,
                    'rows' => [['item' => 'KAVA', 'quantity' => 1, 'price' => 45], ['item' => 'MLEKO', 'quantity' => 1, 'price' => 24.9]],
                ],
            ],
            'cancelled' => 1,
        ];
    }

    /** @return array<string, mixed> */
    private static function snapshot(): array
    {
        return [
            'receipts' => [
                11 => ['id' => 11, 'number' => 'P-0001', 'docState' => 40, 'accountingState' => 1, 'total' => 47.0, 'method' => 0, 'cashDesk' => 3, 'terminal' => null, 'balancePartner' => null, 'sourceRef' => self::UUID_CASH],
                12 => ['id' => 12, 'number' => 'P-0002', 'docState' => 40, 'accountingState' => 1, 'total' => 69.9, 'method' => 2, 'cashDesk' => 3, 'terminal' => 5, 'balancePartner' => 8, 'sourceRef' => self::UUID_CARD],
            ],
            'rows' => [
                11 => [['item' => 'KOLAC', 'quantity' => 2.0, 'price' => 20.0], ['item' => 'SYR', 'quantity' => 0.35, 'price' => 19.7143]],
                12 => [['item' => 'KAVA', 'quantity' => 1.0, 'price' => 45.0], ['item' => 'MLEKO', 'quantity' => 1.0, 'price' => 24.9]],
            ],
            'journal' => [
                11 => ['rows' => 4, 'errors' => 0, 'debit' => 47.0, 'credit' => 47.0],
                12 => ['rows' => 3, 'errors' => 0, 'debit' => 69.9, 'credit' => 69.9],
            ],
            'sales' => [
                ['uuid' => self::UUID_CASH, 'register' => 'HLAVNI', 'state' => 'done', 'doc' => 11, 'method' => 'cash', 'paid' => 47.0],
                ['uuid' => self::UUID_CARD, 'register' => 'HLAVNI', 'state' => 'done', 'doc' => 12, 'method' => 'card', 'paid' => 69.9],
            ],
            'registers' => ['HLAVNI' => 3, 'STANEK' => 4],
            'terminals' => [5 => 8],
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed>|null $performed
     * @return array<string, CheckResult>
     */
    private static function check(array $snapshot, ?array $performed = null): array
    {
        $results = WalkthroughChecks::run(
            PerformedSales::fromArray($performed ?? self::performed()),
            new SalesSnapshot($snapshot['receipts'], $snapshot['rows'], $snapshot['journal'], $snapshot['sales'], $snapshot['registers'], $snapshot['terminals']),
        );
        $byId = [];
        foreach ($results as $result) {
            $byId[$result->id] = $result;
        }
        return $byId;
    }

    /**
     * Nález jen v jmenované kontrole, ostatní v pořádku.
     *
     * @param array<string, CheckResult> $results
     * @param list<string> $contains kousky textu, které rozdíly kontroly nesou
     */
    private function assertOnlyDiff(array $results, string $id, array $contains): void
    {
        foreach ($results as $result) {
            $expected = $result->id === $id ? CheckStatus::Diff : CheckStatus::Ok;
            $this->assertSame($expected, $result->status, $result->id . ': ' . implode(' | ', $result->differences));
        }
        $text = implode("\n", $results[$id]->differences);
        foreach ($contains as $piece) {
            $this->assertStringContainsString($piece, $text);
        }
    }

    public function testMatchingDataPassEveryCheck(): void
    {
        $results = self::check(self::snapshot());

        $this->assertSame(
            [WalkthroughChecks::RECEIPTS, WalkthroughChecks::CONTENT, WalkthroughChecks::STATE, WalkthroughChecks::JOURNAL, WalkthroughChecks::CARD, WalkthroughChecks::SALES],
            array_keys($results),
        );
        foreach ($results as $result) {
            $this->assertSame(CheckStatus::Ok, $result->status, $result->id . ': ' . implode(' | ', $result->differences));
            $this->assertNull($result->reason);
        }
        $this->assertSame(['prodejů scénáře 2, prodejek z kasy v databázi 2'], $results[WalkthroughChecks::RECEIPTS]->notes);
        $this->assertSame(['prodejů kartou 1'], $results[WalkthroughChecks::CARD]->notes);
        $this->assertSame(['zrušených prodejů scénáře 1, rozepsaných prodejů v databázi 0'], $results[WalkthroughChecks::SALES]->notes);
    }

    public function testMissingReceiptIsReportedOnceByTheReceiptsCheck(): void
    {
        $snapshot = self::snapshot();
        unset($snapshot['receipts'][12], $snapshot['rows'][12], $snapshot['journal'][12], $snapshot['sales'][1]);
        $snapshot['sales'] = array_values($snapshot['sales']);

        $results = self::check($snapshot);

        $this->assertOnlyDiff($results, WalkthroughChecks::RECEIPTS, ['prodej pos:card (P-0002): prodejka s id 12 v databázi není']);
        $this->assertCount(1, $results[WalkthroughChecks::RECEIPTS]->differences);
    }

    public function testExtraReceiptIsADifference(): void
    {
        $snapshot = self::snapshot();
        $snapshot['receipts'][13] = ['id' => 13, 'number' => 'P-0003', 'docState' => 40, 'accountingState' => 1, 'total' => 69.9, 'method' => 2, 'cashDesk' => 3, 'terminal' => 5, 'balancePartner' => 8, 'sourceRef' => 'jiny'];
        // Její dokončený prodej se nehlásí podruhé — prodejku navíc říká jedna kontrola.
        $snapshot['sales'][] = ['uuid' => 'jiny', 'register' => 'HLAVNI', 'state' => 'done', 'doc' => 13, 'method' => 'card', 'paid' => 69.9];

        $results = self::check($snapshot);

        $this->assertOnlyDiff($results, WalkthroughChecks::RECEIPTS, ['prodejka P-0003 (id 13) není mezi prodeji scénáře — prodejka navíc']);
        $this->assertSame(['prodejů scénáře 2, prodejek z kasy v databázi 3'], $results[WalkthroughChecks::RECEIPTS]->notes);
    }

    public function testReceiptIsFoundByNumberWhenTheScreenGaveNoId(): void
    {
        $performed = self::performed();
        $performed['sales'][0]['docId'] = null;

        $results = self::check(self::snapshot(), $performed);
        foreach ($results as $result) {
            $this->assertSame(CheckStatus::Ok, $result->status, $result->id);
        }

        $performed['sales'][0]['number'] = 'P-9999';
        $results = self::check(self::snapshot(), $performed);
        $this->assertSame(CheckStatus::Diff, $results[WalkthroughChecks::RECEIPTS]->status);
        $text = implode("\n", $results[WalkthroughChecks::RECEIPTS]->differences);
        $this->assertStringContainsString('prodej pos:cash (P-9999): prodejka s tímto číslem v databázi není', $text);
        $this->assertStringContainsString('prodejka P-0001 (id 11) není mezi prodeji scénáře', $text);
    }

    public function testOtherNumberThanTheScreenShowedIsADifference(): void
    {
        $snapshot = self::snapshot();
        $snapshot['receipts'][11]['number'] = 'P-0077';

        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::RECEIPTS, ['prodejka s id 11 má v databázi číslo P-0077']);
    }

    public function testTwoSalesCannotShareOneReceipt(): void
    {
        $performed = self::performed();
        $performed['sales'][1]['docId'] = 11;
        $performed['sales'][1]['number'] = 'P-0001';

        $results = self::check(self::snapshot(), $performed);

        $text = implode("\n", $results[WalkthroughChecks::RECEIPTS]->differences);
        $this->assertStringContainsString('prodejka P-0001 už patří prodeji pos:cash (P-0001)', $text);
        $this->assertStringContainsString('prodejka P-0002 (id 12) není mezi prodeji scénáře', $text);
    }

    public function testNoPerformedSaleIsADifferenceNotAnEmptyPass(): void
    {
        $results = self::check(
            ['receipts' => [], 'rows' => [], 'journal' => [], 'sales' => [], 'registers' => ['HLAVNI' => 3], 'terminals' => []],
            ['sales' => [], 'cancelled' => 0],
        );

        $this->assertOnlyDiff($results, WalkthroughChecks::RECEIPTS, ['scénář nezapsal žádný zaplacený prodej']);
    }

    public function testOtherAmountIsADifference(): void
    {
        $snapshot = self::snapshot();
        $snapshot['receipts'][11]['total'] = 46.9;

        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::CONTENT, ['prodej pos:cash (P-0001): zaplaceno 47,00, prodejka je na 46,90']);
    }

    public function testOtherPaymentMethodIsADifference(): void
    {
        $snapshot = self::snapshot();
        $snapshot['receipts'][11]['method'] = 2;

        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::CONTENT, ['prodej pos:cash (P-0001): úhrada hotově, prodejka má způsob úhrady 2']);
    }

    public function testReceiptOnAnotherCashDeskIsADifference(): void
    {
        $snapshot = self::snapshot();
        $snapshot['receipts'][12]['cashDesk'] = 4;
        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::CONTENT, ['prodej pos:card (P-0002): prodejka není na pokladně kasy HLAVNI']);

        $snapshot = self::snapshot();
        unset($snapshot['registers']['HLAVNI']);
        $results = self::check($snapshot);
        $this->assertStringContainsString('kasa HLAVNI v databázi není', implode("\n", $results[WalkthroughChecks::CONTENT]->differences));
    }

    public function testRowsAreComparedByItemQuantityAndPrice(): void
    {
        $snapshot = self::snapshot();
        $snapshot['rows'][11][0]['quantity'] = 3.0;
        $snapshot['rows'][11][1]['price'] = 19.72;
        $snapshot['rows'][12][1]['item'] = 'CAJ';

        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::CONTENT, [
            'prodej pos:cash (P-0001): řádek 1 (KOLAC): prodáno množství 2, prodejka má 3',
            'prodej pos:cash (P-0001): řádek 2 (SYR): prodáno za 19,7143, prodejka má cenu 19,72',
            'prodej pos:card (P-0002): řádek 2: prodána položka MLEKO, prodejka má CAJ',
        ]);
    }

    public function testOtherRowCountIsOneDifference(): void
    {
        $snapshot = self::snapshot();
        $snapshot['rows'][11][] = ['item' => null, 'quantity' => 1.0, 'price' => 1.0];
        unset($snapshot['rows'][12]);

        $results = self::check($snapshot);

        $this->assertSame(
            ['prodej pos:cash (P-0001): prodáno řádků 2, prodejka jich má 3', 'prodej pos:card (P-0002): prodáno řádků 2, prodejka jich má 0'],
            $results[WalkthroughChecks::CONTENT]->differences,
        );
    }

    public function testReceiptOutsideConfirmedStateOrNotAccountedIsADifference(): void
    {
        $snapshot = self::snapshot();
        $snapshot['receipts'][11]['docState'] = 10;
        $snapshot['receipts'][12]['accountingState'] = 2;

        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::STATE, [
            'prodej pos:cash (P-0001): prodejka není ve stavu V pořádku (stav 10)',
            'prodej pos:card (P-0002): prodejka není zaúčtovaná (stav účtování 2)',
        ]);
    }

    public function testJournalMustExistHaveNoErrorRowAndBalance(): void
    {
        $snapshot = self::snapshot();
        unset($snapshot['journal'][11]);
        $snapshot['journal'][12] = ['rows' => 3, 'errors' => 1, 'debit' => 69.9, 'credit' => 62.09];

        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::JOURNAL, [
            'prodej pos:cash (P-0001): prodejka nemá v deníku žádný řádek',
            'prodej pos:card (P-0002): deník má chybové řádky (1)',
            'prodej pos:card (P-0002): deník není vyrovnaný — MD 69,90, Dal 62,09',
        ]);
    }

    public function testCardReceiptNeedsTheTerminalAndItsPerson(): void
    {
        $snapshot = self::snapshot();
        $snapshot['receipts'][12]['terminal'] = null;
        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::CARD, ['prodej pos:card (P-0002): prodejka placená kartou nemá platební terminál']);

        $snapshot = self::snapshot();
        $snapshot['receipts'][12]['balancePartner'] = null;
        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::CARD, ['osoba pro saldokonto není osoba platebního terminálu']);

        $snapshot = self::snapshot();
        $snapshot['terminals'][5] = null;
        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::CARD, ['platební terminál prodejky nemá osobu']);

        $snapshot = self::snapshot();
        $snapshot['terminals'] = [];
        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::CARD, ['platební terminál prodejky v databázi není']);
    }

    public function testOpenSaleLeftOnTheRegisterIsADifference(): void
    {
        $snapshot = self::snapshot();
        $snapshot['sales'][] = ['uuid' => 'aaaaaaaa-0000-4000-8000-000000000000', 'register' => 'STANEK', 'state' => 'open', 'doc' => null, 'method' => null, 'paid' => null];

        $results = self::check($snapshot);

        $this->assertOnlyDiff($results, WalkthroughChecks::SALES, ['na kase STANEK zůstal rozepsaný prodej aaaaaaaa-0000-4000-8000-000000000000']);
        $this->assertSame(['zrušených prodejů scénáře 1, rozepsaných prodejů v databázi 1'], $results[WalkthroughChecks::SALES]->notes);
    }

    public function testDoneSaleMustMatchTheReceiptOfTheScenario(): void
    {
        $snapshot = self::snapshot();
        $snapshot['sales'][0]['method'] = 'card';
        $snapshot['sales'][0]['paid'] = 46.9;
        $snapshot['sales'][1]['register'] = 'STANEK';
        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::SALES, [
            'prodej pos:cash (P-0001): dokončený prodej má úhradu card',
            'prodej pos:cash (P-0001): dokončený prodej má zaplaceno 46,90',
            'prodej pos:card (P-0002): dokončený prodej je na kase STANEK',
        ]);

        // Prodejka z jiného prodeje, než který na ni ukazuje (dvojí úhrada přepsala doklad prodeje).
        $snapshot = self::snapshot();
        $snapshot['receipts'][12]['sourceRef'] = self::UUID_CARD . '-x';
        $this->assertOnlyDiff(self::check($snapshot), WalkthroughChecks::SALES, ['prodej pos:card (P-0002): prodejka nevznikla z dokončeného prodeje, který na ni ukazuje']);
    }

    public function testDoneSalesWithoutOrBesideTheReceiptAreDifferences(): void
    {
        $snapshot = self::snapshot();
        $snapshot['sales'][1]['doc'] = 99;
        $snapshot['sales'][] = ['uuid' => 'bbbbbbbb-0000-4000-8000-000000000000', 'register' => 'HLAVNI', 'state' => 'done', 'doc' => 11, 'method' => 'cash', 'paid' => 47.0];

        $results = self::check($snapshot);

        $this->assertOnlyDiff($results, WalkthroughChecks::SALES, [
            'prodej pos:cash (P-0001): prodejku nese víc dokončených prodejů kasy (2)',
            'prodej pos:card (P-0002): k prodejce není dokončený prodej kasy',
            'dokončený prodej ' . self::UUID_CARD . ' kasy HLAVNI ukazuje na doklad 99, který není prodejkou z kasy',
        ]);
    }
}
