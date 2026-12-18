<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Reports;

use Shipard\Core\Reports\FiscalPeriodProvider;

/**
 * In-memory provider fiskálních roků pro testy filtru období viewerů
 * (`PeriodFilter`, deník, saldokonto, doklady): roky v zadaném pořadí
 * (nejnovější první, jako `DbFiscalPeriodProvider::years()`), rok pro
 * datum z mapy `Y-m-d` → rok.
 *
 * Měsíce roku: buď výslovně v `$months` (id roku → měsíce v pořadí
 * `date_begin`), nebo — když rok záznam nemá — běžný kalendářní rok:
 * otevírací období `id * 100`, dvanáct běžných měsíců `id * 100 + 1…12`
 * a uzavírací `id * 100 + 13`.
 */
final class FakeFiscalPeriodProvider implements FiscalPeriodProvider
{
    /**
     * @param list<array{id: int, name: string}> $years
     * @param array<string, array{id: int, name: string}> $byDate
     * @param array<int, list<array{id: int, periodType: int}>> $months
     */
    public function __construct(
        private readonly array $years = [],
        private readonly array $byDate = [],
        private readonly array $months = [],
    ) {}

    public function findYearByName(string $name): ?array
    {
        foreach ($this->years as $y) {
            if ($y['name'] === $name) {
                return $y;
            }
        }
        return null;
    }

    public function monthsOfYear(int $fiscalYearId): array
    {
        if (isset($this->months[$fiscalYearId])) {
            return $this->months[$fiscalYearId];
        }
        if (!in_array($fiscalYearId, array_column($this->years, 'id'), true)) {
            return [];
        }
        $months = [['id' => $fiscalYearId * 100, 'periodType' => 0]];
        for ($i = 1; $i <= 12; $i++) {
            $months[] = ['id' => $fiscalYearId * 100 + $i, 'periodType' => 1];
        }
        $months[] = ['id' => $fiscalYearId * 100 + 13, 'periodType' => 2];
        return $months;
    }

    public function regularYears(): array
    {
        $out = [];
        foreach ($this->years as $y) {
            $regular = array_filter(
                $this->monthsOfYear($y['id']),
                static fn (array $m): bool => $m['periodType'] === 1,
            );
            if ($regular !== []) {
                $out[] = ['id' => $y['id'], 'name' => $y['name'], 'months' => count($regular)];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $out;
    }

    public function yearForDate(string $date): ?array
    {
        return $this->byDate[$date] ?? null;
    }

    public function years(): array
    {
        return $this->years;
    }
}
