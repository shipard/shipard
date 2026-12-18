<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Accounting\AccountingStatusContent;
use Shipard\Core\Accounting\JournalDimensionLabels;
use Shipard\Core\Accounting\JournalDimensionSet;
use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\PeriodSelection;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\UsesFiscalPeriods;
use Shipard\Core\Viewer\ViewerFilter;

/**
 * Generic viewer for all documents in docs_core_heads (Phase 3).
 *
 * Phase 6 will add per-type viewers (issued / received invoices) with a
 * bottom tab bar of number series; this generic viewer remains as the
 * "all documents" cross-type entry point.
 */
class DocsHeadsViewer extends TableViewer
{
    use UsesFiscalPeriods;

    protected ?string $docStatesCfgItem = 'docs.core.docStates';

    /**
     * docStates cfgItem položek (economy_items) — musí ladit
     * s ItemsViewer::$docStatesCfgItem. Pro badge stavu položky u řádků
     * detailu dokladu (itemStateBadge).
     */
    private const ITEMS_DOC_STATES_CFG_ITEM = 'core.system.docStatesArchive';

    private ?PersonSnapshotBuilder $personSnapshotBuilder = null;
    private ?OwnCompanyResolver $ownCompanyResolver = null;

    /**
     * When set, this viewer is scoped to a single doc_type (e.g. 'invni' for
     * received invoices). Drives the implicit doc_type filter in selectRows(),
     * the bottom tab list of number series (getBottomTabs), and the default
     * doc_type for newly created records (getNewRecordDefaults).
     *
     * Generic viewers (cross-type "all documents") leave this null.
     */
    protected ?string $scopedDocType = null;

    /** Id filtru zdroje dokladu (`docs_core_heads.source_kind`, cfgItem docs.core.sourceKinds). */
    public const FILTER_SOURCE_KIND = 'source_kind';

    /** Id filtru období — fiskální rok a měsíc hlavičky (podle účetního data). */
    public const FILTER_PERIOD = 'fiscal_year';

    /** Id filtru partnera — id osoby na hlavičce dokladu. */
    public const FILTER_PARTNER = 'partner';

    /** Období dokladů jde vybrat po měsících, čtvrtletích a celých rocích. */
    private const PERIOD_GRANULARITIES = ['month', 'quarter', 'year'];

    private const PERSONS_TABLE = 'base_persons_persons';

    /** Plochý katalog popisků prohlížečů dokladů (filtry, texty řádku seznamu). */
    private const LABELS_CFG_ITEM = 'docs.core.viewerLabels';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT h.`id`, h.`doc_type`, h.`doc_number`, h.`doc_text`,'
            . ' h.`docState`, h.`docStateMain`,'
            . ' h.`issue_date`, h.`due_date`,'
            . ' h.`total_amount`, h.`doc_currency`,'
            . ' h.`cash_dir`, h.`payment_method`, h.`corrective`,'
            . ' p.`full_name` AS partner_name, k.`name` AS doc_kind_name'
            . ' FROM `' . $this->table . '` h'
            . ' LEFT JOIN `base_persons_persons` p ON p.`id` = h.`partner`'
            . ' LEFT JOIN `' . DocKinds::TABLE . '` k ON k.`id` = h.`doc_kind`';

        $conditions = [];
        $params = [];

        $viewGroup = 'active';
        $docTypeFilter = $this->scopedDocType;
        $numberSeriesFilter = null;
        $sourceKindFilter = null;
        $period = null;
        $partnerFilter = null;
        foreach ($filters as $filter) {
            $id = $filter['id'] ?? null;
            if ($id === 'viewGroup') {
                $viewGroup = (string) $filter['value'];
            } elseif ($id === '_doc_type') {
                // Explicit override (e.g. a cross-type viewer pinning a type manually).
                $docTypeFilter = (string) $filter['value'];
            } elseif ($id === 'bottomTab') {
                // Bottom tab = number series id (getBottomTabs).
                $numberSeriesFilter = (int) $filter['value'];
            } elseif ($id === self::FILTER_SOURCE_KIND) {
                // Zdroj dokladu (docs.core.sourceKinds) — upozornění „koncepty
                // z periodické fakturace ke kontrole“ otevírá viewer s tímto filtrem.
                $sourceKindFilter = (string) $filter['value'];
            } elseif ($id === self::FILTER_PERIOD) {
                // Neplatná hodnota (cizí rok, nesmyslný interval) = Vše.
                $period = $this->parsePeriod($filter['value'] ?? null, self::PERIOD_GRANULARITIES);
            } elseif ($id === self::FILTER_PARTNER) {
                $partnerFilter = self::recordId($filter['value'] ?? null);
            }
        }

        if ($viewGroup !== 'all') {
            [$vgSql, $vgParams] = $this->buildViewGroupFilter($this->docStatesCfgItem ?? '', $viewGroup);
            if ($vgSql !== '') {
                $conditions[] = 'h.' . $vgSql;
                $params = array_merge($params, $vgParams);
            }
        }

        if ($docTypeFilter !== null && $docTypeFilter !== '') {
            $conditions[] = 'h.`doc_type` = %s';
            $params[] = $docTypeFilter;
        }

        if ($numberSeriesFilter !== null && $numberSeriesFilter > 0) {
            $conditions[] = 'h.`number_series` = %i';
            $params[] = $numberSeriesFilter;
        }

        if ($sourceKindFilter !== null && $sourceKindFilter !== '') {
            $conditions[] = 'h.`source_kind` = %s';
            $params[] = $sourceKindFilter;
        }

        if ($period instanceof PeriodSelection) {
            // Celý rok podle roku hlavičky (i doklady otevíracího a uzávěrkového
            // období), interval podle běžných měsíců.
            [$periodSql, $periodParams] = $period->condition('h.`fiscal_year`', 'h.`fiscal_month`');
            $conditions[] = $periodSql;
            $params = array_merge($params, $periodParams);
        }

        if ($partnerFilter !== null) {
            $conditions[] = 'h.`partner` = %i';
            $params[] = $partnerFilter;
        }

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains([
                'h.`doc_number`', 'h.`doc_text`', 'p.`full_name`',
            ], $search);
            $conditions[] = $searchSql;
            $params = array_merge($params, $searchParams);
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY h.`docStateMain` ASC, h.`doc_number` DESC, h.`id` DESC';

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    /**
     * Filtry dokladů (#213 U13) — platí pro všechny dokladové viewery:
     *
     *  - **Období** (`fiscal_year`, typ `period`): fiskální rok, čtvrtletí
     *    nebo měsíc hlavičky; výchozí Vše;
     *  - **Partner** (`partner`, typ `lookup` nad osobami): hodnota je id
     *    osoby, jméno pro tlačítko dává {@see filterValueLabels()};
     *  - **Zdroj** (`source_kind`, skrytý — jen z prokliku): AI extrakce,
     *    ISDOC, ruční pořízení, periodická fakturace, importy; nabídka
     *    z cfgItem `docs.core.sourceKinds`, bez konfigurace filtr chybí.
     *
     * @return list<array<string, mixed>>
     */
    public function getFilters(): array
    {
        $filters = [
            $this->fiscalPeriodFilter(
                self::FILTER_PERIOD,
                $this->sharedText('period', 'Period'),
                self::PERIOD_GRANULARITIES,
            ),
            [
                'id'        => self::FILTER_PARTNER,
                'label'     => $this->columnLabel('partner', 'Partner'),
                'type'      => 'lookup',
                'keyword'   => 'partner',
                'placement' => ViewerFilter::PLACEMENT_BAR,
                'lookup'    => ['table' => self::PERSONS_TABLE, 'filter' => null],
            ],
        ];

        $kinds = $this->config?->cfgItem('docs.core.sourceKinds');
        if (is_array($kinds) && $kinds !== []) {
            $options = [];
            foreach ($kinds as $key => $entry) {
                if (is_array($entry)) {
                    $options[] = ['value' => (string) $key, 'label' => (string) ($entry['name'] ?? $key)];
                }
            }
            $filters[] = [
                'id'        => self::FILTER_SOURCE_KIND,
                'label'     => $this->labelText(self::LABELS_CFG_ITEM, 'filter.sourceKind', 'Source'),
                'type'      => 'select',
                'placement' => ViewerFilter::PLACEMENT_HIDDEN,
                'options'   => $options,
            ];
        }

        return $filters;
    }

    /**
     * Popisek hodnoty filtru partnera — jméno osoby (hodnota je její id);
     * ostatní filtry nechává na základu.
     */
    public function filterValueLabels(array $active): array
    {
        $labels = parent::filterValueLabels($active);

        $partnerId = self::recordId($active[self::FILTER_PARTNER] ?? null);
        if ($partnerId !== null) {
            $person = $this->db->fetchRow(
                'SELECT `full_name` FROM `' . self::PERSONS_TABLE . '` WHERE `id` = %i',
                $partnerId,
            );
            $name = trim((string) ($person['full_name'] ?? ''));
            if ($name !== '') {
                $labels[self::FILTER_PARTNER] = $name;
            }
        }

        return $labels;
    }

    /** Id záznamu z hodnoty filtru; cokoli jiného než kladné celé číslo = null. */
    private static function recordId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || preg_match('/^[1-9]\d{0,9}$/', trim($value)) !== 1) {
            return null;
        }
        return (int) trim($value);
    }

    /**
     * Bottom tabs = number series of the scoped doc_type. A record created
     * from an active tab gets that series pre-filled (newRecordDefaults).
     *
     * Returns only series in "V pořádku" state (docState = 40):
     *  - Koncept (10) — series not yet in use for filing documents.
     *  - Archivovaná (70) — past series, not shown (its documents are thus
     *    not visible in the default view — a deliberate choice).
     *  - Smazaná (90) — gone.
     *
     * Empty for cross-type viewers ($scopedDocType === null) — the generic
     * DocsHeadsViewer (and any subclass that doesn't pin a type) shows no tabs.
     *
     * Note: wider than DocsHeadsFormBase::resolveNumberSeriesOptions() (which
     * uses docState IN (10, 40, 80)) on purpose — that's "which series may a
     * new document be filed into", a different question than "which series are
     * worth showing as a tab".
     *
     * @return list<array{id: int, label: string, newRecordDefaults: array{number_series: int}}>
     */
    public function getBottomTabs(): array
    {
        if ($this->scopedDocType === null) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT `id`, `name` FROM `docs_core_number_series`'
            . ' WHERE `doc_type` = %s AND `docState` = 40'
            . ' ORDER BY `name` ASC',
            $this->scopedDocType,
        );
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $out[] = [
                'id'                => $id,
                'label'             => (string) $row['name'],
                'newRecordDefaults' => ['number_series' => $id],
            ];
        }
        return $out;
    }

    public function getNewRecordDefaults(): array
    {
        return $this->scopedDocType !== null
            ? ['doc_type' => $this->scopedDocType]
            : [];
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);
        $stateStyle = $this->resolveStateStyle($docState);

        $partnerName = trim((string) ($rowData['partner_name'] ?? ''));
        $docText = trim((string) ($rowData['doc_text'] ?? ''));

        $title = $partnerName !== '' ? $partnerName : ($docText !== '' ? $docText : '—');

        $row = [
            'id'         => (int) $rowData['id'],
            't1'         => $title,
            'i1'         => $rowData['doc_number'] !== '' ? $rowData['doc_number'] : null,
            'stateStyle' => $stateStyle,
        ];

        $t2 = [];
        $docTypeLabel = $this->resolveDocTypeLabel((string) ($rowData['doc_type'] ?? ''));
        if ($docTypeLabel !== '') {
            $t2[] = ['text' => $docTypeLabel, 'class' => 'muted'];
        }
        // Druh dokladu (#197 D7) — štítek jen u dokladu s druhem.
        $kindName = trim((string) ($rowData['doc_kind_name'] ?? ''));
        if ($kindName !== '') {
            $t2[] = ['text' => $kindName, 'badge' => 'neutral'];
        }
        // Opravný daňový doklad (#92 U10) — štítek jen u dokladu s příznakem,
        // ze sloupce v SELECTu (řádek je sdílený všemi typy, bez dalšího dotazu).
        if (!empty($rowData['corrective'])) {
            $t2[] = ['text' => $this->text('badge.corrective', 'Corrective document'), 'badge' => 'neutral'];
        }
        $issueDate = $this->formatDate($rowData['issue_date'] ?? null);
        if ($issueDate !== null) {
            $t2[] = ['text' => $issueDate];
        }
        $dueDate = $this->formatDate($rowData['due_date'] ?? null);
        if ($dueDate !== null) {
            $t2[] = [
                'text'  => $this->labelText(self::LABELS_CFG_ITEM, 'row.dueDate', 'due {date}', ['date' => $dueDate]),
                'class' => 'muted',
            ];
        }
        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }
        $row['t2'] = $t2 !== [] ? $t2 : null;

        $totalAmount = $rowData['total_amount'] ?? null;
        if ($totalAmount !== null && $totalAmount !== '' && (float) $totalAmount !== 0.0) {
            $currency = strtoupper((string) ($rowData['doc_currency'] ?? ''));
            $formatted = number_format((float) $totalAmount, 2, ',', ' ');
            if ($currency !== '') {
                $formatted .= ' ' . $currency;
            }
            $row['i2'] = ['text' => $formatted, 'class' => 'amount'];
        }

        if ($partnerName !== '' && $docText !== '') {
            $row['t3'] = $docText;
        }

        return $row;
    }

    /**
     * Detail dokladu přes builder `TableViewer` (#136 D18): záznam
     * s JOINy (`loadDetailRecord`), hlavička (`detailHeader`: protistrana
     * jako titulek, číslo · text v podtitulku, ikona podle typu; štítek
     * stavu dodá builder — doklad V pořádku ho nemá, D20; štítek Opravný
     * doklad z `detailBadges`, #92), tab Přehled s content typem `document`
     * (strany Dodavatel/Odběratel, meta mřížka, u opravného dokladu skupina
     * Oprava s odkazem na původní doklad, řádky, DPH rekapitulace, součty;
     * původní faktura s opravnými doklady má obsah `composite` s nadpisem
     * a tabulkou Opravné doklady) a tab Zaúčtování (`detailTabs`),
     * a akce (`detailActions`). Přílohy načte builder: skupiny zdrojové
     * pošty dává poskytovatel `DocSourceMailAttachmentGroups`
     * (`attachmentGroups`, #202 U7), vlastní přílohy dokladu služba jádra.
     *
     * Server formátuje hodnoty (datumy `j. n. Y`, částky `1 234,56`);
     * frontend (DocumentDetail.svelte) jen skládá layout.
     */
    protected function loadDetailRecord(int $recordId): ?array
    {
        // corrected_doc_type z LEFT JOIN původního dokladu — null = bez odkazu
        // nebo visící FK; odkaz open_detail se pak neposílá.
        return $this->db->fetchRow(
            'SELECT h.*, p.`full_name` AS partner_name, pb.`full_name` AS partner_balance_name,'
            . ' cd.`code` AS cash_desk_code, cd.`name` AS cash_desk_name,'
            . ' co.`doc_type` AS corrected_doc_type, k.`name` AS doc_kind_name'
            . ' FROM `' . $this->table . '` h'
            . ' LEFT JOIN `base_persons_persons` p ON p.`id` = h.`partner`'
            . ' LEFT JOIN `base_persons_persons` pb ON pb.`id` = h.`partner_balance`'
            . ' LEFT JOIN `economy_codebooks_cash_desks` cd ON cd.`id` = h.`cash_desk`'
            . ' LEFT JOIN `' . $this->table . '` co ON co.`id` = h.`corrected_doc`'
            . ' LEFT JOIN `' . DocKinds::TABLE . '` k ON k.`id` = h.`doc_kind`'
            . ' WHERE h.`id` = %i',
            $recordId,
        );
    }

    /**
     * Štítky za štítkem stavu: druh dokladu (#197 D7, název z číselníku)
     * a „Opravný doklad“ (#92 U10) — typ dokladu dál nese ikona.
     */
    protected function detailBadges(array $record): array
    {
        $badges = [];
        $kindName = trim((string) ($record['doc_kind_name'] ?? ''));
        if ($kindName !== '') {
            $badges[] = ['label' => $kindName, 'style' => 'neutral'];
        }
        if (!empty($record['corrective'])) {
            $badges[] = ['label' => $this->text('badge.corrective', 'Corrective document'), 'style' => 'neutral'];
        }
        return $badges;
    }

    protected function detailTabs(array $record): array
    {
        $recordId = (int) $record['id'];
        [$supplier, $customer] = $this->buildDetailParties($record);

        $document = [
            'type'      => 'document',
            'supplier'  => $supplier,
            'customer'  => $customer,
            'meta'      => $this->buildDetailMeta($record),
            'rows'      => $this->buildDetailRows($record),
            'vat_recap' => $this->buildDetailVatRecap($record),
            'totals'    => $this->buildDetailTotals($record),
        ];
        // Opravný doklad (#92 D2, D3, U10): skupina Oprava mezi údaji dokladu —
        // původní doklad jako odkaz (open_detail), nebo jen jeho číslo.
        $correction = $this->buildDetailCorrection($record);
        if ($correction !== null) {
            $document['correction'] = $correction;
        }

        // Původní faktura (#92 D7): sekce Opravné doklady pod dokladem —
        // generická tabulka s odkazy, obsah je pak composite.
        $correctiveDocs = $this->buildCorrectiveDocsTable($recordId);
        $content = $correctiveDocs === null ? $document : [
            'type'   => 'composite',
            'blocks' => [
                $document,
                ['type' => 'heading', 'text' => $this->text('section.correctiveDocs', 'Corrective documents')],
                $correctiveDocs,
            ],
        ];

        $tabs = [[
            'id'      => 'overview',
            'label'   => $this->defaultOverviewLabel(),
            'content' => $content,
        ]];

        $accountingTab = $this->buildAccountingTab($record);
        if ($accountingTab !== null) {
            $tabs[] = $accountingTab;
        }

        return $tabs;
    }

    /**
     * Akce detailu dokladu — jen ve stavu 40:
     *  - Přeúčtovat — s nainstalovaným economy.accounting (guard přes
     *    extension sloupec, stejně jako buildAccountingTab). Záměrně bez
     *    vazby na accounting_state: přeúčtovat lze i bezchybně zaúčtovaný
     *    doklad (operace je idempotentní, proto i bez confirm). Obsluha:
     *    Viewer.svelte volá POST /_accounting/reaccount a refreshne detail.
     *  - Vystavit opravný doklad (#92 D6, task B U7–U8) — doklad typu
     *    s příznakem `corrective` (i když je sám opravný). Viewer.svelte volá
     *    POST /_docs/corrective, obnoví detail a otevře koncept ve formuláři.
     */
    protected function detailActions(array $record): array
    {
        if ((int) ($record['docState'] ?? 0) !== 40) {
            return [];
        }

        $actions = [];
        if (array_key_exists('accounting_state', $record)) {
            $actions[] = [
                'id'      => 'reaccount',
                'label'   => $this->text('action.reaccount', 'Re-account'),
                'kind'    => 'button',
                'variant' => 'secondary',
            ];
        }
        if (DocTypes::isCorrective($this->config, (string) ($record['doc_type'] ?? ''))) {
            $actions[] = [
                'id'      => 'createCorrectiveDoc',
                'label'   => $this->text('action.createCorrectiveDoc', 'Issue corrective document'),
                'kind'    => 'button',
                'variant' => 'secondary',
            ];
        }
        return $actions;
    }

    // ── Tab Zaúčtování (economy.accounting) ────────────────────────────────

    /**
     * Tab Zaúčtování — stav účtování + řádky účetního deníku. Mezimodulová
     * vazba na economy.accounting řešená jako přílohy z core.attachments
     * (přímý dotaz); guardem je extension sloupec accounting_state, který je
     * v SELECT h.* jen s nainstalovaným modulem — bez něj se na tabulku
     * deníku nesahá. Obecný extension point pro cizí taby detailu zatím
     * neexistuje (dluh, viz tasks/accounting-phase3.md).
     *
     * Tab se zobrazí, když doklad má nenulový stav účtování nebo řádky
     * v deníku; koncept bez deníku tab nemá.
     */
    private function buildAccountingTab(array $record): ?array
    {
        if (!array_key_exists('accounting_state', $record)) {
            return null;
        }

        $state = (int) ($record['accounting_state'] ?? 0);
        $dimensionColumns = '';
        foreach (JournalDimensionSet::fromConfig($this->config) as $dimension) {
            $dimensionColumns .= ', `' . $dimension->journalColumn . '`';
        }
        $journalRows = $this->db->fetchAll(
            'SELECT `account_number`, `text`, `money_dr`, `money_cr`,'
            . ' `money_dr_cur`, `money_cr_cur`, `is_error`, `account_rule`' . $dimensionColumns
            . ' FROM `economy_accounting_journal`'
            . ' WHERE `doc_head` = %i'
            . ' ORDER BY `id` ASC',
            (int) $record['id'],
        );

        if ($state === 0 && $journalRows === []) {
            return null;
        }

        // Štítek stavu + hláška s hlášeními enginu — sdílené s bankovním pohybem (#137 D30).
        $blocks = AccountingStatusContent::blocks($this->config, $state, $record['accounting_messages'] ?? null);
        if ($journalRows !== []) {
            $blocks[] = $this->accountingJournalTable($record, $journalRows);
        }

        return [
            'id'      => 'accounting',
            'label'   => $this->detailTabLabel(
                'economy.accounting.viewerDetailLabels',
                'accounting',
                'Accounting',
            ),
            'content' => ['type' => 'composite', 'blocks' => $blocks],
        ];
    }

    /**
     * Tabulka řádků deníku se součtovým Σ řádkem na konci. Nulová strana
     * zápisu se nechává prázdná (frontend vykreslí —). U cizoměnového
     * dokladu přibydou sloupce v měně dokladu s kódem měny v labelu.
     * Chybové řádky mají `_class: error`, Σ řádek `_class: total`.
     */
    private function accountingJournalTable(array $record, array $journalRows): array
    {
        $foreign = $this->isForeignCurrency($record);
        $curCode = strtoupper((string) ($record['doc_currency'] ?? ''));

        $mdLabel = $this->text('column.moneyDr', 'Debit');
        $dalLabel = $this->text('column.moneyCr', 'Credit');
        $columns = [
            ['id' => 'account', 'label' => $this->columnLabel('account', 'Account', 'economy_accounting_journal')],
            ['id' => 'text',    'label' => $this->columnLabel('text', 'Text', 'economy_accounting_journal')],
        ];
        // Dimenze deníku (majetek, …) — sloupec jen když ji některý řádek nese.
        $dimensionLabels = JournalDimensionLabels::forRows(
            JournalDimensionSet::fromConfig($this->config),
            $this->db,
            $journalRows,
        );
        foreach ($dimensionLabels as $dimensionId => $info) {
            $columns[] = ['id' => 'dim_' . $dimensionId, 'label' => $info['name']];
        }
        // Pravidlo účtování, které určilo účet (#197 U15) — sloupec jen když
        // ho některý řádek nese; věta z RuleDescription (jádro).
        $ruleSentences = RuleDescription::fromConfig($this->config, $this->language ?? 'en')->describeIds(
            array_column($journalRows, 'account_rule'),
            $this->db->getDibiConnection(),
        );
        if ($ruleSentences !== []) {
            $columns[] = [
                'id'    => 'rule',
                'label' => $this->columnLabel('account_rule', 'Accounting rule', 'economy_accounting_journal'),
            ];
        }
        $columns[] = ['id' => 'md',  'label' => $mdLabel,  'align' => 'right'];
        $columns[] = ['id' => 'dal', 'label' => $dalLabel, 'align' => 'right'];
        if ($foreign) {
            $columns[] = ['id' => 'md_cur',  'label' => $mdLabel . ' ' . $curCode,  'align' => 'right'];
            $columns[] = ['id' => 'dal_cur', 'label' => $dalLabel . ' ' . $curCode, 'align' => 'right'];
        }

        $rows = [];
        $sum = ['md' => 0.0, 'dal' => 0.0, 'md_cur' => 0.0, 'dal_cur' => 0.0];
        foreach ($journalRows as $jr) {
            $row = [
                'account' => (string) ($jr['account_number'] ?? ''),
                'text'    => (string) ($jr['text'] ?? ''),
                'md'      => $this->formatNonZeroMoney($jr['money_dr'] ?? null),
                'dal'     => $this->formatNonZeroMoney($jr['money_cr'] ?? null),
            ];
            foreach ($dimensionLabels as $dimensionId => $info) {
                $row['dim_' . $dimensionId] = $info['labels'][(int) ($jr[$info['column']] ?? 0)] ?? '';
            }
            if ($ruleSentences !== []) {
                $row['rule'] = $ruleSentences[(int) ($jr['account_rule'] ?? 0)] ?? '';
            }
            if ($foreign) {
                $row['md_cur']  = $this->formatNonZeroMoney($jr['money_dr_cur'] ?? null);
                $row['dal_cur'] = $this->formatNonZeroMoney($jr['money_cr_cur'] ?? null);
            }
            if ((int) ($jr['is_error'] ?? 0) === 1) {
                $row['_class'] = 'error';
            }
            $sum['md']      += (float) ($jr['money_dr'] ?? 0);
            $sum['dal']     += (float) ($jr['money_cr'] ?? 0);
            $sum['md_cur']  += (float) ($jr['money_dr_cur'] ?? 0);
            $sum['dal_cur'] += (float) ($jr['money_cr_cur'] ?? 0);
            $rows[] = $row;
        }

        $total = [
            'account' => 'Σ',
            'text'    => '',
            'md'      => $this->formatMoney($sum['md']),
            'dal'     => $this->formatMoney($sum['dal']),
            '_class'  => 'total',
        ];
        if ($foreign) {
            $total['md_cur']  = $this->formatMoney($sum['md_cur']);
            $total['dal_cur'] = $this->formatMoney($sum['dal_cur']);
        }
        $rows[] = $total;

        return ['type' => 'table', 'columns' => $columns, 'rows' => $rows];
    }

    /** Částka pro stranu zápisu — nula se nechává prázdná. */
    private function formatNonZeroMoney(mixed $amount): ?string
    {
        if ($amount === null || $amount === '' || (float) $amount === 0.0) {
            return null;
        }
        return $this->formatMoney($amount);
    }

    /**
     * Hlavička detailu (#135 D13–D14): titulek protistrana (jde i do horní
     * lišty na mobilu), číslo · text dokladu v podtitulku; doklad bez
     * partnera — i s visící FK, kdy `partner_name` z LEFT JOIN je null —
     * má titulkem číslo. Typ nese ikona podle doc_type, štítek stavu
     * přidává builder podle sady stavů (`detailBadge`, #136 D20).
     */
    protected function detailHeader(array $record): DetailHeader
    {
        $docText = trim((string) ($record['doc_text'] ?? ''));
        $docNumber = trim((string) ($record['doc_number'] ?? ''));
        // partner_name z LEFT JOIN v loadDetailRecord — null = doklad bez
        // partnera nebo visící FK (stejná konvence jako attachPartnerPersonId).
        $partnerName = trim((string) ($record['partner_name'] ?? ''));

        if ($partnerName !== '') {
            $title = $partnerName;
            $subtitleParts = array_filter([$docNumber, $docText], static fn (string $s): bool => $s !== '');
            $subtitle = $subtitleParts !== [] ? implode(' · ', $subtitleParts) : null;
        } else {
            $title = $docNumber !== '' ? $docNumber : '—';
            $subtitle = $docText !== '' ? $docText : null;
        }

        return new DetailHeader($title, $subtitle, $this->detailIconForDocType((string) ($record['doc_type'] ?? '')));
    }

    /** Ikona detailu podle typu dokladu — stejné klíče jako viewers[].icon v module.jsonc. */
    private function detailIconForDocType(string $docType): string
    {
        return match ($docType) {
            'invni'   => 'invoice-in',
            'invno'   => 'invoice',
            'invpo'   => 'invoice-proforma',
            'invpi'   => 'invoice-proforma-in',
            'cash'    => 'wallet',
            'cashreg' => 'cash-register',
            default   => 'document',
        };
    }

    /**
     * Strany dokladu. Uložené snapshoty (zmrazené při Potvrzení) mají
     * přednost; u Konceptu se strany skládají živě přes PersonSnapshotBuilder
     * + OwnCompanyResolver. Chybějící vlastní firma → strana je null, detail
     * nesmí spadnout na nenakonfigurovaném DS.
     *
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>}  [supplier, customer]
     */
    private function buildDetailParties(array $record): array
    {
        $supplier = $this->decodeSnapshot($record['supplier_snapshot'] ?? null);
        $customer = $this->decodeSnapshot($record['customer_snapshot'] ?? null);
        if ($supplier !== null && $customer !== null) {
            return $this->attachPartnerPersonId($record, $supplier, $customer);
        }

        // Stejné mapování jako DocDocument::buildSnapshots(): 1 = my jsme
        // dodavatel, 2 = my odběratel, null = typ bez stran (cmnbkp) — živé
        // strany se nestaví, stejně jako se pro něj nestaví snapshoty.
        $tradeDir = DocDocument::resolveTradeDir($record, $this->config);
        if ($tradeDir === null) {
            return $this->attachPartnerPersonId($record, $supplier, $customer);
        }

        $partner = null;
        $partnerId = (int) ($record['partner'] ?? 0);
        if ($partnerId > 0) {
            // Stejné pravidlo jako snapshot při potvrzení: bez vybrané
            // adresy sídlo partnera, bez sídla jeho první adresa.
            $snap = $this->personSnapshotBuilder()->buildPartner(
                $partnerId,
                $record['partner_address'] ?? null,
            );
            $partner = $snap !== [] ? $snap : null;
        }

        $own = null;
        $ownPersonId = $this->ownCompanyResolver()->getOwnPersonId();
        if ($ownPersonId !== null) {
            $hqAddress = $this->ownCompanyResolver()->getOwnHeadquartersAddress();
            $snap = $this->personSnapshotBuilder()->build(
                $ownPersonId,
                $hqAddress !== null ? (int) $hqAddress['id'] : null,
                $record['bank_account'] ?? null,
                $record['vat_registration'] ?? null,
            );
            $own = $snap !== [] ? $snap : null;
        }

        $liveSupplier = $tradeDir === 1 ? $own : $partner;
        $liveCustomer = $tradeDir === 1 ? $partner : $own;

        return $this->attachPartnerPersonId(
            $record,
            $supplier ?? $liveSupplier,
            $customer ?? $liveCustomer,
        );
    }

    /**
     * Dekorace partnerské strany detailu odkazem na živý záznam osoby
     * (klíč person_id) — frontend z něj dělá klikatelné jméno, které otevře
     * formulář osoby. Jen partner; vlastní firma person_id nedostane,
     * a zůstává tak neklikatelná. Perzistovaný tvar snapshotu se nemění —
     * dekoruje se až výstup pro renderDetail. Odkaz vede na aktuální záznam
     * osoby, který se u potvrzených dokladů může od zmrazeného snapshotu
     * lišit (záměrné rozhodnutí).
     *
     * @return array{0: ?array<string, mixed>, 1: ?array<string, mixed>}  [supplier, customer]
     */
    private function attachPartnerPersonId(array $record, ?array $supplier, ?array $customer): array
    {
        $partnerId = (int) ($record['partner'] ?? 0);
        // partner_name z LEFT JOIN v renderDetail — null znamená visící FK,
        // mrtvý odkaz se neposílá.
        if ($partnerId <= 0 || ($record['partner_name'] ?? null) === null) {
            return [$supplier, $customer];
        }

        if (DocDocument::resolveTradeDir($record, $this->config) === 1) {
            if ($customer !== null) {
                $customer['person_id'] = $partnerId;
            }
        } elseif ($supplier !== null) {
            $supplier['person_id'] = $partnerId;
        }

        return [$supplier, $customer];
    }

    /** @return array<string, mixed>|null */
    private function decodeSnapshot(mixed $raw): ?array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) && $decoded !== [] ? $decoded : null;
    }

    /** Viewer dokladu podle typu pro odkaz open_detail (jako InvoiceDocViewers periodické fakturace). */
    private const DOC_TYPE_VIEWERS = [
        'invno' => 'docs.invoicesOut.heads',
        'invpo' => 'docs.proformasOut.heads',
        'invni' => 'docs.invoicesIn.heads',
        'invpi' => 'docs.proformasIn.heads',
    ];

    private const DOCUMENTS_VIEWER = 'docs.core.heads';

    /** Text z katalogu `docs.core.viewerLabels` (anglický fallback bez konfigurace). */
    private function text(string $key, string $fallback, array $params = []): string
    {
        return $this->labelText('docs.core.viewerLabels', $key, $fallback, $params);
    }

    /** @return array{kind: string, target: array{viewerId: string, recordId: int}} */
    private function openDetailAction(string $docType, int $docId): array
    {
        return [
            'kind'   => 'open_detail',
            'target' => [
                'viewerId' => self::DOC_TYPE_VIEWERS[$docType] ?? self::DOCUMENTS_VIEWER,
                'recordId' => $docId,
            ],
        ];
    }

    /**
     * Skupina Oprava v obsahu `document` opravného dokladu (#92 U10):
     * původní doklad jako odkaz open_detail (jen když existuje — LEFT JOIN
     * v loadDetailRecord), bez odkazu jen číslo; datum plnění původního
     * dokladu; důvod opravy. Null u běžného dokladu.
     *
     * @param array<string, mixed> $record
     * @return array{title: string, items: list<array<string, mixed>>}|null
     */
    private function buildDetailCorrection(array $record): ?array
    {
        if (empty($record['corrective'])) {
            return null;
        }
        $items = [];
        $number = $this->nullableString($record['corrected_doc_number'] ?? null);
        $correctedId = (int) ($record['corrected_doc'] ?? 0);
        $correctedType = $this->nullableString($record['corrected_doc_type'] ?? null);
        if ($correctedId > 0 && $correctedType !== null) {
            $items[] = [
                'label'  => $this->text('field.correctedDoc', 'Original document'),
                'value'  => $number ?? ('#' . $correctedId),
                'action' => $this->openDetailAction($correctedType, $correctedId),
            ];
        } elseif ($number !== null) {
            $items[] = ['label' => $this->text('field.correctedDocNumber', 'Original document number'), 'value' => $number];
        }
        $items[] = [
            'label' => $this->text('field.correctedDocDate', 'Original tax point date'),
            'value' => $this->formatDate($record['corrected_doc_date'] ?? null),
        ];
        $items[] = [
            'label' => $this->text('field.correctionReason', 'Correction reason'),
            'value' => $this->nullableString($record['correction_reason'] ?? null),
        ];
        return ['title' => $this->text('group.correction', 'Correction'), 'items' => $items];
    }

    /**
     * Tabulka opravných dokladů původní faktury (#92 D7, U10): číslo, datum
     * vystavení, částka, stav; řádek otevírá náhled (open_detail). Koncepty
     * se ukazují, stornované a smazané ne. Null bez opravných dokladů —
     * sekce se nekreslí.
     *
     * @return array<string, mixed>|null blok `table`
     */
    private function buildCorrectiveDocsTable(int $recordId): ?array
    {
        $rows = $this->db->fetchAll(
            'SELECT `id`, `doc_type`, `doc_number`, `issue_date`, `total_amount`, `doc_currency`, `docState`'
            . ' FROM `' . $this->table . '`'
            . ' WHERE `corrected_doc` = %i AND `docState` NOT IN %in'
            . ' ORDER BY `issue_date` ASC, `id` ASC',
            $recordId,
            $this->hiddenCorrectiveStates(),
        );
        if ($rows === []) {
            return null;
        }
        $cfg = DocStateConfig::fromCfgItem($this->config?->cfgItem($this->docStatesCfgItem ?? ''));
        $out = [];
        foreach ($rows as $row) {
            $amount = $this->formatMoney($row['total_amount'] ?? null);
            $currency = strtoupper((string) ($row['doc_currency'] ?? ''));
            $out[] = [
                'number'     => $this->nullableString($row['doc_number'] ?? null) ?? ('#' . (int) $row['id']),
                'issue_date' => $this->formatDate($row['issue_date'] ?? null) ?? '',
                'amount'     => $amount === null ? '' : trim($amount . ' ' . $currency),
                'state'      => (string) ($cfg->getState((int) ($row['docState'] ?? 0))['stateName'] ?? ''),
                '_action'    => $this->openDetailAction((string) ($row['doc_type'] ?? ''), (int) $row['id']),
            ];
        }
        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'number', 'label' => $this->text('column.number', 'Number'), 'link' => true],
                ['id' => 'issue_date', 'label' => $this->text('column.issueDate', 'Issued')],
                ['id' => 'amount', 'label' => $this->text('column.amount', 'Amount'), 'align' => 'right'],
                ['id' => 'state', 'label' => $this->text('column.state', 'State')],
            ],
            'rows' => $out,
        ];
    }

    /**
     * Stavy, ve kterých se opravný doklad v sekci původní faktury neukazuje:
     * storno a koš podle `stateStyle` sady stavů; bez konfigurace 30 a 90.
     *
     * @return list<int>
     */
    private function hiddenCorrectiveStates(): array
    {
        $states = $this->config?->cfgItem($this->docStatesCfgItem ?? '');
        if (!is_array($states)) {
            return [30, 90];
        }
        $hidden = [];
        foreach ($states as $value => $state) {
            if (is_array($state) && in_array($state['stateStyle'] ?? '', ['cancelled', 'trash'], true)) {
                $hidden[] = (int) $value;
            }
        }
        return $hidden !== [] ? $hidden : [30, 90];
    }

    /** @return array<string, ?string> */
    private function buildDetailMeta(array $record): array
    {
        $currency = strtoupper((string) ($record['doc_currency'] ?? ''));
        $rate = $record['exchange_rate'] ?? null;
        $hasRate = $this->isForeignCurrency($record) && $rate !== null && (float) $rate > 0;

        return [
            'issue_date'      => $this->formatDate($record['issue_date'] ?? null),
            'due_date'        => $this->formatDate($record['due_date'] ?? null),
            'accounting_date' => $this->formatDate($record['accounting_date'] ?? null),
            'vat_duzp'        => $this->formatDate($record['vat_duzp'] ?? null),
            'vat_rates'       => $this->vatRatesNote($record),
            'currency'        => $currency !== '' ? $currency : null,
            'exchange_rate'   => $hasRate ? number_format((float) $rate, 3, ',', ' ') : null,
            'payment_method'  => $this->resolvePaymentMethodLabel($record['payment_method'] ?? null),
            'cash_desk'       => $this->formatCashDesk($record),
            // Plátce (osoba pro saldokonto, #72) jen když se liší od partnera.
            'payer'           => $this->formatPayer($record),
            'payment_reference' => $this->nullableString($record['payment_reference'] ?? null),
            'specific_symbol' => $this->nullableString($record['specific_symbol'] ?? null),
            'constant_symbol' => $this->nullableString($record['constant_symbol'] ?? null),
        ];
    }

    /**
     * Stopa odchylky od běžné sazby DPH (#159 U10): jen když doklad sazby
     * neurčuje automaticky — „k 31.12.2012 — vlastní datum dokladu“ (zdroj 1;
     * bez vyplněného data platí automatika a text to říká), „vlastní datum
     * na řádcích“ (zdroj 2, data jsou u řádků). Automatika stopu nemá.
     */
    private function vatRatesNote(array $record): ?string
    {
        $source = VatRateDates::source($record, $this->config);
        if ($source === VatRateDates::SOURCE_ROWS) {
            return $this->text('vatRates.rows', 'dates on rows');
        }
        if ($source !== VatRateDates::SOURCE_DOCUMENT) {
            return null;
        }
        $date = $this->formatDate($record[VatRateDates::COLUMN] ?? null);
        return $date !== null && $date !== ''
            ? $this->text('vatRates.document', 'as of {date} — document date', ['date' => $date])
            : $this->text('vatRates.documentUnset', 'document date not filled in');
    }

    /**
     * Datum sazby u řádku dokladu nebo rekapitulace v detailu (#159 U10) —
     * hotový text „k 20.11.2012“, jen při zdroji „vlastní datum na řádcích“
     * a u řádku s vlastním datem.
     */
    private function rowRateNote(bool $rowDates, mixed $date): ?string
    {
        if (!$rowDates) {
            return null;
        }
        $text = $this->formatDate($date);
        return $text !== null && $text !== ''
            ? $this->text('vatRates.rowDate', 'as of {date}', ['date' => $text])
            : null;
    }

    /** Jméno plátce (LEFT JOIN v renderDetail), jen liší-li se od partnera hlavičky. */
    private function formatPayer(array $record): ?string
    {
        $payerId = (int) ($record['partner_balance'] ?? 0);
        if ($payerId <= 0 || $payerId === (int) ($record['partner'] ?? 0)) {
            return null;
        }
        $name = trim((string) ($record['partner_balance_name'] ?? ''));
        return $name !== '' ? $name : null;
    }

    /** „kód — název" pokladny dokladu (LEFT JOIN v renderDetail); null bez pokladny. */
    private function formatCashDesk(array $record): ?string
    {
        if (empty($record['cash_desk'])) {
            return null;
        }
        $code = trim((string) ($record['cash_desk_code'] ?? ''));
        $name = trim((string) ($record['cash_desk_name'] ?? ''));
        if ($code === '' && $name === '') {
            return null;
        }
        return $code !== '' && $name !== '' ? "{$code} — {$name}" : ($code !== '' ? $code : $name);
    }

    /** @return list<array<string, mixed>> */
    private function buildDetailRows(array $record): array
    {
        $recordId = (int) $record['id'];
        $rowDates = VatRateDates::source($record, $this->config) === VatRateDates::SOURCE_ROWS;
        $rows = $this->db->fetchAll(
            'SELECT r.`row_kind`, r.`order_pos`, r.`description`, r.`quantity`,'
            . ' r.`unit_price`, r.`total_price`, r.`vat_pct`, r.`vat_rate_date`,'
            . ' u.`shortcut` AS unit_shortcut,'
            . ' it.`id` AS item_id, it.`docState` AS item_doc_state'
            . ' FROM `docs_core_rows` r'
            . ' LEFT JOIN `core_units` u ON u.`id` = r.`unit`'
            . ' LEFT JOIN `economy_items` it ON it.`id` = r.`item`'
            . ' WHERE r.`doc_head` = %i'
            . ' ORDER BY r.`order_pos` ASC, r.`id` ASC',
            $recordId,
        );

        $out = [];
        foreach ($rows as $row) {
            $itemId = isset($row['item_id']) ? (int) $row['item_id'] : null;
            $entry = [
                'order_pos'   => (int) ($row['order_pos'] ?? 0),
                'kind'        => (int) ($row['row_kind'] ?? 1),
                'description' => (string) ($row['description'] ?? ''),
                'quantity'    => $this->formatTrimmedNumber($row['quantity'] ?? null, 4),
                'unit'        => $this->nullableString($row['unit_shortcut'] ?? null),
                'unit_price'  => $this->formatMoney($row['unit_price'] ?? null),
                'vat_pct'     => $this->formatTrimmedNumber($row['vat_pct'] ?? null, 2),
                'total_price' => $this->formatMoney($row['total_price'] ?? null),
            ];
            // Datum sazby řádku (#159 U10) — hotový text za sazbou.
            $rateNote = $this->rowRateNote($rowDates, $row['vat_rate_date'] ?? null);
            if ($rateNote !== null) {
                $entry['vat_rate_note'] = $rateNote;
            }
            // Vazba na Položky přes FK docs_core_rows.item — řádek bez FK
            // (typicky import z pošty s pouhým popisem) odkaz nemá.
            if ($itemId !== null) {
                $entry['item_id'] = $itemId;
                $badge = $this->itemStateBadge((int) ($row['item_doc_state'] ?? 0));
                if ($badge !== null) {
                    $entry['item_state'] = $badge;
                }
            }
            $out[] = $entry;
        }
        return $out;
    }

    /** @return list<array<string, ?string>> */
    private function buildDetailVatRecap(array $record): array
    {
        $recordId = (int) $record['id'];
        $rowDates = VatRateDates::source($record, $this->config) === VatRateDates::SOURCE_ROWS;
        $rows = $this->db->fetchAll(
            'SELECT `vat_pct`, `vat_rate_date`, `reverse_charge_code`, `base`, `tax`, `total`'
            . ' FROM `docs_core_vat_recap`'
            . ' WHERE `doc_head` = %i'
            . ' ORDER BY `order_pos` ASC, `id` ASC',
            $recordId,
        );

        $out = [];
        foreach ($rows as $row) {
            // Předmět plnění tuzemského přenesení (#89 D14) — hotový text;
            // dvě skupiny se stejnou sazbou se v detailu liší jen jím.
            $subject = ReverseChargeSubjects::value($row['reverse_charge_code'] ?? null);
            $out[] = [
                'vat_pct' => $this->formatTrimmedNumber($row['vat_pct'] ?? null, 2),
                // Datum sazby skupiny (#159 U5, U10) — dvě skupiny téhož
                // kódu se v detailu liší jím.
                'rate_note' => $this->rowRateNote($rowDates, $row['vat_rate_date'] ?? null),
                'subject' => $subject !== null
                    ? $this->text('recap.reverseChargeSubject', 'subject {code}', ['code' => $subject])
                    : null,
                'base'    => $this->formatMoney($row['base'] ?? null),
                'tax'     => $this->formatMoney($row['tax'] ?? null),
                'total'   => $this->formatMoney($row['total'] ?? null),
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function buildDetailTotals(array $record): array
    {
        $rounding = (float) ($record['total_rounding'] ?? 0);

        $totals = [
            'currency' => strtoupper((string) ($record['doc_currency'] ?? '')),
            'base'     => $this->formatMoney($record['total_base'] ?? 0),
            'vat'      => $this->formatMoney($record['total_vat'] ?? 0),
            'amount'   => $this->formatMoney($record['total_amount'] ?? 0),
            'rounding' => $rounding !== 0.0 ? $this->formatMoney($rounding) : null,
            'dom'      => null,
        ];

        if ($this->isForeignCurrency($record)) {
            $totals['dom'] = [
                'currency' => strtoupper((string) ($record['home_currency'] ?? '')),
                'base'     => $this->formatMoney($record['total_base_dom'] ?? 0),
                'vat'      => $this->formatMoney($record['total_vat_dom'] ?? 0),
                'amount'   => $this->formatMoney($record['total_amount_dom'] ?? 0),
            ];
        }

        return $totals;
    }

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }

    /**
     * Badge stavu položky pro řádek detailu — jen archiv a koš, aby šlo
     * hned vidět, že odkazovaná položka už není aktivní. Aktivní stavy
     * badge nedostávají (zbytečný šum). Label je stateName z cfgItem,
     * lokalizovaný přes compiled config daného jazyka.
     *
     * @return array{label: string, style: string}|null
     */
    private function itemStateBadge(int $docState): ?array
    {
        if ($this->config === null) {
            return null;
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem(self::ITEMS_DOC_STATES_CFG_ITEM));
        $state = $cfg->getState($docState);
        $style = (string) ($state['stateStyle'] ?? '');
        if ($style !== 'archive' && $style !== 'trash') {
            return null;
        }
        $label = (string) ($state['stateName'] ?? '');
        if ($label === '') {
            return null;
        }
        return ['label' => $label, 'style' => $style];
    }

    private function resolveDocTypeLabel(string $key): string
    {
        if ($key === '' || $this->config === null) {
            return '';
        }
        $cfg = $this->config->cfgItem('docs.core.docTypes');
        if (!is_array($cfg) || !isset($cfg[$key]['name'])) {
            return $key;
        }
        return (string) $cfg[$key]['name'];
    }

    protected function resolvePaymentMethodLabel(mixed $value): ?string
    {
        if ($value === null || $value === '' || $this->config === null) {
            return null;
        }
        $cfg = $this->config->cfgItem('docs.core.paymentMethods');
        $key = (string) (int) $value;
        if (!is_array($cfg) || !isset($cfg[$key]['name'])) {
            return null;
        }
        return (string) $cfg[$key]['name'];
    }

    private function isForeignCurrency(array $record): bool
    {
        $doc = strtolower((string) ($record['doc_currency'] ?? ''));
        $home = strtolower((string) ($record['home_currency'] ?? ''));
        return $doc !== '' && $home !== '' && $doc !== $home;
    }

    private function formatMoney(mixed $amount): ?string
    {
        if ($amount === null || $amount === '') {
            return null;
        }
        return number_format((float) $amount, 2, ',', ' ');
    }

    /**
     * Číslo s ořezanými koncovými nulami v desetinné části
     * (množství "10,0000" → "10", sazba "21,00" → "21").
     */
    private function formatTrimmedNumber(mixed $value, int $decimals): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $formatted = number_format((float) $value, $decimals, ',', ' ');
        if (str_contains($formatted, ',')) {
            $formatted = rtrim(rtrim($formatted, '0'), ',');
        }
        return $formatted;
    }

    private function nullableString(mixed $value): ?string
    {
        $str = trim((string) ($value ?? ''));
        return $str !== '' ? $str : null;
    }

    // ── Lazy service factories (protected → overridable v testech) ─────────

    protected function personSnapshotBuilder(): PersonSnapshotBuilder
    {
        if ($this->personSnapshotBuilder === null) {
            $this->personSnapshotBuilder = new PersonSnapshotBuilder($this->db->getDibiConnection());
        }
        return $this->personSnapshotBuilder;
    }

    protected function ownCompanyResolver(): OwnCompanyResolver
    {
        if ($this->ownCompanyResolver === null) {
            $this->ownCompanyResolver = new OwnCompanyResolver($this->db->getDibiConnection());
        }
        return $this->ownCompanyResolver;
    }
}
