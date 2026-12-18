<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Viewer\PeriodFilter;
use Shipard\Core\Viewer\PeriodSelection;
use Shipard\Tests\Fixtures\Reports\FakeFiscalPeriodProvider;

/**
 * Filtr období viewerů (#213 D192, U2): definice nad fiskálními roky,
 * rozklad hodnoty a SQL podmínka. Nahradil filtr roku (`FiscalYearFilter`).
 */
class PeriodFilterTest extends TestCase
{
    /** 2027 a 2026 běžné roky, 2025 zkrácený na 9 měsíců, 2024 bez běžných měsíců. */
    private static function periods(array $byDate = []): FakeFiscalPeriodProvider
    {
        $short = [['id' => 500, 'periodType' => 0]];
        for ($i = 1; $i <= 9; $i++) {
            $short[] = ['id' => 500 + $i, 'periodType' => 1];
        }
        $short[] = ['id' => 513, 'periodType' => 2];

        return new FakeFiscalPeriodProvider(
            [
                ['id' => 7, 'name' => '2027'],
                ['id' => 6, 'name' => '2026'],
                ['id' => 5, 'name' => '2025'],
                ['id' => 4, 'name' => '2024'],
            ],
            $byDate,
            [5 => $short, 4 => [['id' => 400, 'periodType' => 0]]],
        );
    }

    // ── build ───────────────────────────────────────────────────────────────

    public function testDefinitionCarriesYearsNewestFirstWithMonthCounts(): void
    {
        $filter = PeriodFilter::build(self::periods(), 'fiscal_year', 'Období', ['month', 'quarter', 'year']);

        $this->assertSame('fiscal_year', $filter['id']);
        $this->assertSame('Období', $filter['label']);
        $this->assertSame('period', $filter['type']);
        $this->assertSame('bar', $filter['placement'], 'období má vlastní tlačítko');
        $this->assertSame(
            [
                ['id' => 7, 'name' => '2027', 'months' => 12],
                ['id' => 6, 'name' => '2026', 'months' => 12],
                ['id' => 5, 'name' => '2025', 'months' => 9],
            ],
            $filter['fiscalYears'],
            'nejnovější první, kratší rok se svým počtem měsíců, rok bez běžných měsíců chybí',
        );
        $this->assertSame(['month', 'quarter', 'year'], $filter['granularities']);
        $this->assertArrayNotHasKey('default', $filter, 'bez data je výchozí Vše');
    }

    public function testGranularitiesKeepCanonicalOrderAndDropUnknown(): void
    {
        $filter = PeriodFilter::build(self::periods(), 'p', 'P', ['year', 'week', 'month']);

        $this->assertSame(['month', 'year'], $filter['granularities']);
    }

    public function testDefaultIsTheYearContainingTheDate(): void
    {
        $periods = self::periods(['2026-12-18' => ['id' => 6, 'name' => '2026']]);

        $filter = PeriodFilter::build($periods, 'fiscal_year', 'Období', ['year'], '2026-12-18');

        $this->assertSame('6', $filter['default'], 'hodnota celého roku je holé id roku');
    }

    public function testDefaultFallsBackToNewestYear(): void
    {
        $outside = PeriodFilter::build(self::periods(), 'fiscal_year', 'Období', ['year'], '2031-01-01');
        $this->assertSame('7', $outside['default'], 'datum mimo všechny roky → nejnovější');

        $unusable = PeriodFilter::build(
            self::periods(['2024-06-01' => ['id' => 4, 'name' => '2024']]),
            'fiscal_year', 'Období', ['year'], '2024-06-01',
        );
        $this->assertSame('7', $unusable['default'], 'rok bez běžných měsíců v nabídce není');
    }

    public function testNoYearsMeansNoDefault(): void
    {
        $filter = PeriodFilter::build(new FakeFiscalPeriodProvider(), 'fiscal_year', 'Období', ['year'], '2026-12-18');

        $this->assertSame([], $filter['fiscalYears']);
        $this->assertArrayNotHasKey('default', $filter);
    }

    // ── parse ───────────────────────────────────────────────────────────────

    public function testEmptyValueMeansAll(): void
    {
        $this->assertNull(PeriodFilter::parse(self::periods(), ''));
        $this->assertNull(PeriodFilter::parse(self::periods(), null));
    }

    public function testWholeYear(): void
    {
        $selection = PeriodFilter::parse(self::periods(), '6');

        $this->assertInstanceOf(PeriodSelection::class, $selection);
        $this->assertSame(6, $selection->fiscalYearId);
        $this->assertTrue($selection->isWholeYear());
        $this->assertNull($selection->monthIds);

        $this->assertSame(6, PeriodFilter::parse(self::periods(), 6)?->fiscalYearId, 'i číslem — proklik posílá id');
        $this->assertSame(6, PeriodFilter::parse(self::periods(), ' 6 ')?->fiscalYearId);
    }

    public function testInterval(): void
    {
        $quarter = PeriodFilter::parse(self::periods(), '6:4-6');

        $this->assertFalse($quarter->isWholeYear());
        $this->assertSame([4, 6], [$quarter->monthFrom, $quarter->monthTo]);
        $this->assertSame([604, 605, 606], $quarter->monthIds);
    }

    public function testMonthIsAnIntervalOfOne(): void
    {
        $this->assertSame([608], PeriodFilter::parse(self::periods(), '6:8-8')->monthIds);
    }

    public function testShorterYearHasOnlyItsMonths(): void
    {
        $this->assertSame([507, 508, 509], PeriodFilter::parse(self::periods(), '5:7-9')->monthIds);
        $this->assertNull(PeriodFilter::parse(self::periods(), '5:10-12'), 'čtvrté čtvrtletí zkrácený rok nemá');
    }

    /** Neplatná hodnota se ignoruje — nic se nehází. */
    public function testInvalidValuesAreIgnored(): void
    {
        $invalid = [
            'nesmysl', '6:', '6:4', '6:4-', '6-4', '-6', '6:a-b', '6:4-6:1', "6' OR 1=1",
            '99',        // cizí rok
            '99:1-3',
            '6:6-4',     // od > do
            '6:0-3',     // pořadí od 1
            '6:1-13',    // mimo počet měsíců
            '6:2-4',     // nezarovnaný interval není žádná granularita
            '4:1-1',     // rok bez běžných měsíců interval nemá
        ];
        foreach ($invalid as $value) {
            $this->assertNull(PeriodFilter::parse(self::periods(), $value), $value);
        }
        $this->assertNull(PeriodFilter::parse(self::periods(), ['6']), 'pole není hodnota filtru');
        $this->assertNull(PeriodFilter::parse(self::periods(), 6.5));
    }

    public function testIntervalOutsideAllowedGranularitiesIsIgnored(): void
    {
        $periods = self::periods();

        $this->assertNull(PeriodFilter::parse($periods, '6:1-6', ['month', 'quarter', 'year']), 'pololetí viewer nenabízí');
        $this->assertNotNull(PeriodFilter::parse($periods, '6:1-6', ['halfYear']));
        $this->assertNull(PeriodFilter::parse($periods, '6:4-6', ['year']), 'viewer jen po rocích');
        $this->assertNotNull(PeriodFilter::parse($periods, '6', ['year']), 'celý rok projde vždy');
    }

    // ── condition ───────────────────────────────────────────────────────────

    public function testWholeYearConditionIsOnTheYearColumn(): void
    {
        [$sql, $params] = PeriodFilter::parse(self::periods(), '6')->condition('j.`fiscal_year`', 'j.`fiscal_month`');

        $this->assertSame('j.`fiscal_year` = %i', $sql, 'celý rok včetně otevíracího období');
        $this->assertSame([6], $params);
    }

    public function testIntervalConditionListsRegularMonthsOnly(): void
    {
        [$sql, $params] = PeriodFilter::parse(self::periods(), '6:1-3')->condition('j.`fiscal_year`', 'j.`fiscal_month`');

        $this->assertSame('j.`fiscal_month` IN %in', $sql);
        $this->assertSame([[601, 602, 603]], $params, 'bez otevíracího období 600');
    }
}
