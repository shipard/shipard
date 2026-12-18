<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accbal;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accbal\LedgerViewer;
use Shipard\Tests\Fixtures\Core\Viewer\ViewerTexts;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Tests\Fixtures\Reports\FakeFiscalPeriodProvider;

/**
 * Viewer saldo pohybů — grid layout se skupinami per partner
 * (docs/viewer-grid.md §7.4): řazení primárně dle partnera (kontrakt D12),
 * uvnitř po klíči případu, viewGroup filtr přes kód saldokonta, zůstatek
 * případu z agregátu CaseQuery (#69 D1), footer se součty v domácí měně
 * sdílející WHERE se selectRows vč. filtru „Jen otevřené" (otevřenost případu).
 */
class LedgerViewerTest extends TestCase
{
    /** @var list<array{sql: string, params: array}> */
    private array $queries = [];

    private function makeViewer(array $fetchAllRows = [], ?array $fetchRowResult = null): LedgerViewer
    {
        $this->queries = [];

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(
            function (string $sql, ...$params) use ($fetchAllRows): array {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return $fetchAllRows;
            },
        );
        $db->method('fetchRow')->willReturnCallback(
            function (string $sql, ...$params) use ($fetchRowResult): ?array {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return $fetchRowResult;
            },
        );

        $viewer = new LedgerViewer($db, 'economy_accbal_ledger');
        $viewer->setLanguage('cs');
        $viewer->setConfig(ViewerTexts::config(['economy.accbal.viewerDetailLabels', 'economy.accbal.balSides']));
        $viewer->setTables(ViewerTexts::tables(['economy_accbal_ledger']));
        return $viewer;
    }

    // ── selectRows: JOIN deníku + řazení per partner (D12) ──────────────────

    public function testSelectRowsJoinsJournalAndOrdersByPartner(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [], 0);

        $sql = $this->queries[0]['sql'];
        $this->assertStringContainsString('LEFT JOIN `economy_accounting_journal` j ON j.`id` = l.`journal_row`', $sql);
        $this->assertStringContainsString('j.`accounting_date`, j.`operation`', $sql, 'operace pro popis bankovního pohybu (D23)');
        // Zůstatek případu korelovaným subdotazem klíče (CaseQuery), NULL-safe.
        $this->assertStringContainsString('END) FROM [economy_accbal_ledger] x WHERE x.[balance] = l.[balance]', $sql);
        $this->assertStringContainsString('x.[specific_symbol] <=> l.[specific_symbol] AND x.[currency] <=> l.[currency]) AS case_residual', $sql);
        $this->assertStringNotContainsString('LEFT JOIN (SELECT', $sql, 'žádný derived join (MariaDB split_materialized + <=> vrací NULL)');
        // D12: primárně partner (bez partnera na konec), l.partner jistí
        // shodná jména; uvnitř klíč případu, role + datum.
        $this->assertStringContainsString(
            'ORDER BY ISNULL(p.`full_name`) ASC, p.`full_name` ASC, l.`partner` ASC,'
            . ' l.`fiscal_year` ASC, l.`balance` ASC, l.`currency` ASC,'
            . ' l.`payment_reference` ASC, l.`specific_symbol` ASC,'
            . ' l.`bal_side` ASC, j.`accounting_date` ASC, l.`id` ASC',
            $sql,
        );
        $this->assertStringContainsString('LIMIT 0, 51', $sql, 'pageSize + 1 kvůli hasMore');
    }

    public function testPeriodFilterIsFirstWithCurrentYearDefault(): void
    {
        $viewer = $this->makeViewer();
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $viewer->setFiscalPeriodProvider(new FakeFiscalPeriodProvider(
            [['id' => 2, 'name' => '2027'], ['id' => 1, 'name' => '2026']],
            [$today => ['id' => 1, 'name' => '2026']],
        ));

        $filters = $viewer->getFilters();

        $this->assertSame(['fiscal_year', 'partner', 'payment_reference', 'specific_symbol', 'only_open'], array_column($filters, 'id'));
        $this->assertSame('period', $filters[0]['type']);
        $this->assertSame([2, 1], array_column($filters[0]['fiscalYears'], 'id'));
        $this->assertSame(['year'], $filters[0]['granularities']);
        $this->assertSame('1', $filters[0]['default']);
        $this->assertSame(
            ['bar', 'bar', 'more', 'more', 'bar'],
            array_map(ViewerFilter::placementOf(...), $filters),
            'lišta: Období, Partner, Jen otevřené (#213 U14)',
        );
    }

    public function testFiscalYearFilterSharedByFooter(): void
    {
        $viewer = $this->makeViewer(fetchRowResult: []);
        $filters = [['id' => 'fiscal_year', 'value' => '1']];

        $viewer->selectRows(null, $filters, 0);
        $viewer->renderGridFooter(null, $filters);

        $this->assertCount(2, $this->queries);
        foreach ($this->queries as $q) {
            $this->assertStringContainsString('WHERE l.`fiscal_year` = %i', $q['sql']);
            $this->assertSame([1], $q['params']);
        }

        $this->makeViewer()->selectRows(null, [], 0);
        $this->assertStringNotContainsString('fiscal_year` =', $this->queries[0]['sql'], 'bez filtru všechna období');
    }

    public function testViewGroupFilterMatchesBalanceCode(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [['id' => 'viewGroup', 'value' => 'receivables']], 0);

        ['sql' => $sql, 'params' => $params] = $this->queries[0];
        $this->assertStringContainsString('b.`code` = %s', $sql);
        $this->assertSame(['receivables'], $params);
    }

    public function testViewGroupAllAndStaleActiveSkipCondition(): void
    {
        foreach (['all', 'active'] as $vg) {
            $viewer = $this->makeViewer();
            $viewer->selectRows(null, [['id' => 'viewGroup', 'value' => $vg]], 0);
            ['sql' => $sql, 'params' => $params] = $this->queries[0];
            $this->assertStringNotContainsString('b.`code`', $sql, "viewGroup={$vg}");
            $this->assertSame([], $params, "viewGroup={$vg}");
        }
    }

    public function testOnlyOpenFilterIsCaseOpenness(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [['id' => 'only_open', 'value' => '1']], 0);

        // Pohyb je otevřený, když je otevřený jeho případ — podmínka nad
        // agregátem z joinu, ne HAVING per řádek.
        $sql = $this->queries[0]['sql'];
        $this->assertStringContainsString(' WHERE (SELECT SUM(CASE WHEN x.[bal_side] = 0', $sql);
        $this->assertStringContainsString('<=> l.[currency]) <> 0 ORDER BY', $sql);
        $this->assertStringNotContainsString('HAVING', $sql);
    }

    public function testSymbolFiltersArePrefixMatches(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [
            ['id' => 'payment_reference', 'value' => '2026'],
            ['id' => 'specific_symbol', 'value' => '7'],
        ], 0);

        ['sql' => $sql, 'params' => $params] = $this->queries[0];
        $this->assertStringContainsString('l.`payment_reference` LIKE %s AND l.`specific_symbol` LIKE %s', $sql);
        $this->assertSame(['2026%', '7%'], $params);
    }

    // ── Grid: layout, sloupce ────────────────────────────────────────────────

    public function testDefaultLayoutIsGrid(): void
    {
        $this->assertSame('grid', $this->makeViewer()->getDefaultLayout());
    }

    public function testGridColumnsShapeWithoutSortable(): void
    {
        $columns = $this->makeViewer()->getGridColumns();

        $this->assertSame(
            ['accounting_date', 'role', 'payment_reference', 'specific_symbol', 'due_date', 'amount', 'case_residual', 'text', 'balance'],
            array_column($columns, 'id'),
        );
        // Sort klikem by rozbil clustering skupin (D12) — žádný sloupec
        // nesmí být sortable.
        foreach ($columns as $col) {
            $this->assertArrayNotHasKey('sortable', $col, $col['id']);
        }
    }

    // ── Grid: render řádků se skupinami ─────────────────────────────────────

    public function testRenderGridRowWithPartnerGroup(): void
    {
        $row = $this->makeViewer()->renderGridRow([
            'id'                 => 7,
            'bal_side'           => 0,
            'partner'            => 42,
            'partner_name'       => 'AKIMA, spol. s r.o.',
            'accounting_date'    => '2026-07-01',
            'payment_reference'  => '2026001',
            'specific_symbol'    => '77',
            'due_date'           => '2026-07-15',
            'currency'           => 'czk',
            'amount'             => 12100.0,
            'case_residual'      => 12100.0,
            'text'               => 'FV 2026001',
            'balance_name'       => 'Pohledávky z obchodních vztahů',
            'balance_short_name' => 'Pohledávky',
        ]);

        $this->assertSame(7, $row['id']);
        $this->assertSame('primary', $row['stateStyle']);
        $this->assertSame(['key' => 'p42', 'label' => 'AKIMA, spol. s r.o.'], $row['group']);
        $this->assertSame(['text' => 'Předpis'], $row['cells']['role']);
        $this->assertSame(
            [['text' => '12 100,00', 'class' => 'amount'], ['text' => 'CZK', 'class' => 'muted']],
            $row['cells']['amount'],
        );
        $this->assertSame('77', $row['cells']['specific_symbol']);
        $this->assertSame(['text' => '12 100,00', 'class' => 'amount'], $row['cells']['case_residual']);
        $this->assertSame('Pohledávky', $row['cells']['balance'], 'short_name má přednost');
        $this->assertSame('01.07.2026', $row['cells']['accounting_date']);
    }

    public function testRenderGridRowWithoutPartnerAndSettled(): void
    {
        $row = $this->makeViewer()->renderGridRow([
            'id'           => 8,
            'bal_side'     => 1,
            'partner'      => null,
            'partner_name' => null,
            'currency'     => 'czk',
            'amount'        => 500.0,
            'case_residual' => 0.0,
            'balance_name'  => 'Nespárované platby',
        ]);

        $this->assertSame(['key' => 'p0', 'label' => '(Bez partnera)'], $row['group']);
        $this->assertSame('done', $row['stateStyle']);
        $this->assertSame(['text' => 'Úhrada'], $row['cells']['role']);
        $this->assertNull($row['cells']['case_residual'], 'uzavřený případ má prázdný zůstatek');
        $this->assertSame('Nespárované platby', $row['cells']['balance'], 'fallback na name');
    }

    public function testBankMovementIsLabelledByDirectionNotBalSide(): void
    {
        // #69 D23: bankovní záloha na 324 DAL je datově předpis, uživatel vidí
        // platbu podle směru; stateStyle řádku dál z bal_side. Role je prostý
        // text bez pilulky (#153 D105).
        $viewer = $this->makeViewer();
        $base = ['id' => 9, 'source_kind' => 'bankTransaction', 'currency' => 'czk', 'amount' => 1000.0, 'case_residual' => 1000.0];

        $row = $viewer->renderGridRow($base + ['bal_side' => 0, 'operation' => 'payment.in']);
        $this->assertSame(['text' => 'Příjem'], $row['cells']['role']);
        $this->assertSame('primary', $row['stateStyle']);

        $row = $viewer->renderGridRow($base + ['bal_side' => 1, 'operation' => 'payment.out']);
        $this->assertSame(['text' => 'Výdaj'], $row['cells']['role']);

        $row = $viewer->renderGridRow($base + ['bal_side' => 1, 'operation' => 'fee.out']);
        $this->assertSame(['text' => 'Platba'], $row['cells']['role'], 'jiná bankovní operace = obecná platba');

        $list = $viewer->renderRow($base + ['bal_side' => 0, 'operation' => 'payment.in', 'account_number' => '324001']);
        $this->assertContains(['text' => 'Příjem', 'class' => 'muted'], $list['t2']);

        $doc = $viewer->renderGridRow(['id' => 10, 'source_kind' => 'doc', 'bal_side' => 0, 'operation' => 'payment.receivable', 'currency' => 'czk', 'amount' => 100.0]);
        $this->assertSame(['text' => 'Předpis'], $doc['cells']['role'], 'doklad dál podle bal_side');
    }

    public function testRenderDetailJoinsJournalForOperation(): void
    {
        $viewer = $this->makeViewer(fetchRowResult: [
            'id' => 9, 'balance' => 4, 'bal_side' => 0, 'source_kind' => 'bankTransaction',
            'operation' => 'payment.in', 'fiscal_year' => 7, 'partner' => 42,
            'payment_reference' => 'VS1', 'specific_symbol' => null, 'currency' => 'czk',
            'home_currency' => 'czk', 'amount' => 1000.0, 'amount_hc' => 1000.0,
            'balance_name' => 'Přijaté zálohy', 'partner_name' => 'Partner',
        ]);
        $detail = $viewer->renderDetail(9);

        $this->assertStringContainsString('LEFT JOIN `economy_accounting_journal` j ON j.`id` = l.`journal_row`', $this->queries[0]['sql']);
        $this->assertStringContainsString('j.`operation`', $this->queries[0]['sql']);
        $items = $detail['tabs'][0]['content']['groups'][0]['items'] ?? [];
        $this->assertContains(['label' => 'Role', 'value' => 'Příjem'], $items);
    }

    public function testOverviewOmitsHeaderValuesAndShowsTextOnlyWhenNotTheTitle(): void
    {
        $row = [
            'id' => 9, 'balance' => 4, 'bal_side' => 0, 'source_kind' => 'bankTransaction',
            'operation' => 'payment.in', 'fiscal_year' => 7, 'partner' => 42,
            'payment_reference' => 'VS1', 'specific_symbol' => null, 'currency' => 'czk',
            'home_currency' => 'czk', 'amount' => 1000.0, 'amount_hc' => 1000.0,
            'balance_name' => 'Přijaté zálohy', 'partner_name' => 'Partner',
            'account_number' => '324000', 'text' => 'Záloha',
        ];
        $detail = $this->makeViewer(fetchRowResult: $row)->renderDetail(9);

        $this->assertSame('Partner', $detail['title']);
        $this->assertSame('324000 · 1 000,00 CZK', $detail['subtitle']);
        $groups = $detail['tabs'][0]['content']['groups'];
        $this->assertNotContains('Částky', array_column($groups, 'title'), 'částku v měně pohybu nese podtitul');
        $move = array_column($groups[0]['items'], 'value', 'label');
        $this->assertSame('Záloha', $move['Text']);
        $this->assertArrayNotHasKey('Partner', $move);
        $this->assertArrayNotHasKey('Účet', $move);

        // Bez partnera je titulkem text — v Přehledu pak není (#140 §2).
        $detail = $this->makeViewer(fetchRowResult: ['partner_name' => null] + $row)->renderDetail(9);
        $this->assertSame('Záloha', $detail['title']);
        $move = array_column($detail['tabs'][0]['content']['groups'][0]['items'], 'value', 'label');
        $this->assertArrayNotHasKey('Text', $move);
    }

    // ── Grid: footer (D7) ────────────────────────────────────────────────────

    public function testRenderGridFooterSharesWhereAndComputesBalance(): void
    {
        $viewer = $this->makeViewer(fetchRowResult: [
            'sum_requests'  => 250000.0,
            'sum_payments'  => 100000.0,
            'home_currency' => 'czk',
        ]);

        $footer = $viewer->renderGridFooter(null, [['id' => 'viewGroup', 'value' => 'payables']]);

        ['sql' => $sql, 'params' => $params] = $this->queries[0];
        $this->assertStringContainsString('b.`code` = %s', $sql, 'footer sdílí WHERE se selectRows');
        $this->assertSame(['payables'], $params);
        $this->assertStringContainsString('SUM(CASE WHEN l.`bal_side` = 0 THEN l.`amount_hc` ELSE 0 END)', $sql);

        $this->assertSame(
            [
                ['text' => 'Zůstatek', 'class' => 'muted'],
                ['text' => '150 000,00 CZK', 'class' => 'amount'],
            ],
            $footer['case_residual'],
        );
        $this->assertSame(
            [
                ['text' => 'Předpisy', 'class' => 'muted'],
                ['text' => '250 000,00 CZK'],
                ['text' => 'Úhrady', 'class' => 'muted'],
                ['text' => '100 000,00 CZK'],
            ],
            $footer['text'],
        );
    }

    public function testRenderGridFooterFiltersOnlyOpenByCaseResidual(): void
    {
        $viewer = $this->makeViewer(fetchRowResult: []);
        $viewer->renderGridFooter(null, [['id' => 'only_open', 'value' => '1']]);

        $sql = $this->queries[0]['sql'];
        // Stejná podmínka jako v selectRows — agregace jen přes pohyby
        // otevřených případů.
        $this->assertStringContainsString(' WHERE (SELECT SUM(CASE WHEN x.[bal_side] = 0', $sql);
        $this->assertStringContainsString('<=> l.[currency]) <> 0', $sql);
    }

    public function testRenderGridFooterWithoutOnlyOpenSkipsCaseSubquery(): void
    {
        $viewer = $this->makeViewer(fetchRowResult: []);
        $viewer->renderGridFooter(null, []);

        $sql = $this->queries[0]['sql'];
        // Bez only_open se zůstatek případu per řádek nepočítá zbytečně.
        $this->assertStringNotContainsString('(SELECT SUM(', $sql);
    }
}
