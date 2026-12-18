<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer;

/**
 * Rozložená hodnota filtru období ({@see PeriodFilter::parse()}): celý
 * fiskální rok, nebo interval jeho běžných měsíců.
 *
 * **Celý rok zahrnuje i otevírací období** (podmínka na sloupec roku),
 * **interval jen běžné měsíce** (podmínka na sloupec měsíce) — stejně jako
 * {@see \Shipard\Core\Reports\FiscalRange} u reportů.
 */
final class PeriodSelection
{
    /**
     * @param ?int $monthFrom pořadí prvního běžného měsíce (1…N), null = celý rok
     * @param ?int $monthTo pořadí posledního běžného měsíce, null = celý rok
     * @param ?list<int> $monthIds id běžných měsíců intervalu, null = celý rok
     */
    public function __construct(
        public readonly int $fiscalYearId,
        public readonly ?int $monthFrom = null,
        public readonly ?int $monthTo = null,
        public readonly ?array $monthIds = null,
    ) {}

    public function isWholeYear(): bool
    {
        return $this->monthIds === null;
    }

    /**
     * SQL podmínka nad dvojicí sloupců rok / měsíc záznamu.
     *
     * @param string $yearColumn hotový SQL výraz sloupce roku (např. ``j.`fiscal_year` ``)
     * @param string $monthColumn hotový SQL výraz sloupce měsíce
     * @return array{0: string, 1: list<mixed>} [podmínka, parametry]
     */
    public function condition(string $yearColumn, string $monthColumn): array
    {
        if ($this->monthIds === null) {
            return [$yearColumn . ' = %i', [$this->fiscalYearId]];
        }
        return [$monthColumn . ' IN %in', [$this->monthIds]];
    }
}
