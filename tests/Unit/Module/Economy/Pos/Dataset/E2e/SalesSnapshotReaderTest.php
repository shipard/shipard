<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Dataset\E2e;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\E2e\DatasetWalkthrough;
use Shipard\Module\Core\Exchange\Dataset\E2e\WalkthroughVerifyContext;
use Shipard\Module\Core\Exchange\Dataset\Verify\CheckStatus;
use Shipard\Module\Economy\Pos\Dataset\E2e\SalesSnapshotReader;
use Shipard\Module\Economy\Pos\Dataset\PosRegistersSection;

/**
 * Čtečka snímku pro ověření průchodu kasy (#224 U19): co se ptá databáze
 * a jak z řádků skládá {@see \Shipard\Module\Economy\Pos\Dataset\E2e\SalesSnapshot};
 * a sekce kas, která čtečku s kontrolami spojuje. Dotazy samy ověřuje živý
 * průchod `dataset-e2e`.
 */
final class SalesSnapshotReaderTest extends TestCase
{
    private const string UUID = '11111111-2222-4333-8444-555555555555';

    /**
     * Databáze, která odpovídá podle tabulky v dotazu; `$asked` sbírá dotazy.
     *
     * @param array<string, list<array<string, mixed>>> $tables
     * @param list<list<mixed>> $asked
     */
    private function db(array $tables, array &$asked): DataSourceConnection
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(function (mixed ...$args) use ($tables, &$asked): array {
            $asked[] = $args;
            foreach ($tables as $table => $rows) {
                if (str_contains((string) $args[0], "FROM [{$table}]")) {
                    return $rows;
                }
            }
            $this->fail('Nečekaný dotaz: ' . $args[0]);
        });
        $db->expects($this->never())->method('execute');
        return $db;
    }

    /** @return array<string, list<array<string, mixed>>> jeden prodej hotově, jak ho vrací MariaDB (texty) */
    private static function tables(): array
    {
        return [
            'docs_core_heads' => [[
                'id' => '7', 'doc_number' => '14POK2600001', 'docState' => '40', 'accounting_state' => '1', 'total_amount' => '47.00',
                'payment_method' => '0', 'cash_desk' => '3', 'payment_terminal' => null, 'partner_balance' => null, 'source_ref' => self::UUID,
            ]],
            'docs_core_rows' => [
                ['doc_head' => '7', 'code' => 'KOLAC', 'quantity' => '2.0000', 'unit_price' => '20.0000'],
                ['doc_head' => '7', 'code' => null, 'quantity' => '0.3500', 'unit_price' => '20.0000'],
            ],
            'economy_accounting_journal' => [['doc_head' => '7', 'n' => '4', 'errors' => '0', 'dr' => '47.00', 'cr' => '47.00']],
            'economy_pos_sales' => [
                ['sale_uuid' => self::UUID, 'code' => 'HLAVNI', 'state' => 'done', 'doc' => '7', 'payment_method' => 'cash', 'paid_amount' => '47.00'],
                ['sale_uuid' => 'aaaaaaaa-0000-4000-8000-000000000000', 'code' => null, 'state' => 'open', 'doc' => null, 'payment_method' => null, 'paid_amount' => null],
            ],
            'economy_pos_registers' => [['code' => 'HLAVNI', 'cash_desk' => '3']],
            'economy_codebooks_payment_terminals' => [['id' => '5', 'partner' => '8'], ['id' => '6', 'partner' => null]],
        ];
    }

    public function testBuildsTheSnapshotFromRows(): void
    {
        $asked = [];
        $snapshot = (new SalesSnapshotReader($this->db(self::tables(), $asked)))->read();

        $this->assertSame([7 => [
            'id' => 7, 'number' => '14POK2600001', 'docState' => 40, 'accountingState' => 1, 'total' => 47.0, 'method' => 0,
            'cashDesk' => 3, 'terminal' => null, 'balancePartner' => null, 'sourceRef' => self::UUID,
        ]], $snapshot->receipts);
        $this->assertSame([7 => [
            ['item' => 'KOLAC', 'quantity' => 2.0, 'price' => 20.0],
            ['item' => null, 'quantity' => 0.35, 'price' => 20.0],
        ]], $snapshot->rows);
        $this->assertSame([7 => ['rows' => 4, 'errors' => 0, 'debit' => 47.0, 'credit' => 47.0]], $snapshot->journal);
        $this->assertSame([
            ['uuid' => self::UUID, 'register' => 'HLAVNI', 'state' => 'done', 'doc' => 7, 'method' => 'cash', 'paid' => 47.0],
            ['uuid' => 'aaaaaaaa-0000-4000-8000-000000000000', 'register' => null, 'state' => 'open', 'doc' => null, 'method' => null, 'paid' => null],
        ], $snapshot->sales);
        $this->assertSame(['HLAVNI' => 3], $snapshot->registers);
        $this->assertSame([5 => 8, 6 => null], $snapshot->terminals);
    }

    public function testReadsEveryReceiptOfTheRegisterOutsideTrashAndOnlyTheirRowsAndJournal(): void
    {
        $asked = [];
        (new SalesSnapshotReader($this->db(self::tables(), $asked)))->read();

        // Prodejky: zdroj `pos`, koš ne — nic dalšího čtečka nevybírá.
        $this->assertStringContainsString('[source_kind] = %s AND [docState] <> %i', $asked[0][0]);
        $this->assertSame(['pos', 90], array_slice($asked[0], 1));
        $this->assertSame([[7]], array_slice($asked[1], 1));
        $this->assertSame([[7]], array_slice($asked[2], 1));
        foreach ($asked as $call) {
            $this->assertDoesNotMatchRegularExpression('/NOW\(|CURDATE\(|CURRENT_TIMESTAMP/i', (string) $call[0]);
        }
    }

    public function testNoReceiptMeansNoQuestionAboutRowsAndJournal(): void
    {
        $asked = [];
        $tables = ['docs_core_heads' => []] + self::tables();
        unset($tables['docs_core_rows'], $tables['economy_accounting_journal']);

        $snapshot = (new SalesSnapshotReader($this->db($tables, $asked)))->read();

        $this->assertSame([], $snapshot->receipts);
        $this->assertSame([], $snapshot->rows);
        $this->assertSame([], $snapshot->journal);
        $this->assertCount(4, $asked);
    }

    private function context(DataSourceConnection $db): WalkthroughVerifyContext
    {
        return new WalkthroughVerifyContext(
            $db,
            $this->createStub(DataSourceConfig::class),
            DatasetReader::open(dirname(__DIR__, 7) . '/demo/datasets/prodejna'),
            new \DateTimeImmutable('2026-12-26 12:00:00'),
        );
    }

    public function testSectionVerifiesWhatTheScenarioPerformedAgainstTheDataSource(): void
    {
        $asked = [];
        $section = new PosRegistersSection();
        $this->assertInstanceOf(DatasetWalkthrough::class, $section);
        $performed = ['cancelled' => 0, 'sales' => [[
            'step' => 'pos:cash', 'register' => 'HLAVNI', 'method' => 'cash', 'amount' => 47, 'total' => 46.9, 'number' => '14POK2600001', 'docId' => 7,
            'rows' => [['item' => 'KOLAC', 'quantity' => 2, 'price' => 20], ['item' => 'SYR', 'quantity' => 0.35, 'price' => 20]],
        ]]];

        $results = $section->verify($this->context($this->db(self::tables(), $asked)), $performed);

        $statuses = [];
        foreach ($results as $result) {
            $statuses[$result->id] = $result->status;
        }
        // Řádek bez položky a rozepsaný prodej jsou nálezy, zbytek souhlasí.
        $this->assertSame([
            'pos.receipts' => CheckStatus::Ok,
            'pos.content'  => CheckStatus::Diff,
            'pos.state'    => CheckStatus::Ok,
            'pos.journal'  => CheckStatus::Ok,
            'pos.card'     => CheckStatus::Ok,
            'pos.sales'    => CheckStatus::Diff,
        ], $statuses);
        $this->assertSame(['prodej pos:cash (14POK2600001): řádek 2: prodána položka SYR, prodejka má řádek bez položky'], $results[1]->differences);
        $this->assertSame(['na kase ? zůstal rozepsaný prodej aaaaaaaa-0000-4000-8000-000000000000'], $results[5]->differences);
    }

    public function testSectionRefusesARecordItDoesNotUnderstandBeforeReadingAnything(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->never())->method('fetchAll');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('scénář nezapsal seznam prodejů (performed.sales)');

        (new PosRegistersSection())->verify($this->context($db), []);
    }
}
