<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\Sale\TodaySales;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Dnešní prodeje kasy (#222 U42): hranice dne v čase zdroje dat, stav
 * prodejky podle dokladu a tvar položky. Dotaz sám ověřuje integrační test.
 */
final class TodaySalesTest extends TestCase
{
    use PosTestSupport;

    private const array ROW = [
        'sale_uuid' => '11111111-2222-4333-8444-555555555555', 'payment_method' => 'cash', 'paid_amount' => '46.00',
        'completed_at' => '2026-12-24 18:30:05', 'head_id' => 501, 'doc_number' => 'PR-2600001', 'docState' => 40,
    ];

    /** @param list<array<string, mixed>> $rows */
    private function sales(array $rows = []): FakeTodaySales
    {
        return new FakeTodaySales(
            new FakeRegisters(registers: [1 => ['name' => 'Bar'], 3 => ['name' => 'Sklad', 'docState' => 70]]),
            Texts::of($this->posConfig()),
            $rows,
        );
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Prague'));
    }

    public function testDayIsTheLocalDayOfTheDataSourceAsAHalfOpenInterval(): void
    {
        $this->assertSame(['2026-12-24 00:00:00', '2026-12-25 00:00:00'], TodaySales::dayBounds(self::at('2026-12-24 23:59:59')));
        $this->assertSame(['2026-12-24 00:00:00', '2026-12-25 00:00:00'], TodaySales::dayBounds(self::at('2026-12-24 00:00:00')));
        $this->assertSame(['2026-12-31 00:00:00', '2027-01-01 00:00:00'], TodaySales::dayBounds(self::at('2026-12-31 12:00:00')));
        // Den se změnou času má 23 hodin — hranice jsou půlnoci, ne +24 h.
        $this->assertSame(['2026-03-29 00:00:00', '2026-03-30 00:00:00'], TodaySales::dayBounds(self::at('2026-03-29 12:00:00')));
    }

    public function testAsksForDoneSalesOfTheRegisterWithinToday(): void
    {
        $sales = $this->sales([self::ROW]);

        $data = $sales->of(1, self::at('2026-12-24 23:30:00'));

        $this->assertSame(
            [['register' => 1, 'from' => '2026-12-24 00:00:00', 'to' => '2026-12-25 00:00:00', 'limit' => TodaySales::LIMIT + 1]],
            $sales->asked,
        );
        $this->assertSame('2026-12-24', $data['date']);
        $this->assertFalse($data['more']);
        $this->assertSame([[
            'uuid' => '11111111-2222-4333-8444-555555555555', 'completedAt' => '2026-12-24 18:30:05', 'docId' => 501,
            'docNumber' => 'PR-2600001', 'amount' => 46.0, 'method' => 'cash', 'receipt' => 'ok',
        ]], $data['sales']);
    }

    public function testReceiptStateFollowsTheDocument(): void
    {
        $this->assertSame('ok', TodaySales::receiptState(40));
        $this->assertSame('cancelled', TodaySales::receiptState(30));
        $this->assertSame('deleted', TodaySales::receiptState(90));
        $this->assertSame('edited', TodaySales::receiptState(80), 'V opravě');
        $this->assertSame('edited', TodaySales::receiptState(10), 'zpět v Konceptu');
        $this->assertSame('missing', TodaySales::receiptState(null));
    }

    public function testCancelledAndDeletedReceiptsStayInTheList(): void
    {
        $data = $this->sales([
            ['docState' => 30] + self::ROW,
            ['docState' => 90, 'payment_method' => 'card', 'paid_amount' => '45.50'] + self::ROW,
        ])->of(1, self::at('2026-12-24 20:00:00'));

        $this->assertSame(['cancelled', 'deleted'], array_column($data['sales'], 'receipt'));
        $this->assertSame([501, 501], array_column($data['sales'], 'docId'), 'stornovaná i smazaná jde otevřít v Shipardu');
        $this->assertSame([46.0, 45.5], array_column($data['sales'], 'amount'));
        $this->assertSame(['cash', 'card'], array_column($data['sales'], 'method'));
    }

    public function testASaleWhoseDocumentIsGoneHasNoDocumentToOpen(): void
    {
        $item = TodaySales::item(['head_id' => null, 'doc_number' => null, 'docState' => null] + self::ROW);

        $this->assertSame('missing', $item['receipt']);
        $this->assertNull($item['docId']);
        $this->assertNull($item['docNumber']);
        $this->assertSame(46.0, $item['amount'], 'částku drží prodej, ne doklad');
    }

    public function testTimeFromTheDatabaseDriverIsFormatted(): void
    {
        foreach ([new \DateTime('2026-12-24 08:05:09'), '2026-12-24T08:05:09', '2026-12-24 08:05:09'] as $stored) {
            $this->assertSame('2026-12-24 08:05:09', TodaySales::item(['completed_at' => $stored] + self::ROW)['completedAt']);
        }
        $this->assertNull(TodaySales::item(['completed_at' => null] + self::ROW)['completedAt']);
    }

    public function testMoreThanTheLimitIsCutAndSaid(): void
    {
        $data = $this->sales(array_fill(0, TodaySales::LIMIT + 1, self::ROW))->of(1, self::at('2026-12-24 20:00:00'));

        $this->assertCount(TodaySales::LIMIT, $data['sales']);
        $this->assertTrue($data['more']);
    }

    public function testARegisterThatDoesNotSellHasNoList(): void
    {
        foreach ([3, 99] as $register) {
            $sales = $this->sales([self::ROW]);
            try {
                $sales->of($register, self::at('2026-12-24 20:00:00'));
                $this->fail('expected a refusal');
            } catch (MiniAppInputException $e) {
                $this->assertSame(['register', 'register_unavailable'], [$e->details[0]['field'], $e->details[0]['code']]);
            }
            $this->assertSame([], $sales->asked, 'bez kasy se dotaz nepouští');
        }
    }
}
