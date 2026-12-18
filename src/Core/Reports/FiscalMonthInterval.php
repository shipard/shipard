<?php

declare(strict_types=1);

namespace Shipard\Core\Reports;

/**
 * Interval běžných fiskálních měsíců uvnitř jednoho roku — jediné místo,
 * které ví, jak se pořadí měsíce v roce (1…N) překládá na id fiskálních
 * měsíců a které granularitě interval odpovídá. Sdílí ho období reportů
 * ({@see ReportParamValidator}) a filtr období viewerů
 * ({@see \Shipard\Core\Viewer\PeriodFilter}).
 *
 * Pracuje nad měsíci roku v pořadí `date_begin`
 * ({@see FiscalPeriodProvider::monthsOfYear()}): otevírací období první,
 * uzavírací poslední. Adresovatelné jsou jen běžné měsíce.
 */
final class FiscalMonthInterval
{
    public const PERIOD_TYPE_REGULAR = 1;
    public const PERIOD_TYPE_CLOSING = 2;

    /**
     * Běžné měsíce roku v pořadí — pozice v seznamu + 1 je pořadí měsíce.
     *
     * @param list<array{id: int, periodType: int}> $months
     * @return list<array{id: int, periodType: int}>
     */
    public static function regular(array $months): array
    {
        return array_values(array_filter(
            $months,
            static fn (array $m): bool => $m['periodType'] === self::PERIOD_TYPE_REGULAR,
        ));
    }

    /**
     * Id běžných měsíců intervalu `od–do` (včetně obou mezí).
     *
     * @param list<array{id: int, periodType: int}> $regular výsledek {@see regular()}
     * @return list<int>|null null = interval v roce neexistuje
     */
    public static function ids(array $regular, int $from, int $to): ?array
    {
        if ($from < 1 || $to > count($regular) || $from > $to) {
            return null;
        }
        $ids = [];
        for ($i = $from - 1; $i <= $to - 1; $i++) {
            $ids[] = $regular[$i]['id'];
        }
        return $ids;
    }

    /**
     * Id měsíců před intervalem (včetně otevíracího období, bez
     * uzavíracího) — počáteční stavy reportů.
     *
     * @param list<array{id: int, periodType: int}> $months všechny měsíce roku
     * @param list<array{id: int, periodType: int}> $regular výsledek {@see regular()}
     * @return list<int>
     */
    public static function idsBefore(array $months, array $regular, int $from): array
    {
        $firstInRangeId = $regular[$from - 1]['id'] ?? null;
        $ids = [];
        foreach ($months as $month) {
            if ($month['id'] === $firstInRangeId) {
                break;
            }
            // Uzavírací období roku se řadí na konec dle date_begin; defenzivně
            // ho z "before" vylučujeme i kdyby datované bylo jinak.
            if ($month['periodType'] === self::PERIOD_TYPE_CLOSING) {
                continue;
            }
            $ids[] = $month['id'];
        }
        return $ids;
    }

    /**
     * Granularity, kterým interval odpovídá (`month`, `quarter`,
     * `halfYear`, `year`) — čtvrtletí a pololetí jen zarovnaná na začátek
     * roku, rok = všechny běžné měsíce.
     *
     * @return list<string>
     */
    public static function granularities(int $from, int $to, int $count): array
    {
        $length  = $to - $from + 1;
        $matched = [];
        if ($length === 1) {
            $matched[] = 'month';
        }
        if ($length === 3 && ($from - 1) % 3 === 0) {
            $matched[] = 'quarter';
        }
        if ($length === 6 && ($from - 1) % 6 === 0) {
            $matched[] = 'halfYear';
        }
        if ($from === 1 && $to === $count) {
            $matched[] = 'year';
        }
        return $matched;
    }
}
