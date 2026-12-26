<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Dataset\E2e;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\Dataset\E2e\PerformedSales;

/**
 * Zápis scénáře kasy (`walkthrough.json` → `performed`): tvar, který píše
 * `tests/e2e/lib/pos.mjs`, se přečte; cokoli jiného je výjimka, aby ověření
 * neprošlo nad zápisem, kterému nerozumí.
 */
final class PerformedSalesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function sale(): array
    {
        return [
            'step' => 'pos:cash', 'register' => 'HLAVNI', 'method' => 'cash', 'amount' => 437, 'total' => 436.91,
            'number' => '14POK2600001', 'docId' => 1, 'payRequests' => 2,
            'rows' => [['item' => 'KOLAC', 'quantity' => 2, 'price' => 20], ['item' => 'SYR', 'quantity' => 0.35, 'price' => 219]],
        ];
    }

    public function testReadsWhatTheScenarioWrites(): void
    {
        $performed = PerformedSales::fromArray(['sales' => [self::sale()], 'cancelled' => 1]);

        $this->assertSame(1, $performed->cancelled);
        $this->assertCount(1, $performed->sales);
        $sale = $performed->sales[0];
        $this->assertSame('pos:cash', $sale->step);
        $this->assertSame('HLAVNI', $sale->register);
        $this->assertSame('cash', $sale->method);
        $this->assertSame(437.0, $sale->amount);
        $this->assertSame('14POK2600001', $sale->number);
        $this->assertSame(1, $sale->docId);
        $this->assertSame([['item' => 'KOLAC', 'quantity' => 2.0, 'price' => 20.0], ['item' => 'SYR', 'quantity' => 0.35, 'price' => 219.0]], $sale->rows);
        $this->assertSame('pos:cash (14POK2600001)', $sale->label());
    }

    public function testDocIdMayBeMissingAndCancelledDefaultsToZero(): void
    {
        $sale = self::sale();
        $sale['docId'] = null;

        $performed = PerformedSales::fromArray(['sales' => [$sale]]);

        $this->assertNull($performed->sales[0]->docId);
        $this->assertSame(0, $performed->cancelled);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function malformed(): iterable
    {
        yield 'bez seznamu prodejů' => [[], 'scénář nezapsal seznam prodejů (performed.sales)'];
        yield 'prodeje nejsou seznam' => [['sales' => ['a' => self::sale()]], 'scénář nezapsal seznam prodejů (performed.sales)'];
        yield 'prodej není objekt' => [['sales' => ['x']], 'performed.sales[0] musí být objekt'];
        yield 'neznámá úhrada' => [['sales' => [['method' => 'voucher'] + self::sale()]], 'performed.sales[0].method musí být cash nebo card'];
        yield 'částka textem' => [['sales' => [['amount' => '437'] + self::sale()]], 'performed.sales[0].amount musí být číslo'];
        yield 'bez čísla prodejky' => [['sales' => [['number' => ' '] + self::sale()]], 'performed.sales[0].number musí být neprázdný text'];
        yield 'bez kasy' => [['sales' => [['register' => null] + self::sale()]], 'performed.sales[0].register musí být neprázdný text'];
        yield 'id prodejky nulou' => [['sales' => [['docId' => 0] + self::sale()]], 'performed.sales[0].docId musí být kladné celé číslo nebo null'];
        yield 'řádky nejsou seznam' => [['sales' => [['rows' => 'KOLAC'] + self::sale()]], 'performed.sales[0].rows musí být seznam řádků'];
        yield 'řádek bez položky' => [['sales' => [['rows' => [['quantity' => 1, 'price' => 1]]] + self::sale()]], 'performed.sales[0].rows[0].item musí být kód položky'];
        yield 'množství textem' => [['sales' => [['rows' => [['item' => 'KOLAC', 'quantity' => '2', 'price' => 1]]] + self::sale()]], 'performed.sales[0].rows[0].quantity musí být číslo'];
        yield 'záporný počet zrušených' => [['sales' => [], 'cancelled' => -1], 'performed.cancelled musí být nezáporné celé číslo'];
    }

    /** @param array<string, mixed> $performed */
    #[DataProvider('malformed')]
    public function testMalformedRecordIsRefused(array $performed, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        PerformedSales::fromArray($performed);
    }
}
