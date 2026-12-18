<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Accounting;

use Shipard\Module\Economy\Accounting\JournalViewer;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Filtr období deníku nad skutečnou databází (#213 U2): hodnota celého
 * roku dává součty jako dřívější filtr roku (podmínka na `fiscal_year`,
 * včetně otevíracího období), hodnota měsíce jako dřívější filtr měsíce
 * (podmínka na `fiscal_month`). Jen čte.
 */
class JournalViewerPeriodTest extends IntegrationTestCase
{
    private const JOURNAL = 'economy_accounting_journal';

    private function viewer(): JournalViewer
    {
        $viewer = new JournalViewer($this->db, self::JOURNAL);
        $viewer->setLanguage('cs');
        return $viewer;
    }

    /** @return array{0: string, 1: string} součty MD a DAL, jak je formátuje viewer */
    private function footer(string $period): array
    {
        $footer = $this->viewer()->renderGridFooter(null, [['id' => 'fiscal_year', 'value' => $period]]);
        return [$footer['money_dr']['text'], $footer['money_cr']['text']];
    }

    /** @return array{0: string, 1: string} */
    private function sums(string $condition, int $id): array
    {
        $row = $this->db->fetchRow(
            'SELECT SUM(`money_dr`) AS dr, SUM(`money_cr`) AS cr FROM `' . self::JOURNAL . '` WHERE ' . $condition,
            $id,
        );
        return [
            number_format((float) ($row['dr'] ?? 0), 2, ',', ' '),
            number_format((float) ($row['cr'] ?? 0), 2, ',', ' '),
        ];
    }

    /** Rok s nejvíc řádky deníku a jeho běžný měsíc s nejvíc řádky. */
    private function busiestYearAndMonth(): array
    {
        $year = $this->db->fetchRow(
            'SELECT `fiscal_year` AS id, COUNT(*) AS cnt FROM `' . self::JOURNAL . '`'
            . ' WHERE `fiscal_year` IS NOT NULL GROUP BY `fiscal_year` ORDER BY cnt DESC LIMIT 1',
        );
        if ($year === null) {
            $this->markTestSkipped('DS nemá řádky deníku');
        }
        $yearId = (int) $year['id'];

        $regular = $this->db->fetchAll(
            'SELECT `id` FROM `economy_codebooks_fiscal_months` WHERE `fiscal_year` = %i AND `period_type` = 1'
            . ' ORDER BY `date_begin`, `id`',
            $yearId,
        );
        $month = $this->db->fetchRow(
            'SELECT `fiscal_month` AS id, COUNT(*) AS cnt FROM `' . self::JOURNAL . '`'
            . ' WHERE `fiscal_month` IN %in GROUP BY `fiscal_month` ORDER BY cnt DESC LIMIT 1',
            array_map(static fn (array $m): int => (int) $m['id'], $regular),
        );
        if ($month === null) {
            $this->markTestSkipped('rok nemá řádky deníku v běžném měsíci');
        }
        $position = array_search((int) $month['id'], array_map(static fn (array $m): int => (int) $m['id'], $regular), true) + 1;

        return [$yearId, (int) $month['id'], $position, count($regular)];
    }

    public function testWholeYearMatchesTheFormerYearFilter(): void
    {
        [$yearId] = $this->busiestYearAndMonth();

        $this->assertSame($this->sums('`fiscal_year` = %i', $yearId), $this->footer((string) $yearId));
    }

    public function testMonthMatchesTheFormerMonthFilter(): void
    {
        [$yearId, $monthId, $position] = $this->busiestYearAndMonth();

        $this->assertSame(
            $this->sums('`fiscal_month` = %i', $monthId),
            $this->footer($yearId . ':' . $position . '-' . $position),
        );
    }

    /** Rok rozložený na všechny běžné měsíce otevírací období nezahrnuje — celý rok ano. */
    public function testAllRegularMonthsLeaveOutTheOpeningPeriod(): void
    {
        [$yearId, , , $count] = $this->busiestYearAndMonth();

        $regular = $this->db->fetchRow(
            'SELECT SUM(j.`money_dr`) AS dr, SUM(j.`money_cr`) AS cr FROM `' . self::JOURNAL . '` j'
            . ' JOIN `economy_codebooks_fiscal_months` m ON m.`id` = j.`fiscal_month`'
            . ' WHERE j.`fiscal_year` = %i AND m.`period_type` = 1',
            $yearId,
        );

        $this->assertSame(
            [number_format((float) ($regular['dr'] ?? 0), 2, ',', ' '), number_format((float) ($regular['cr'] ?? 0), 2, ',', ' ')],
            $this->footer($yearId . ':1-' . $count),
        );
    }

    public function testDefinitionOffersYearsOfTheDataSource(): void
    {
        $period = $this->viewer()->getFilters()[0];

        $this->assertSame('fiscal_year', $period['id']);
        $this->assertSame('period', $period['type']);
        $years = $this->db->fetchAll(
            'SELECT DISTINCT y.`id` FROM `economy_codebooks_fiscal_years` y'
            . ' JOIN `economy_codebooks_fiscal_months` m ON m.`fiscal_year` = y.`id` AND m.`period_type` = 1'
            . ' WHERE y.`docState` != 90 ORDER BY y.`date_begin` DESC',
        );
        $this->assertSame(
            array_map(static fn (array $y): int => (int) $y['id'], $years),
            array_column($period['fiscalYears'], 'id'),
        );
    }
}
