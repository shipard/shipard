<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Alerts\AlertReconciler;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Core\Alerts\AlertsViewer;
use Shipard\Module\Economy\Vat\DeductionCoefficientsViewer;
use Shipard\Module\Economy\Vat\FilingsViewer;
use Shipard\Module\Economy\Vat\ReportPeriodsViewer;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Převod filtrů typu `enum` na `select` (#213 U14): volba „Vše“ z nabídky
 * zmizela — je to prázdná hodnota selectu — a seznam bez filtru i se
 * starou hodnotou „vše“ (`all`, `0` z otevřené starší stránky) vrací
 * všechno. Kurzovní lístky mají totéž ve svém testu.
 */
class SelectFilterConversionTest extends TestCase
{
    /** @var list<array{sql: string, params: list<mixed>}> */
    private array $queries = [];

    /**
     * @param class-string<TableViewer> $class
     * @param array<string, list<array<string, mixed>>> $rowsBySql úryvek SQL → řádky
     */
    private function viewer(string $class, string $table, array $rowsBySql = []): TableViewer
    {
        $this->queries = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(function (string $sql, ...$params) use ($rowsBySql): array {
            $this->queries[] = ['sql' => $sql, 'params' => $params];
            foreach ($rowsBySql as $needle => $rows) {
                if (str_contains($sql, $needle)) {
                    return $rows;
                }
            }
            return [];
        });

        $viewer = new $class($db, $table);
        $viewer->setConfig(ConfigRuntimeFactory::fromItems([
            'economy.vat.reportTypes' => [
                'return' => ['name' => 'Přiznání k DPH'],
                'cs'     => ['name' => 'Kontrolní hlášení'],
            ],
            'economy.vat.filingKinds' => [
                'regular'    => ['name' => 'Řádné'],
                'corrective' => ['name' => 'Opravné'],
            ],
        ]));
        $viewer->setLanguage('cs');
        return $viewer;
    }

    /** SQL posledního dotazu seznamu (dotazy nabídek filtrů se přeskočí). */
    private function listSql(): string
    {
        return $this->queries[array_key_last($this->queries)]['sql'];
    }

    /** @param list<array<string, mixed>> $filters */
    private function assertSelectsWithoutAllOption(array $filters, array $expectedIds): void
    {
        $this->assertSame($expectedIds, array_column($filters, 'id'));
        foreach ($filters as $filter) {
            $this->assertSame('select', $filter['type'], $filter['id']);
            $this->assertSame(ViewerFilter::PLACEMENT_BAR, $filter['placement'], $filter['id']);
            foreach (array_column($filter['options'], 'value') as $value) {
                $this->assertNotContains((string) $value, ['all', '0', ''], $filter['id'] . ': „Vše“ není volba');
            }
        }
    }

    // ── Upozornění ──────────────────────────────────────────────────────────

    public function testAlertsFilterIsASelectWithOpenAsDefault(): void
    {
        $filters = $this->viewer(AlertsViewer::class, 'core_alerts_alerts')->getFilters();

        $this->assertSelectsWithoutAllOption($filters, ['alert_state']);
        $this->assertSame('open', $filters[0]['default'], 'seznam se otevře s otevřenými upozorněními');
        $this->assertSame(
            ['open', 'active', 'snoozed', 'resolved', 'dismissed'],
            array_column($filters[0]['options'], 'value'),
        );
    }

    /** Výchozí hodnotu posílá frontend — výsledek je stejný jako dřív bez filtru. */
    public function testAlertsDefaultValueSelectsOpenAlerts(): void
    {
        $viewer = $this->viewer(AlertsViewer::class, 'core_alerts_alerts');
        $viewer->selectRows(null, [['id' => 'alert_state', 'value' => 'open']], 0);

        $this->assertStringContainsString('WHERE `alert_state` IN %in', $this->listSql());
        $this->assertSame(
            [[AlertReconciler::STATE_ACTIVE, AlertReconciler::STATE_SNOOZED]],
            $this->queries[0]['params'],
        );
    }

    /** Bez hodnoty (uživatel zvolil Vše) i se starou hodnotou `all` jsou vidět všechna upozornění. */
    public function testAlertsWithoutFilterShowEverything(): void
    {
        $viewer = $this->viewer(AlertsViewer::class, 'core_alerts_alerts');

        foreach ([[], [['id' => 'alert_state', 'value' => '']], [['id' => 'alert_state', 'value' => 'all']]] as $filters) {
            $viewer->selectRows(null, $filters, 0);
            $this->assertStringNotContainsString('WHERE', $this->listSql());
        }

        $viewer->selectRows(null, [['id' => 'alert_state', 'value' => 'resolved']], 0);
        $this->assertStringContainsString('WHERE `alert_state` = %i', $this->listSql());
    }

    // ── Koeficienty odpočtu ─────────────────────────────────────────────────

    public function testDeductionCoefficientFilters(): void
    {
        $viewer = $this->viewer(DeductionCoefficientsViewer::class, 'economy_vat_deduction_coefficients', [
            'economy_codebooks_vat_registrations' => [['id' => 1, 'name' => 'CZ'], ['id' => 2, 'name' => 'SK']],
            'SELECT DISTINCT `year`'              => [['y' => 2026], ['y' => 2025]],
        ]);

        $filters = $viewer->getFilters();
        $this->assertSelectsWithoutAllOption($filters, ['vat_registration', 'year']);
        $this->assertArrayNotHasKey('default', $filters[0]);
        $this->assertArrayNotHasKey('default', $filters[1]);
        $this->assertSame(['2026', '2025'], array_column($filters[1]['options'], 'value'));

        foreach ([[], [['id' => 'year', 'value' => '0'], ['id' => 'vat_registration', 'value' => '0']]] as $none) {
            $viewer->selectRows(null, $none, 0);
            $this->assertStringNotContainsString('`year` = %i', $this->listSql());
            $this->assertStringNotContainsString('`vat_registration` = %i', $this->listSql());
        }

        $viewer->selectRows(null, [['id' => 'year', 'value' => '2026'], ['id' => 'vat_registration', 'value' => '2']], 0);
        $this->assertStringContainsString('`year` = %i', $this->listSql());
        $this->assertStringContainsString('`vat_registration` = %i', $this->listSql());
    }

    // ── Podání DPH ──────────────────────────────────────────────────────────

    public function testFilingFilters(): void
    {
        $viewer = $this->viewer(FilingsViewer::class, 'economy_vat_filings', [
            'SELECT DISTINCT YEAR(`date_issue`)' => [['y' => 2026]],
        ]);

        $filters = $viewer->getFilters();
        $this->assertSelectsWithoutAllOption($filters, ['report_type', 'filing_kind', 'year']);
        foreach ($filters as $filter) {
            $this->assertArrayNotHasKey('default', $filter, $filter['id']);
        }
        $this->assertSame(['return', 'cs'], array_column($filters[0]['options'], 'value'));

        foreach ([[], [['id' => 'report_type', 'value' => 'all'], ['id' => 'filing_kind', 'value' => 'all'], ['id' => 'year', 'value' => '0']]] as $none) {
            $viewer->selectRows(null, $none, 0);
            $this->assertStringNotContainsString('`report_type` = %s', $this->listSql());
            $this->assertStringNotContainsString('`filing_kind` = %s', $this->listSql());
            $this->assertStringNotContainsString('YEAR(`date_issue`) = %i', $this->listSql());
        }

        $viewer->selectRows(null, [['id' => 'report_type', 'value' => 'cs'], ['id' => 'year', 'value' => '2026']], 0);
        $this->assertStringContainsString('`report_type` = %s', $this->listSql());
        $this->assertStringContainsString('YEAR(`date_issue`) = %i', $this->listSql());
    }

    // ── Období DPH ──────────────────────────────────────────────────────────

    public function testReportPeriodFilters(): void
    {
        $viewer = $this->viewer(ReportPeriodsViewer::class, 'economy_vat_report_periods', [
            'economy_codebooks_vat_registrations' => [['id' => 1, 'name' => 'CZ'], ['id' => 2, 'name' => 'SK']],
            'SELECT DISTINCT YEAR(`date_begin`)'  => [['y' => 2026]],
        ]);

        $filters = $viewer->getFilters();
        $this->assertSelectsWithoutAllOption($filters, ['report_type', 'vat_registration', 'year']);
        foreach ($filters as $filter) {
            $this->assertArrayNotHasKey('default', $filter, $filter['id']);
        }

        foreach ([[], [['id' => 'report_type', 'value' => 'all'], ['id' => 'vat_registration', 'value' => '0'], ['id' => 'year', 'value' => '0']]] as $none) {
            $viewer->selectRows(null, $none, 0);
            $this->assertStringNotContainsString('`report_type` = %s', $this->listSql());
            $this->assertStringNotContainsString('`vat_registration` = %i', $this->listSql());
            $this->assertStringNotContainsString('YEAR(`date_begin`) = %i', $this->listSql());
        }

        $viewer->selectRows(null, [['id' => 'vat_registration', 'value' => '2']], 0);
        $this->assertStringContainsString('`vat_registration` = %i', $this->listSql());
    }

    /** Jediná registrace filtr registrace nenabízí — není z čeho vybírat. */
    public function testSingleRegistrationHasNoRegistrationFilter(): void
    {
        $viewer = $this->viewer(ReportPeriodsViewer::class, 'economy_vat_report_periods', [
            'economy_codebooks_vat_registrations' => [['id' => 1, 'name' => 'CZ']],
        ]);

        $this->assertSame(['report_type'], array_column($viewer->getFilters(), 'id'));
    }
}
