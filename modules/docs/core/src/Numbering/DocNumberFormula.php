<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core\Numbering;

use Dibi\Connection;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Numbering\NumberContext;
use Shipard\Core\Numbering\NumberPattern;
use Shipard\Module\Economy\Codebooks\FiscalYearLookup;

/**
 * Číslo dokladu ze vzorce číselné řady (#110 D17, #185 D111) — jeden
 * výpočet pro přidělení čísla ({@see \Shipard\Module\Docs\Core\DocDocument})
 * i pro toho, kdo potřebuje vědět, jaké číslo by řada dokladu s daným
 * pořadím dala (převod dokladů: pořadí čísla ze zdroje se přebírá jen tehdy,
 * když ho vzorec cílové řady dá přesně).
 *
 * Vzorec vyhodnocuje {@see NumberPattern}; doklady k němu dodávají doménový
 * placeholder `%D` (kód typu dokladu `doc_id_code`) a popisek roku.
 */
final class DocNumberFormula
{
    /** Řada s čítačem podle fiskálního roku — výchozí rozsah čítače. */
    private const RESET_FISCAL_YEAR = 'fiscal_year';

    /**
     * @param string $pattern vzorec čísla řady (`doc_number_pattern`)
     * @param string $seriesCode kód řady v čísle (`doc_number_code`)
     * @param string $docIdCode kód typu dokladu pro `%D`
     * @param string|\Closure(): string $yearLabel popisek roku — closure se
     *        vyhodnotí líně, jen když vzorec rok obsahuje
     */
    public static function number(string $pattern, string $seriesCode, string $docIdCode, string|\Closure $yearLabel, int $sequence): string
    {
        return NumberPattern::resolve($pattern, new NumberContext(
            sequence: $sequence,
            seriesCode: $seriesCode,
            yearLabel: $yearLabel,
            domain: ['D' => $docIdCode],
        ));
    }

    /** Kód typu dokladu pro `%D` z `docs.core.docTypes`; neznámý typ = prázdný. */
    public static function docIdCode(?ConfigRuntime $config, string $docType): string
    {
        if ($docType === '' || $config === null) {
            return '';
        }
        $types = $config->cfgItem('docs.core.docTypes');
        return is_array($types) && isset($types[$docType]['doc_id_code'])
            ? (string) $types[$docType]['doc_id_code']
            : '';
    }

    /**
     * Popisek roku pro `%y` / `%Y`: z fiskálního roku hlavičky, bez něj
     * (nebo bez DB) rok účetního data, jinak aktuální rok.
     */
    public static function yearLabel(?Connection $db, mixed $fiscalYearId, string $accountingDate): string
    {
        if (empty($fiscalYearId) || $db === null) {
            return FiscalYearLookup::labelFromDate($accountingDate);
        }
        return FiscalYearLookup::yearLabel($db, (int) $fiscalYearId);
    }

    /**
     * Popisek roku, jaký by číslo dostalo při přidělení řadou: řada
     * s čítačem podle fiskálního roku bere fiskální rok účetního data,
     * průběžná řada rok účetního data.
     *
     * @param array<string, mixed> $series řádek číselné řady
     */
    public static function yearLabelOfSeries(Connection $db, array $series, string $accountingDate): string
    {
        $fiscalYearId = (string) ($series['reset_scope'] ?? self::RESET_FISCAL_YEAR) === self::RESET_FISCAL_YEAR
            ? FiscalYearLookup::yearIdForDate($db, $accountingDate)
            : null;
        return self::yearLabel($db, $fiscalYearId, $accountingDate);
    }

    /**
     * Číslo, které by řada dala dokladu typu `$docType` s účetním datem
     * `$accountingDate` a pořadím `$sequence` — stejný výpočet jako
     * přidělení čísla při potvrzení dokladu.
     *
     * @param array<string, mixed> $series řádek číselné řady
     */
    public static function numberOfSeries(Connection $db, ?ConfigRuntime $config, array $series, string $docType, string $accountingDate, int $sequence): string
    {
        return self::number(
            (string) ($series['doc_number_pattern'] ?? ''),
            (string) ($series['doc_number_code'] ?? ''),
            self::docIdCode($config, $docType),
            static fn (): string => self::yearLabelOfSeries($db, $series, $accountingDate),
            $sequence,
        );
    }
}
