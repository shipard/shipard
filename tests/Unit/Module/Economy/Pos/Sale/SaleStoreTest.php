<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use Dibi\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Pos\Sale\SaleStore;
use Shipard\Module\Economy\Pos\Sale\StoredSale;

/**
 * Zápis prodejů (#222 U15, U18): uložení s revizí je jeden podmíněný
 * `UPDATE`, souběžné první uložení pozná unikátní UUID, čas jde parametrem.
 */
class SaleStoreTest extends TestCase
{
    private const string UUID = '11111111-2222-4333-8444-555555555555';

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-24 10:00:00', new \DateTimeZone('Europe/Prague'));
    }

    public function testUpdateIsOneConditionalStatementOverTheBaseRevision(): void
    {
        $calls = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->once())->method('execute')->willReturnCallback(function (mixed ...$args) use (&$calls): void {
            $calls[] = $args;
        });
        $db->method('getAffectedRows')->willReturnOnConsecutiveCalls(1, 0);
        $db->expects($this->never())->method('fetchRow');

        $now = self::now();
        $rows = [['key' => 'a', 'text' => 'Káva', 'amount' => 45.5]];
        $this->assertTrue((new SaleStore($db))->update(self::UUID, 4, $rows, 45.5, $now));

        [$sql] = $calls[0];
        $this->assertStringContainsString('[revision] = %i AND [state] = %s', $sql);
        $this->assertSame(
            ['economy_pos_sales', '[{"key":"a","text":"Káva","amount":45.5}]', 45.5, 5, $now, self::UUID, 4, 'open'],
            array_slice($calls[0], 1),
        );
        $this->assertDoesNotMatchRegularExpression('/NOW\(|CURRENT_TIMESTAMP/i', $sql);
    }

    public function testUpdateThatMatchesNoRowReportsFailure(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getAffectedRows')->willReturn(0);

        $this->assertFalse((new SaleStore($db))->update(self::UUID, 4, [], 0.0, self::now()));
    }

    public function testInsertReportsAConcurrentInsertOfTheSameUuid(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('insertRow')->willReturnCallback(function (string $table, array $data): int {
            static $first = true;
            $this->assertSame('economy_pos_sales', $table);
            $this->assertSame(1, $data['revision']);
            $this->assertSame('open', $data['state']);
            $this->assertSame('[]', $data['sale_rows']);
            $this->assertSame($data['created_at'], $data['updated_at']);
            if ($first) {
                $first = false;
                return 1;
            }
            throw new UniqueConstraintViolationException('Duplicate entry');
        });
        $store = new SaleStore($db);

        $this->assertTrue($store->insert(self::UUID, 1, 7, [], 0.0, self::now()));
        $this->assertFalse($store->insert(self::UUID, 1, 8, [], 0.0, self::now()));
    }

    public function testDeleteAndPruneTouchOnlySalesInProgress(): void
    {
        $calls = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('execute')->willReturnCallback(function (mixed ...$args) use (&$calls): void {
            $calls[] = $args;
        });
        $db->method('getAffectedRows')->willReturnOnConsecutiveCalls(1, 3);
        $store = new SaleStore($db);

        $limit = self::now();
        $this->assertTrue($store->delete(self::UUID));
        $this->assertSame(3, $store->prune($limit));

        $this->assertSame(['DELETE FROM %n WHERE [sale_uuid] = %s AND [state] = %s', 'economy_pos_sales', self::UUID, 'open'], $calls[0]);
        $this->assertSame(['DELETE FROM %n WHERE [state] = %s AND [updated_at] < %dt', 'economy_pos_sales', 'open', $limit], $calls[1]);
    }

    public function testCompletionIsOneConditionalStatementOverTheRevisionThePaymentSaw(): void
    {
        $calls = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->exactly(2))->method('execute')->willReturnCallback(function (mixed ...$args) use (&$calls): void {
            $calls[] = $args;
        });
        $db->method('getAffectedRows')->willReturnOnConsecutiveCalls(1, 0);
        $store = new SaleStore($db);

        $now = self::now();
        $this->assertTrue($store->complete(self::UUID, 4, 501, 'cash', 106.0, $now));
        $this->assertFalse($store->complete(self::UUID, 4, 502, 'cash', 106.0, $now), 'prodej mezitím někdo změnil nebo dokončil');

        [$sql] = $calls[0];
        $this->assertStringContainsString('WHERE [sale_uuid] = %s AND [revision] = %i AND [state] = %s', $sql);
        $this->assertSame(
            ['economy_pos_sales', 'done', 501, 'cash', 106.0, $now, $now, self::UUID, 4, 'open'],
            array_slice($calls[0], 1),
        );
        $this->assertDoesNotMatchRegularExpression('/NOW\(|CURRENT_TIMESTAMP/i', $sql);
    }

    public function testSaleIsLockedOnlyWhenThePaymentAsksForIt(): void
    {
        $queries = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(function (mixed ...$args) use (&$queries): ?array {
            $queries[] = $args[0];
            return null;
        });
        $store = new SaleStore($db);

        $this->assertNull($store->find(self::UUID));
        $this->assertNull($store->findForUpdate(self::UUID));

        $this->assertStringNotContainsString('FOR UPDATE', $queries[0]);
        $this->assertStringEndsWith(' FOR UPDATE', $queries[1]);
    }

    public function testFinishedSaleCarriesTheReceiptAndThePayment(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn([
            'sale_uuid' => self::UUID, 'register' => '3', 'state' => 'done', 'revision' => '2', 'total' => '105.50',
            'sale_rows' => '[]', 'doc' => '501', 'doc_number' => 'PR260001', 'payment_method' => 'cash',
            // Připojení zdroje dat vrací čas s `T`.
            'paid_amount' => '106.00', 'completed_at' => '2026-12-24T18:30:00',
        ]);

        $sale = (new SaleStore($db))->find(self::UUID);

        $this->assertFalse($sale->isOpen());
        $this->assertSame([
            'uuid'  => self::UUID,
            'state' => 'done',
            'paid'  => [
                'docId' => 501, 'docNumber' => 'PR260001', 'method' => 'cash', 'amount' => 106.0,
                'completedAt' => '2026-12-24 18:30:00',
            ],
        ], $sale->toPaidArray());
    }

    public function testStoredSaleDecodesRowsFromJson(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn([
            'sale_uuid' => self::UUID, 'register' => '3', 'state' => 'open', 'revision' => '2', 'total' => '90.00',
            'sale_rows' => '[{"key":"a","item":10,"button":null,"text":"Káva","unit":"ks","quantity":2,"unitPrice":45,"amount":90,"priceSource":"item"}]',
        ]);

        $sale = (new SaleStore($db))->find(self::UUID);

        $this->assertInstanceOf(StoredSale::class, $sale);
        $this->assertSame(3, $sale->register);
        $this->assertSame(2, $sale->revision);
        $this->assertSame(90.0, $sale->total);
        $this->assertSame([[
            'key' => 'a', 'item' => 10, 'button' => null, 'text' => 'Káva', 'unit' => 'ks',
            'quantity' => 2.0, 'unitPrice' => 45.0, 'amount' => 90.0, 'priceSource' => 'item',
        ]], $sale->rows);
        $this->assertTrue($sale->isOpen());
        $this->assertNull($sale->doc);
        $this->assertNull($sale->paidAmount);
    }
}
