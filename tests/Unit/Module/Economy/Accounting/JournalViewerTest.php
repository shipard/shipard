<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\Accounting\JournalViewer;
use Shipard\Tests\Fixtures\Core\Viewer\ViewerTexts;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Tests\Fixtures\Reports\FakeFiscalPeriodProvider;

/**
 * Viewer účetního deníku (Fáze 3): read-only seznam s filtry (fiskální
 * rok/měsíc, prefix účtu, partner, jen chyby) a fulltextem, render řádků
 * vč. chybových a cizoměnových, detail properties s akcí Otevřít doklad.
 */
class JournalViewerTest extends TestCase
{
    /** @var list<array{sql: string, params: array}> */
    private array $queries = [];

    /** @var array<string, mixed>|null cfgItem dimenzí deníku (null = DS bez dimenzí) */
    private ?array $dimensions = null;

    private function makeViewer(array $fetchAllRows = [], ?array $detailRow = null): JournalViewer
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
            function (string $sql, ...$params) use ($detailRow): ?array {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return $detailRow;
            },
        );

        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            fn (string $id): mixed => match ($id) {
                'docs.core.docTypes'      => ['invni' => ['name' => 'Faktura přijatá']],
                'docs.core.rowOperations' => ['purchase.goods' => ['name' => 'Nákup zboží']],
                'core.accounting.journalDimensions' => $this->dimensions,
                // Texty vieweru (MD / DAL) ze zdrojového katalogu v češtině (#133 D66).
                'economy.accounting.viewerDetailLabels' => ConfigLocalizer::localize(
                    JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/economy/accounting/config/viewerDetailLabels.jsonc'),
                    'cs',
                ),
                // Sdílené texty viewerů (Datum, VS, Osoba, Částky).
                'core.system.viewerDetailLabels' => ViewerTexts::catalog($id),
                default                   => null,
            },
        );

        $viewer = new JournalViewer($db, 'economy_accounting_journal');
        $viewer->setConfig($config);
        $viewer->setTables(ViewerTexts::tables(['economy_accounting_journal']));
        $viewer->setLanguage('cs');
        // Fiskální roky pro filtr období: 2027 (id 4) a 2026 (id 3), každý
        // s otevíracím obdobím a dvanácti běžnými měsíci (id roku × 100 + pořadí).
        $viewer->setFiscalPeriodProvider(new FakeFiscalPeriodProvider(
            [['id' => 4, 'name' => '2027'], ['id' => 3, 'name' => '2026']],
        ));
        return $viewer;
    }

    // ── selectRows: filtry ──────────────────────────────────────────────────

    public function testSelectRowsWithoutFiltersHasDefaultOrderAndLimit(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [], 0);

        $sql = $this->queries[0]['sql'];
        $this->assertStringNotContainsString('WHERE', $sql);
        $this->assertStringContainsString('ORDER BY j.`accounting_date` DESC, j.`id` DESC', $sql);
        $this->assertStringContainsString('LIMIT 0, 51', $sql, 'pageSize + 1 kvůli hasMore');
    }

    /** Celý rok: hodnota je holé id roku a podmínka je na sloupec roku — stejně jako dřívější filtr roku. */
    public function testWholeYearPeriodAndErrorFilters(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [
            ['id' => 'fiscal_year', 'value' => '3'],
            ['id' => 'only_errors', 'value' => '1'],
        ], 0);

        ['sql' => $sql, 'params' => $params] = $this->queries[0];
        $this->assertStringContainsString('WHERE j.`fiscal_year` = %i AND j.`is_error` = 1', $sql);
        $this->assertStringNotContainsString('fiscal_month', $this->extractWhere($sql), 'celý rok včetně otevíracího období');
        $this->assertSame([3], $params);
    }

    /** Interval měsíců: podmínka na sloupec měsíce, jen běžné měsíce intervalu. */
    public function testPeriodIntervalFiltersByRegularMonths(): void
    {
        $viewer = $this->makeViewer();

        $viewer->selectRows(null, [['id' => 'fiscal_year', 'value' => '3:5-5']], 0);
        ['sql' => $sql, 'params' => $params] = $this->queries[0];
        $this->assertStringContainsString('WHERE j.`fiscal_month` IN %in', $sql);
        $this->assertStringNotContainsString('j.`fiscal_year` = %i', $sql);
        $this->assertSame([[305]], $params, 'měsíc = dřívější filtr měsíce');

        $viewer->selectRows(null, [['id' => 'fiscal_year', 'value' => '3:1-3']], 0);
        $this->assertSame([[301, 302, 303]], $this->queries[1]['params'], 'čtvrtletí bez otevíracího období');
    }

    /** Neplatné období (nesmysl, cizí rok, obrácený interval, pololetí mimo nabídku) se ignoruje. */
    public function testInvalidPeriodIsIgnored(): void
    {
        $viewer = $this->makeViewer();

        foreach (['abc', '99', '3:6-4', '3:1-13', '3:1-6', '3:2-4'] as $value) {
            $this->queries = [];
            $viewer->selectRows(null, [['id' => 'fiscal_year', 'value' => $value]], 0);
            $this->assertStringNotContainsString('WHERE', $this->queries[0]['sql'], $value);
        }
    }

    /** Dřívější filtr měsíce zanikl — hodnota z otevřené starší stránky nic nefiltruje. */
    public function testRetiredMonthFilterIsIgnored(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [['id' => 'fiscal_month', 'value' => '15']], 0);

        $this->assertStringNotContainsString('WHERE', $this->queries[0]['sql']);
    }

    public function testAccountFilterIsPrefixMatchPartnerIsContains(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [
            ['id' => 'account', 'value' => '504'],
            ['id' => 'partner', 'value' => 'Tech'],
        ], 0);

        ['sql' => $sql, 'params' => $params] = $this->queries[0];
        $this->assertStringContainsString('j.`account_number` LIKE %s', $sql);
        $this->assertStringContainsString('p.`full_name` LIKE %~like~ COLLATE utf8mb4_uca1400_ai_ci', $sql);
        // prefix ručně, partner surový (wildcards + escapování přidá Dibi)
        $this->assertSame(['504%', 'Tech'], $params);
    }

    public function testUncheckedErrorFilterAndEmptyValuesAreIgnored(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows(null, [
            ['id' => 'only_errors', 'value' => ''],
            ['id' => 'fiscal_year', 'value' => ''],
        ], 0);

        $this->assertStringNotContainsString('WHERE', $this->queries[0]['sql']);
    }

    public function testSearchCoversTextDocNumberAndAccount(): void
    {
        $viewer = $this->makeViewer();
        $viewer->selectRows('518', [], 0);

        ['sql' => $sql, 'params' => $params] = $this->queries[0];
        $this->assertStringContainsString(
            '(j.`text` LIKE %~like~ COLLATE utf8mb4_uca1400_ai_ci'
            . ' OR j.`doc_number` LIKE %~like~ COLLATE utf8mb4_uca1400_ai_ci'
            . ' OR j.`account_number` LIKE %~like~ COLLATE utf8mb4_uca1400_ai_ci'
            . ' OR j.`payment_reference` LIKE %~like~ COLLATE utf8mb4_uca1400_ai_ci)',
            $sql,
        );
        $this->assertSame(['518', '518', '518', '518'], $params);
    }

    // ── renderRow ───────────────────────────────────────────────────────────

    private function journalRow(array $overrides = []): array
    {
        return array_merge([
            'id'              => 42,
            'accounting_date' => '2026-05-28',
            'doc_head'        => 7,
            'doc_number'      => 'FP-2026-0016',
            'account_number'  => '518100',
            'text'            => 'Konzultace',
            'money_dr'        => '6000.00',
            'money_cr'        => '0.00',
            'currency'        => 'czk',
            'money_dr_cur'    => '0.00',
            'money_cr_cur'    => '0.00',
            'is_error'        => 0,
            'partner_name'    => 'Česká Tech, s.r.o.',
        ], $overrides);
    }

    public function testRenderRowCarriesTextAccountDateAndAmount(): void
    {
        $row = $this->makeViewer()->renderRow($this->journalRow());

        $this->assertSame(42, $row['id']);
        $this->assertSame('Konzultace', $row['t1']);
        $this->assertSame('518100', $row['i1']);
        $this->assertSame('done', $row['stateStyle']);
        $this->assertSame(
            [
                ['text' => '28.05.2026'],
                ['text' => 'FP-2026-0016', 'class' => 'muted'],
                ['text' => 'Česká Tech, s.r.o.', 'class' => 'muted'],
            ],
            $row['t2'],
        );
        $this->assertSame(
            [
                ['text' => 'MD', 'class' => 'muted'],
                ['text' => '6 000,00', 'class' => 'amount'],
            ],
            $row['i2'],
        );
    }

    public function testErrorRowGetsErrorStyleAndWarningChip(): void
    {
        $row = $this->makeViewer()->renderRow($this->journalRow([
            'account_number' => '504???',
            'is_error'       => 1,
        ]));

        $this->assertSame('error', $row['stateStyle']);
        $this->assertContains(['text' => '⚠', 'class' => 'danger'], $row['t2']);
    }

    public function testForeignCurrencyRowAppendsCurAmount(): void
    {
        $row = $this->makeViewer()->renderRow($this->journalRow([
            'money_dr'     => '0.00',
            'money_cr'     => '2450.00',
            'currency'     => 'eur',
            'money_cr_cur' => '100.00',
        ]));

        $this->assertSame(
            [
                ['text' => 'DAL', 'class' => 'muted'],
                ['text' => '2 450,00', 'class' => 'amount'],
                ['text' => '100,00 EUR', 'class' => 'muted'],
            ],
            $row['i2'],
        );
    }

    // ── Grid layout (pilot F1) ──────────────────────────────────────────────

    public function testGridDefaultLayoutAndColumnsShape(): void
    {
        $viewer = $this->makeViewer();

        $this->assertSame('grid', $viewer->getDefaultLayout());

        $columns = $viewer->getGridColumns();
        $this->assertSame(
            ['accounting_date', 'doc_number', 'account_number', 'money_dr', 'money_cr', 'payment_reference', 'partner_name', 'text'],
            array_column($columns, 'id'),
        );
        $byId = array_column($columns, null, 'id');
        $this->assertSame('right', $byId['money_dr']['align']);
        $this->assertSame('right', $byId['money_cr']['align']);
        $this->assertTrue($byId['text']['grow']);
        $this->assertSame('Datum', $byId['accounting_date']['label'], 'cs labely');
    }

    public function testSortableColumns(): void
    {
        $columns = $this->makeViewer()->getGridColumns();

        $sortable = array_column(
            array_filter($columns, static fn (array $c): bool => ($c['sortable'] ?? false) === true),
            'id',
        );
        $this->assertSame(['accounting_date', 'account_number', 'money_dr', 'money_cr'], $sortable);
    }

    public function testInjectedSortOverridesOrderByWithUniqueTail(): void
    {
        $viewer = $this->makeViewer();
        $viewer->setSort(['column' => 'money_dr', 'dir' => 'desc']);
        $viewer->selectRows(null, [], 0);

        $sql = $this->queries[0]['sql'];
        $this->assertStringContainsString('ORDER BY j.`money_dr` DESC, j.`id` DESC', $sql);
        $this->assertStringNotContainsString('j.`accounting_date` DESC', $sql);
    }

    public function testSortOutsideMapKeepsDefaultOrder(): void
    {
        $viewer = $this->makeViewer();
        $viewer->setSort(['column' => 'text', 'dir' => 'asc']);
        $viewer->selectRows(null, [], 0);

        $this->assertStringContainsString(
            'ORDER BY j.`accounting_date` DESC, j.`id` DESC',
            $this->queries[0]['sql'],
        );
    }

    public function testRenderGridRowMapsCellsWithFormatting(): void
    {
        $row = $this->makeViewer()->renderGridRow($this->journalRow());

        $this->assertSame(42, $row['id']);
        $this->assertNull($row['stateStyle'], 'Proužek u deníku nenese informaci');
        $this->assertNull($row['rowClass']);
        $this->assertSame('28.05.2026', $row['cells']['accounting_date']);
        $this->assertSame(['text' => 'FP-2026-0016', 'class' => 'primary'], $row['cells']['doc_number']);
        $this->assertSame('518100', $row['cells']['account_number']);
        $this->assertSame([['text' => '6 000,00', 'class' => 'amount']], $row['cells']['money_dr']);
        $this->assertNull($row['cells']['money_cr'], 'Nulová strana = prázdná buňka');
        $this->assertSame('Česká Tech, s.r.o.', $row['cells']['partner_name']);
        $this->assertSame('Konzultace', $row['cells']['text']);
    }

    public function testRenderGridRowErrorGetsErrorRowClass(): void
    {
        $row = $this->makeViewer()->renderGridRow($this->journalRow(['is_error' => 1]));

        $this->assertSame('error', $row['rowClass']);
    }

    public function testRenderGridRowForeignCurrencyAppendsMutedSpan(): void
    {
        $row = $this->makeViewer()->renderGridRow($this->journalRow([
            'money_dr'     => '0.00',
            'money_cr'     => '2450.00',
            'currency'     => 'eur',
            'money_cr_cur' => '100.00',
        ]));

        $this->assertNull($row['cells']['money_dr']);
        $this->assertSame(
            [
                ['text' => '2 450,00', 'class' => 'amount'],
                ['text' => '100,00 EUR', 'class' => 'muted'],
            ],
            $row['cells']['money_cr'],
        );
    }

    public function testGridFooterSharesWhereConditionsWithSelectRows(): void
    {
        $viewer = $this->makeViewer([], ['sum_dr' => '6000.00', 'sum_cr' => '6000.00']);
        $search = '518';
        $filters = [
            ['id' => 'fiscal_year', 'value' => '3'],
            ['id' => 'partner', 'value' => 'Tech'],
            ['id' => 'only_errors', 'value' => '1'],
        ];

        $viewer->selectRows($search, $filters, 0);
        $footer = $viewer->renderGridFooter($search, $filters);

        [$rowsQuery, $footerQuery] = $this->queries;
        $this->assertStringContainsString('SUM(j.`money_dr`)', $footerQuery['sql']);
        $this->assertSame(
            $this->extractWhere($rowsQuery['sql']),
            $this->extractWhere($footerQuery['sql']),
            'Footer agreguje se stejnou WHERE skladbou jako selectRows',
        );
        $this->assertSame($rowsQuery['params'], $footerQuery['params']);

        $this->assertSame('Σ', $footer['accounting_date']);
        $this->assertSame(['text' => '6 000,00', 'class' => 'amount'], $footer['money_dr']);
        $this->assertSame(['text' => '6 000,00', 'class' => 'amount'], $footer['money_cr']);
    }

    /** WHERE část SQL bez ORDER BY/LIMIT — pro porovnání rows vs. footer. */
    private function extractWhere(string $sql): string
    {
        $start = strpos($sql, ' WHERE ');
        $this->assertNotFalse($start, 'Dotaz má WHERE');
        $where = substr($sql, $start);
        $end = strpos($where, ' ORDER BY');
        return $end !== false ? substr($where, 0, $end) : $where;
    }

    // ── renderDetail ────────────────────────────────────────────────────────

    public function testDetailRendersPropertiesAndOpenDocAction(): void
    {
        $detailRow = $this->journalRow([
            'doc_type'         => 'invni',
            'operation'        => 'purchase.goods',
            'account'          => 9,
            'account_name'     => 'Ostatní služby',
            'fiscal_year'      => 3,
            'fiscal_year_name' => '2026',
            'fiscal_month'     => 15,
            'calendar_year'    => 2026,
            'calendar_month'   => 5,
            'partner'          => 5,
        ]);
        $detail = $this->makeViewer(detailRow: $detailRow)->renderDetail(42);

        $this->assertCount(1, $detail['tabs']);
        $content = $detail['tabs'][0]['content'];
        $this->assertSame('properties', $content['type']);

        $titles = array_column($content['groups'], 'title');
        $this->assertSame(['Zápis', 'Částky', 'Doklad'], $titles);

        $entry = array_column($content['groups'][0]['items'], 'value', 'label');
        // Datum, účet a text nese hlavička — Přehled je neopakuje (#140 D26).
        foreach (['Datum', 'Účet', 'Text'] as $label) {
            $this->assertArrayNotHasKey($label, $entry);
        }
        $this->assertStringStartsWith('518100 — Ostatní služby', (string) $detail['subtitle']);
        $this->assertSame('Nákup zboží', $entry['Operace']);
        $this->assertSame('5/2026', $entry['Fiskální měsíc']);
        $this->assertArrayNotHasKey('Chybový řádek', $entry);

        $amounts = array_column($content['groups'][1]['items'], 'value', 'label');
        $this->assertSame('6 000,00', $amounts['MD']);
        $this->assertSame('0,00', $amounts['DAL']);
        $this->assertArrayNotHasKey('MD CZK', $amounts, 'Domácí doklad nemá cur položky');

        $this->assertSame([[
            'id'       => 'open_doc',
            'label'    => 'Otevřít doklad',
            'kind'     => 'open_viewer',
            'viewerId' => 'docs.core.heads',
            'recordId' => 7,
            'variant'  => 'secondary',
        ]], $detail['actions']);
    }

    public function testDetailMarksErrorLineAndForeignAmounts(): void
    {
        $detailRow = $this->journalRow([
            'is_error'     => 1,
            'currency'     => 'eur',
            'money_dr_cur' => '100.00',
        ]);
        $detail = $this->makeViewer(detailRow: $detailRow)->renderDetail(42);
        $content = $detail['tabs'][0]['content'];

        $entry = array_column($content['groups'][0]['items'], 'value', 'label');
        $this->assertSame('⚠ Ano', $entry['Chybový řádek']);

        $amounts = array_column($content['groups'][1]['items'], 'value', 'label');
        $this->assertSame('100,00', $amounts['MD EUR']);
        $this->assertSame('0,00', $amounts['DAL EUR']);
    }

    // ── getFilters / read-only ──────────────────────────────────────────────

    public function testGetFiltersOfferPeriodWithCurrentYearDefault(): void
    {
        $viewer = $this->makeViewer();
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $viewer->setFiscalPeriodProvider(new FakeFiscalPeriodProvider(
            [['id' => 4, 'name' => '2027'], ['id' => 3, 'name' => '2026']],
            [$today => ['id' => 3, 'name' => '2026']],
        ));
        $filters = $viewer->getFilters();

        $this->assertSame(
            ['fiscal_year', 'account', 'partner', 'payment_reference', 'only_errors'],
            array_column($filters, 'id'),
            'období nahradilo rok a měsíc',
        );
        $this->assertSame(['period', 'text', 'text', 'text', 'checkbox'], array_column($filters, 'type'));
        $this->assertSame(
            ['bar', 'bar', 'bar', 'more', 'more'],
            array_map(ViewerFilter::placementOf(...), $filters),
        );

        $period = $filters[0];
        $this->assertSame('Období', $period['label']);
        $this->assertSame(
            [['id' => 4, 'name' => '2027', 'months' => 12], ['id' => 3, 'name' => '2026', 'months' => 12]],
            $period['fiscalYears'],
            'nejnovější první',
        );
        $this->assertSame(['month', 'quarter', 'year'], $period['granularities']);
        $this->assertSame('3', $period['default'], 'deník se otevře s aktuálním rokem');
        $this->assertSame([], $this->queries, 'nabídka období jde z provideru, ne dotazem vieweru');
    }

    public function testViewerIsReadOnly(): void
    {
        $viewer = $this->makeViewer();
        $this->assertSame([], $viewer->getToolbarActions(null), 'Žádné Add v seznamu');
        $this->assertSame([], $viewer->getToolbarActions(['id' => 1]), 'Žádné Open na řádku');
        $this->assertSame([], $viewer->getViewGroups(), 'Bez docState tabů');
    }

    // ── Dimenze deníku (assets D47) ─────────────────────────────────────────

    private function withAssetDimension(): void
    {
        $this->dimensions = ['asset' => [
            'id' => 'asset', 'rowColumn' => 'asset', 'headColumn' => null, 'journalColumn' => 'asset',
            'table' => 'economy_assets_assets', 'name' => 'Majetek', 'displayPattern' => '{asset_number} — {name}',
        ]];
    }

    public function testDimensionAddsGridColumnJoinAndLabel(): void
    {
        $this->withAssetDimension();
        $viewer = $this->makeViewer();

        $this->assertContains('dim_asset', array_column($viewer->getGridColumns(), 'id'));

        $viewer->selectRows(null, [], 0);
        $sql = $this->queries[0]['sql'];
        $this->assertStringContainsString('LEFT JOIN `economy_assets_assets` d_asset ON d_asset.`id` = j.`asset`', $sql);
        $this->assertStringContainsString('d_asset.`asset_number` AS `d_asset__asset_number`', $sql);

        $row = $viewer->renderGridRow([
            'id' => 1, 'd_asset__asset_number' => 'MA0007', 'd_asset__name' => 'Soustruh',
        ]);
        $this->assertSame('MA0007 — Soustruh', $row['cells']['dim_asset']);

        $empty = $viewer->renderGridRow(['id' => 2, 'd_asset__asset_number' => null, 'd_asset__name' => null]);
        $this->assertSame('', $empty['cells']['dim_asset']);
    }

    public function testDimensionFilterSearchesLabelColumns(): void
    {
        $this->withAssetDimension();
        $viewer = $this->makeViewer();

        $filters = array_column($viewer->getFilters(), null, 'id');
        $this->assertSame('hidden', $filters['dim_asset']['placement'], 'majetek jen z prokliku (#213 U14)');
        $this->assertSame('Majetek', $filters['dim_asset']['label']);

        $viewer->selectRows(null, [['id' => 'dim_asset', 'value' => 'soustruh']], 0);
        $query = $this->queries[array_key_last($this->queries)];
        $this->assertStringContainsString('d_asset.`asset_number` LIKE', $query['sql']);
        $this->assertStringContainsString('d_asset.`name` LIKE', $query['sql']);
        $this->assertSame(['soustruh', 'soustruh'], $query['params']);

        // Součty jedou nad stejnými JOINy, jinak by filtr dimenze spadl.
        $viewer->renderGridFooter(null, [['id' => 'dim_asset', 'value' => 'soustruh']]);
        $footer = $this->queries[array_key_last($this->queries)];
        $this->assertStringContainsString('LEFT JOIN `economy_assets_assets` d_asset', $footer['sql']);
    }

    public function testDimensionFilterWithHashMatchesExactRecord(): void
    {
        // Odkaz z karty majetku: `#68` = přesně tato karta, ne textové
        // hledání (MA0006 by chytlo i MA00061).
        $this->withAssetDimension();
        $viewer = $this->makeViewer();

        $viewer->selectRows(null, [['id' => 'dim_asset', 'value' => ' #68 ']], 0);
        $query = $this->queries[array_key_last($this->queries)];
        $this->assertStringContainsString('j.`asset` = %i', $query['sql']);
        $this->assertStringNotContainsString('d_asset.`name` LIKE', $query['sql']);
        $this->assertSame([68], $query['params']);

        // `#` s textem zůstává textovým hledáním.
        $viewer->selectRows(null, [['id' => 'dim_asset', 'value' => '#68a']], 0);
        $this->assertSame(['#68a', '#68a'], $this->queries[array_key_last($this->queries)]['params']);
    }

    /** Středisko se hledá textem pod „+ Filtr“, ostatní dimenze jsou skryté. */
    public function testCostCenterIsTheOnlySearchableDimension(): void
    {
        $this->dimensions = [
            'costCenter' => [
                'id' => 'costCenter', 'rowColumn' => 'cost_center', 'headColumn' => 'cost_center', 'journalColumn' => 'cost_center',
                'table' => 'economy_codebooks_cost_centers', 'name' => 'Středisko', 'displayPattern' => '{code} — {name}',
            ],
            'workOrder' => [
                'id' => 'workOrder', 'rowColumn' => 'work_order', 'headColumn' => 'work_order', 'journalColumn' => 'work_order',
                'table' => 'economy_work_orders_work_orders', 'name' => 'Zakázka', 'displayPattern' => '{number}',
            ],
        ];
        $filters = array_column($this->makeViewer()->getFilters(), null, 'id');

        $this->assertSame('more', ViewerFilter::placementOf($filters['dim_costCenter']));
        $this->assertSame('hidden', ViewerFilter::placementOf($filters['dim_workOrder']));
        $this->assertSame(
            3,
            count(array_filter($filters, static fn (array $f): bool => ViewerFilter::placementOf($f) === 'bar')),
            'dimenze tlačítko v liště nepřidávají',
        );
    }

    /** Skrytý filtr z prokliku (`#id`) dostane v liště název záznamu, text zůstává syrový. */
    public function testDimensionFilterFromLinkIsLabelledWithRecordName(): void
    {
        $this->withAssetDimension();
        $viewer = $this->makeViewer([], ['asset_number' => 'MA0007', 'name' => 'Soustruh']);

        $labels = $viewer->filterValueLabels(['dim_asset' => '#68', 'partner' => 'Tech']);

        $this->assertSame(['dim_asset' => 'MA0007 — Soustruh'], $labels);
        ['sql' => $sql, 'params' => $params] = $this->queries[0];
        $this->assertSame('SELECT `asset_number`, `name` FROM `economy_assets_assets` WHERE `id` = %i', $sql);
        $this->assertSame([68], $params);

        $this->queries = [];
        $this->assertSame([], $viewer->filterValueLabels(['dim_asset' => 'soustruh']), 'text popisek nepotřebuje');
        $this->assertSame([], $this->queries);

        $missing = $this->makeViewer();
        $this->assertSame([], $missing->filterValueLabels(['dim_asset' => '#68']), 'smazaný záznam = syrová hodnota');
    }

    public function testWithoutDimensionsViewerIsUnchanged(): void
    {
        $viewer = $this->makeViewer();

        $this->assertNotContains('dim_asset', array_column($viewer->getGridColumns(), 'id'));
        $viewer->selectRows(null, [['id' => 'dim_asset', 'value' => 'x']], 0);
        $this->assertStringNotContainsString('d_asset', $this->queries[array_key_last($this->queries)]['sql']);
    }
}
