<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer;

use Shipard\Core\Reports\FiscalMonthInterval;
use Shipard\Core\Reports\FiscalPeriodProvider;

/**
 * Filtr období viewerů (#213 D192, U2) — typ `period`. Jediné místo, které
 * zná tvar jeho hodnoty a ví, co je **aktuální fiskální rok**.
 *
 * Hodnota (řetězec, jako každý filtr vieweru):
 *
 *   - `""`                    = Vše (filtr neaktivní),
 *   - `"<id roku>"`           = celý rok včetně otevíracího období,
 *   - `"<id roku>:<od>-<do>"` = interval běžných fiskálních měsíců (pořadí
 *     v roce 1…N jako `monthFrom` / `monthTo` u reportů; měsíc je `od = do`).
 *
 * Hodnota celého roku je holé id roku — prokliky, které posílají
 * `fiscal_year: <id>`, fungují beze změny.
 *
 * Definice filtru nese roky s počtem běžných měsíců (`fiscalYears`,
 * nejnovější první) a povolené granularity; frontend z nich kreslí mřížku
 * období sdílenou s reporty (`reports/PeriodGrid.svelte`).
 */
final class PeriodFilter
{
    public const TYPE = 'period';

    /** Klíč filtru období v poli hledání (`obdobi:2026/4q`, #214 U11). */
    public const KEYWORD = 'period';

    /** Granularity, které mřížka období umí (shodné s reporty). */
    public const GRANULARITIES = ['month', 'quarter', 'halfYear', 'year'];

    /**
     * Definice filtru pro `TableViewer::getFilters()`.
     *
     * @param list<string> $granularities podmnožina {@see GRANULARITIES}
     * @param ?string $currentYearFor datum `Y-m-d` — výchozí hodnota je rok,
     *        který ho obsahuje (jinak nejnovější); null = výchozí Vše
     * @return array<string, mixed>
     */
    public static function build(
        FiscalPeriodProvider $periods,
        string $id,
        string $label,
        array $granularities,
        ?string $currentYearFor = null,
        string $placement = ViewerFilter::PLACEMENT_BAR,
    ): array {
        $years = self::years($periods);

        $filter = [
            'id'            => $id,
            'label'         => $label,
            'type'          => self::TYPE,
            'placement'     => $placement,
            'keyword'       => self::KEYWORD,
            'fiscalYears'   => $years,
            'granularities' => array_values(array_intersect(self::GRANULARITIES, $granularities)),
        ];

        if ($currentYearFor !== null) {
            $current = self::currentYear($periods, $years, $currentYearFor);
            if ($current !== null) {
                $filter['default'] = (string) $current;
            }
        }

        return $filter;
    }

    /**
     * Rozloží hodnotu filtru. Neplatná hodnota (nesmysl, neexistující rok,
     * `od > do`, měsíc mimo rok, interval mimo povolené granularity) vrací
     * null — filtr se ignoruje, nic se nehází.
     *
     * @param list<string> $granularities granularity povolené pro interval
     */
    public static function parse(
        FiscalPeriodProvider $periods,
        mixed $value,
        array $granularities = self::GRANULARITIES,
    ): ?PeriodSelection {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        if (preg_match('/^(\d{1,9})(?::(\d{1,3})-(\d{1,3}))?$/', trim((string) $value), $m) !== 1) {
            return null;
        }

        $yearId = (int) $m[1];
        if (!in_array($yearId, array_column($periods->years(), 'id'), true)) {
            return null;
        }
        if (!isset($m[2])) {
            return new PeriodSelection($yearId);
        }

        $from = (int) $m[2];
        $to   = (int) $m[3];
        $regular = FiscalMonthInterval::regular($periods->monthsOfYear($yearId));
        $ids = FiscalMonthInterval::ids($regular, $from, $to);
        if ($ids === null) {
            return null;
        }
        if (array_intersect(FiscalMonthInterval::granularities($from, $to, count($regular)), $granularities) === []) {
            return null;
        }

        return new PeriodSelection($yearId, $from, $to, $ids);
    }

    /**
     * Roky pro mřížku období: jen roky s běžnými měsíci, nejnovější první.
     *
     * @return list<array{id: int, name: string, months: int}>
     */
    private static function years(FiscalPeriodProvider $periods): array
    {
        $months = [];
        foreach ($periods->regularYears() as $year) {
            if (isset($year['id'])) {
                $months[(int) $year['id']] = (int) $year['months'];
            }
        }

        $years = [];
        foreach ($periods->years() as $year) {
            $count = $months[$year['id']] ?? 0;
            if ($count > 0) {
                $years[] = ['id' => $year['id'], 'name' => $year['name'], 'months' => $count];
            }
        }
        return $years;
    }

    /**
     * Aktuální fiskální rok: rok obsahující datum, jinak nejnovější
     * z nabídky; bez roků null.
     *
     * @param list<array{id: int, name: string, months: int}> $years nabídka filtru
     */
    private static function currentYear(FiscalPeriodProvider $periods, array $years, string $date): ?int
    {
        $ids = array_column($years, 'id');
        $current = $periods->yearForDate($date);
        if ($current !== null && in_array($current['id'], $ids, true)) {
            return $current['id'];
        }
        return $ids[0] ?? null;
    }
}
