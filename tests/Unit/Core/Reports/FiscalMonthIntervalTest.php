<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Reports;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Reports\FiscalMonthInterval;

/**
 * Interval běžných fiskálních měsíců (#213 U2) — rozklad sdílený obdobím
 * reportů a filtrem období viewerů.
 */
class FiscalMonthIntervalTest extends TestCase
{
    /** Rok s otevíracím obdobím (id 100), N běžnými měsíci (101…) a uzavíracím (199). */
    private static function months(int $regular = 12): array
    {
        $months = [['id' => 100, 'periodType' => 0]];
        for ($i = 1; $i <= $regular; $i++) {
            $months[] = ['id' => 100 + $i, 'periodType' => 1];
        }
        $months[] = ['id' => 199, 'periodType' => 2];
        return $months;
    }

    public function testRegularLeavesOutOpeningAndClosingPeriods(): void
    {
        $regular = FiscalMonthInterval::regular(self::months());

        $this->assertCount(12, $regular);
        $this->assertSame(101, $regular[0]['id']);
        $this->assertSame(112, $regular[11]['id']);
    }

    public function testIdsOfAnInterval(): void
    {
        $regular = FiscalMonthInterval::regular(self::months());

        $this->assertSame([104, 105, 106], FiscalMonthInterval::ids($regular, 4, 6));
        $this->assertSame([108], FiscalMonthInterval::ids($regular, 8, 8), 'měsíc je od = do');
        $this->assertCount(12, FiscalMonthInterval::ids($regular, 1, 12));
    }

    public function testIntervalOutsideTheYearDoesNotExist(): void
    {
        $regular = FiscalMonthInterval::regular(self::months(9));

        $this->assertNull(FiscalMonthInterval::ids($regular, 0, 3), 'pořadí od 1');
        $this->assertNull(FiscalMonthInterval::ids($regular, 6, 4), 'od > do');
        $this->assertNull(FiscalMonthInterval::ids($regular, 7, 12), 'kratší rok má jen 9 měsíců');
        $this->assertSame([107, 108, 109], FiscalMonthInterval::ids($regular, 7, 9));
    }

    public function testIdsBeforeIncludeOpeningPeriodAndSkipClosing(): void
    {
        $months = self::months();
        $regular = FiscalMonthInterval::regular($months);

        $this->assertSame([100], FiscalMonthInterval::idsBefore($months, $regular, 1), 'před lednem jen otevírací období');
        $this->assertSame([100, 101, 102, 103], FiscalMonthInterval::idsBefore($months, $regular, 4));
    }

    public function testGranularitiesOfAnInterval(): void
    {
        $this->assertSame(['month'], FiscalMonthInterval::granularities(5, 5, 12));
        $this->assertSame(['quarter'], FiscalMonthInterval::granularities(4, 6, 12));
        $this->assertSame(['halfYear'], FiscalMonthInterval::granularities(7, 12, 12));
        $this->assertContains('year', FiscalMonthInterval::granularities(1, 12, 12));
        $this->assertContains('year', FiscalMonthInterval::granularities(1, 9, 9), 'celý kratší rok je rok');
        $this->assertSame([], FiscalMonthInterval::granularities(2, 4, 12), 'nezarovnaný interval nemá granularitu');
    }
}
