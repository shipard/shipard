<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordPattern;
use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActions;
use Shipard\Core\StructuredFields\StructuredFieldRenderer;
use Shipard\Core\StructuredFields\StructuredFieldResolver;
use Shipard\Core\Viewer\Detail\DetailExtensions;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\Detail\RecordAttachmentSection;
use Shipard\Core\Viewer\Detail\RecordAttachments;

abstract class TableViewer
{
    /**
     * Strop stromového layoutu (#169 D25): víc vybraných uzlů se nevykreslí
     * a viewer vyzve k zúžení. Viewer ho smí snížit přes `maxNodes`
     * v `getTreeOptions()`. Viz docs/viewer-tree.md.
     */
    public const TREE_MAX_NODES = 5000;

    /** Default number of rows per page. Subclasses can override. */
    protected int $pageSize = 50;

    /**
     * Compiled config runtime — injected via setConfig() after construction.
     * Available if the data source has a compiled configuration.
     */
    protected ?ConfigRuntime $config = null;

    /**
     * Konfigurace zdroje dat (stát, id…) — injektuje ViewerRegistry;
     * v testech může chybět.
     */
    protected ?DataSourceConfig $dsConfig = null;

    /**
     * Definice tabulek zdroje dat — injektuje ViewerRegistry; v testech
     * může chybět.
     *
     * @var array<string, TableDefinition>
     */
    protected array $tables = [];

    /**
     * Request language (e.g. 'cs', 'en') — injected via setLanguage().
     * Subclasses use it for inline label maps in renderDetail() when no
     * cfgItem-based localization is available yet.
     */
    protected ?string $language = null;

    /**
     * Set by subclass to enable automatic viewGroup tab support.
     * Must match the cfgItem ID of a docStates config (e.g. 'core.system.docStatesArchive').
     */
    protected ?string $docStatesCfgItem = null;

    /**
     * Active grid sort injected by ViewerController, or null (viewer's
     * default ordering). Shape: {column: string, dir: 'asc'|'desc'}.
     * The controller validates the column against sortable grid columns
     * before injecting — selectRows() signature stays unchanged (D9).
     * See docs/viewer-grid.md §7.1.
     */
    protected ?array $sort = null;

    /**
     * Deklarace vieweru z `module.jsonc` (ikona, `detailHeader`,
     * `detailAttachments`) — injektuje ViewerRegistry; v testech může
     * chybět (výchozí hlavička z `displayPattern`, přílohy v Přehledu,
     * bez ikony).
     */
    protected ?ViewerDefinition $definition = null;

    /** Rozšíření UI z aktivních modulů (`detailExtensions`, #172 D16); null = žádná. */
    private ?ModuleUiExtensions $uiExtensions = null;

    /** @var array{userId: ?int, isAdmin: bool, serverConfig: ?ServerConfig}|null uživatel pro akce záznamu z modulů */
    private ?array $recordActionUser = null;

    /** Zdroj dat jen ke čtení — výběr v buňce se nenabízí ({@see self::choiceCell()}). */
    private bool $readOnly = false;

    public function __construct(
        protected DataSourceConnection $db,
        protected string $table,
    ) {}

    /** Inject the active grid sort — called by ViewerController before selectRows(). */
    public function setSort(?array $sort): void
    {
        $this->sort = $sort;
    }

    /** Inject compiled config — called by ViewerRegistry after construction. */
    public function setConfig(ConfigRuntime $config): void
    {
        $this->config = $config;
    }

    /** Inject request language — called by ViewerRegistry after construction. */
    public function setLanguage(string $language): void
    {
        $this->language = $language;
    }

    /** Inject data source config — called by ViewerRegistry after construction. */
    public function setDsConfig(DataSourceConfig $dsConfig): void
    {
        $this->dsConfig = $dsConfig;
    }

    /**
     * Inject table definitions — called by ViewerRegistry after construction.
     *
     * @param array<string, TableDefinition> $tables
     */
    public function setTables(array $tables): void
    {
        $this->tables = $tables;
    }

    /** Inject the viewer declaration — called by ViewerRegistry after construction. */
    /**
     * Rozšíření UI z aktivních modulů (#172 D16) — předává `ViewerRegistry`
     * jen vieweru nad tabulkou; builder detailu z nich bere taby, štítky
     * a skupiny příloh (`attachmentGroups`, #202 U7).
     */
    public function setUiExtensions(ModuleUiExtensions $uiExtensions): void
    {
        $this->uiExtensions = $uiExtensions;
    }

    /**
     * Uživatel, pro kterého se detail kreslí — zapíná akce záznamu z modulů
     * (`recordActions`, #172 D12, D15). Volá `ViewerController::detail()`;
     * bez volání (jiný kód, testy) detail akce modulů nevypisuje vůbec,
     * protože neví, komu je ukazuje.
     */
    public function setRecordActionUser(?int $userId, bool $isAdmin, ?ServerConfig $serverConfig = null): void
    {
        $this->recordActionUser = ['userId' => $userId, 'isAdmin' => $isAdmin, 'serverConfig' => $serverConfig];
    }

    /** Zdroj dat jen ke čtení — volá `ViewerController` před řádky gridu. */
    public function setReadOnly(bool $readOnly): void
    {
        $this->readOnly = $readOnly;
    }

    public function setDefinition(ViewerDefinition $definition): void
    {
        $this->definition = $definition;
    }

    /**
     * Záznam pro detail (`ViewerController::detail()`): výchozí
     * `SELECT * FROM <tabulka> WHERE id`. Viewer bez tabulky
     * (`ViewerDefinition::$table === null`, konstruktor dostane '')
     * přepisuje a vrací syntetický záznam z konfigurace; null = 404.
     *
     * @return array<string, mixed>|null
     */
    public function loadRecord(int $recordId): ?array
    {
        if ($this->table === '') {
            return null;
        }
        return $this->db->fetchRow('SELECT * FROM `' . $this->table . '` WHERE `id` = %i', $recordId);
    }

    /**
     * Má tabulka vieweru na tomto zdroji dat daný sloupec? Pro sloupce
     * z rozšíření volitelných modulů — bez definic tabulek false.
     */
    protected function hasColumn(string $column): bool
    {
        foreach (($this->tables[$this->table] ?? null)?->columns ?? [] as $col) {
            if ($col->id === $column) {
                return true;
            }
        }
        return false;
    }

    /**
     * Popisek sloupce z definice tabulky (#133 D66): `formLabel ?? name`,
     * stejně jako formulář (`TableForm::subtableLabel()`). Definice jsou
     * lokalizované už při načtení (`TableLoader` + `ConfigLocalizer`),
     * metoda nic nepřekládá. `$table` = jiná tabulka než tabulka vieweru
     * (hodnota z připojeného číselníku); bez definice tabulky nebo sloupce
     * (testy, viewer bez tabulky) anglický `$fallback`.
     */
    protected function columnLabel(string $column, string $fallback, ?string $table = null): string
    {
        foreach (($this->tables[$table ?? $this->table] ?? null)?->columns ?? [] as $col) {
            if ($col->id === $column) {
                return $col->formLabel ?? $col->name;
            }
        }
        return $fallback;
    }

    /**
     * `stateStyle` stavu → třída spanu v řádku seznamu (#153 D98). Jediná
     * mapa — viewery vlastní kopii nemají (`TableViewerRowStateTagTest`).
     */
    private const STATE_SPAN_CLASS = [
        'concept'   => 'warning',
        'edit'      => 'warning',
        'confirmed' => 'primary',
        'done'      => 'success',
        'cancelled' => 'danger',
        'archive'   => 'muted',
        'trash'     => 'muted',
    ];

    /**
     * Třída spanu pro `stateStyle`; neznámý styl = `muted`. Viewer smí
     * přepsat pro jeden styl, který u něj znamená něco jiného (Úkoly:
     * `edit` = Pozastaveno → `muted`).
     */
    protected function rowStateClass(string $stateStyle): string
    {
        return self::STATE_SPAN_CLASS[$stateStyle] ?? 'muted';
    }

    /**
     * Span se jménem stavu pro řádek seznamu (#153 D98) — jen tam, kde
     * stav nese informaci: Koncept (`stateStyle` `concept`, nese ho proužek)
     * ani stav s `detailBadge: false` („V pořádku“) se nevypisují, stejně
     * jako štítek v hlavičce detailu (D20). Bez sady stavů, pro neznámý stav
     * a stav bez názvu null.
     *
     * @return array{text: string, class: string}|null
     */
    protected function rowStateTag(int $docState): ?array
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return null;
        }
        $cfg   = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        $state = $cfg->getState($docState);
        if ($state === null) {
            return null;
        }
        $style = (string) ($state['stateStyle'] ?? 'concept');
        $name  = (string) ($state['stateName'] ?? '');
        if ($name === '' || $style === 'concept' || !$cfg->showsDetailBadge($docState)) {
            return null;
        }
        return ['text' => $name, 'class' => $this->rowStateClass($style)];
    }

    /**
     * Returns available viewGroup identifiers for this viewer's tab bar.
     * Derived automatically from $docStatesCfgItem if set.
     * Returns empty array when docStates are not supported.
     *
     * An item is either a plain string id ('active', 'archive', …) that the
     * frontend maps to an i18n label, or an object {id, label} with the
     * label already localized by the backend — used by data-driven groups
     * (e.g. LedgerViewer derives groups from economy_accbal_balances).
     *
     * @return list<string|array{id: string, label: string}>
     */
    public function getViewGroups(): array
    {
        if ($this->docStatesCfgItem === null || $this->config === null) {
            return [];
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        $groups = [];
        foreach (['active', 'archive', 'trash'] as $vg) {
            if (!empty($cfg->getViewGroupStates($vg))) {
                $groups[] = $vg;
            }
        }
        return $groups;
    }

    /**
     * ViewGroup the frontend pre-selects when the viewer opens. Exposed in
     * meta as `defaultViewGroup`. Data-driven viewers override this
     * (e.g. LedgerViewer returns the first balance's code).
     */
    public function getDefaultViewGroup(): string
    {
        return 'active';
    }

    /**
     * Build a WHERE fragment that restricts rows to the given viewGroup.
     * Use inside selectRows() when handling a 'viewGroup' filter.
     *
     * @return array{0: string, 1: array}  [sql_fragment, params]
     */
    protected function buildViewGroupFilter(string $cfgItemId, string $viewGroup): array
    {
        if ($this->config === null) {
            return ['', []];
        }
        $cfg    = DocStateConfig::fromCfgItem($this->config->cfgItem($cfgItemId));
        $states = $cfg->getViewGroupStates($viewGroup);
        if (empty($states)) {
            return ['1=0', []];
        }
        $placeholders = implode(', ', array_fill(0, count($states), '%i'));
        return ['`docState` IN (' . $placeholders . ')', $states];
    }

    /**
     * Get the page size for this viewer.
     */
    public function getPageSize(): int
    {
        return $this->pageSize;
    }

    /**
     * Select rows for the viewer list.
     *
     * IMPORTANT: The implementation should fetch pageSize + 1 rows. The caller
     * (ViewerController) uses the extra row to determine if more data exists:
     * - If count > pageSize: trim to pageSize, set hasMore = true
     * - If count <= pageSize: return as is, set hasMore = false
     *
     * The ORDER BY clause must always end with a unique column (typically `id`)
     * to guarantee deterministic ordering with LIMIT/OFFSET. For example:
     *   ORDER BY last_name ASC, first_name ASC, id ASC
     *
     * @param string|null $search     Fulltext search query
     * @param array       $filters    Active filters [{id: string, value: mixed}]
     * @param int         $pageNumber Zero-based page number (0 = first page)
     * @return array Array of raw DB rows (up to pageSize + 1)
     */
    abstract public function selectRows(
        ?string $search,
        array $filters,
        int $pageNumber,
    ): array;

    /**
     * Render a single row for the list display.
     * Returns a structured object for the frontend.
     *
     * Row format:
     * - id: int (record ID)
     * - icon: string|null
     *     Icon identifier matching a key in frontend `iconMap`
     *     (e.g. 'user', 'company', 'invoice'). When omitted, the controller
     *     fills in the viewer's default icon from module.jsonc (`viewers[].icon`).
     *     Override per-row when the icon depends on the record's data
     *     (e.g. PersonsViewer switches between 'user' and 'company' based
     *     on person_type).
     * - t1: string|array|null (first line, left -- main text, displayed bold)
     * - i1: string|array|null (first line, right -- e.g. amount, code)
     * - t2: string|array|null (second line, left -- e.g. doc number, date)
     * - i2: string|array|null (second line, right -- e.g. total with VAT)
     * - t3: string|array|null (optional third line -- e.g. description)
     *
     * Each field (t1, i1, t2, i2, t3) can be:
     * - null: not displayed
     * - "string": plain text
     * - {"text": "...", "class": "...", "icon": "..."}: styled span
     * - [{"text": "...", "class": "..."}, ...]: array of styled spans
     *
     * Available classes: amount, muted, bold, primary, success, warning, danger
     *
     * @param array $rowData Raw DB row
     * @return array Structured row
     */
    abstract public function renderRow(array $rowData): array;

    /**
     * Column declaration for the grid layout. Null = viewer does not
     * support grid (list-only). See docs/viewer-grid.md §3.1–§3.2.
     *
     * @return list<array{id: string, label: string, width?: int,
     *                    align?: 'left'|'right', grow?: bool}>|null
     */
    public function getGridColumns(): ?array
    {
        return null;
    }

    /**
     * Optional grid options. Supported keys: showIndex (default true).
     * See docs/viewer-grid.md §3.5.
     */
    public function getGridOptions(): array
    {
        return [];
    }

    /**
     * Render a single row for the grid layout. Only called when
     * getGridColumns() !== null. Cell values use the same span format as
     * renderRow() fields (string, {text, class?, badge?}, or array of
     * spans); missing/null cell key = empty cell. No icon in grid rows.
     * See docs/viewer-grid.md §3.3.
     *
     * @return array{id: int, cells: array<string, mixed>, stateStyle?: ?string,
     *               rowClass?: ?string, group?: ?array{key: string, label: string}}
     */
    public function renderGridRow(array $rowData): array
    {
        return [];
    }

    /**
     * Jeden záznam v podobě, v jaké ho `selectRows()` dává
     * `renderGridRow()` — pro překreslení řádku gridu na místě po výběru
     * v buňce (#225 D9, `GET /_ui/viewer/{id}/rows/{recordId}?layout=grid`).
     * Vrací ho **bez ohledu na filtry a hledání seznamu**: řádek po výběru
     * zůstává, i když už filtru neodpovídá. Viewer s výběrem v buňce
     * přepisuje; `null` = záznam není (404).
     *
     * @return array<string, mixed>|null
     */
    public function gridRecord(int $id): ?array
    {
        return null;
    }

    /**
     * Buňka gridu s výběrem záznamu (#225 D9, {@see ChoiceCell}): výběr
     * zavolá akci záznamu `$actionId` nad řádkem této tabulky s hodnotou
     * `{<$field>: <id>}`. Vrací `null`, když uživatel výběr dostat nesmí
     * (zdroj dat jen ke čtení, akce není mezi akcemi aktivních modulů nebo
     * je jen pro správce, viewer neví, komu řádky kreslí) — viewer pak
     * do buňky dá prostý text. Jestli záznam výběr má mít (zámek, stav),
     * rozhoduje viewer před voláním.
     *
     * @param array{table: string, filter?: array<string, scalar>, prefer?: array<string, scalar>} $lookup
     * @param array{primary: string, secondary?: ?string}|null $resolved popis vybraného záznamu
     * @return array{choice: array<string, mixed>}|null
     */
    protected function choiceCell(
        int $recordId,
        string $actionId,
        string $field,
        array $lookup,
        ?int $value = null,
        ?array $resolved = null,
        ?string $placeholder = null,
    ): ?array {
        if ($this->recordActionUser === null || $this->table === '' || !ChoiceCell::offered(
            $this->uiExtensions,
            $this->table,
            $actionId,
            $this->recordActionUser['isAdmin'],
            $this->readOnly,
        )) {
            return null;
        }

        return ChoiceCell::cell($actionId, $this->table, $recordId, $field, $lookup, $value, $resolved, $placeholder);
    }

    /**
     * Akce řádku gridu (`rowAction` řádku z {@see renderGridRow()}): akce
     * záznamu s **živým dialogem** nad řádkem této tabulky, tlačítko na
     * konci řádku. Popis je jen zástupný (`deferred`) — skutečný si dialog
     * řekne při otevření, takže seznam akci nepopisuje řádek po řádku.
     * Vrací `null`, když uživatel akci dostat nesmí (zdroj dat jen ke
     * čtení, akce není mezi akcemi aktivních modulů nebo je jen pro
     * správce, viewer neví, komu řádky kreslí). Jestli ji řádek má mít,
     * rozhoduje viewer před voláním — dostupnost ověří endpoint při
     * otevření dialogu znovu.
     *
     * @param string $actionId globální id akce záznamu `<id modulu>.<id>` —
     *        akce musí být {@see \Shipard\Core\RecordAction\LiveRecordAction}
     * @return array<string, mixed>|null
     */
    protected function rowRecordAction(int $recordId, string $actionId, string $label): ?array
    {
        if ($this->recordActionUser === null || $this->table === '' || !ChoiceCell::offered(
            $this->uiExtensions,
            $this->table,
            $actionId,
            $this->recordActionUser['isAdmin'],
            $this->readOnly,
        )) {
            return null;
        }

        return ['id' => $actionId, 'kind' => RecordActions::KIND]
            + (new RecordActionDescriptor($label, dialog: new RecordActionDialog($label, deferred: true)))->toArray(true)
            + ['target' => ['table' => $this->table, 'recordId' => $recordId]];
    }

    /**
     * Default presentation layout: 'list' | 'grid' | 'tree'. Grid and tree
     * only apply when the viewer supports them (getGridColumns() /
     * getTreeOptions() !== null) — the controller validates and falls back
     * to 'list' otherwise.
     */
    public function getDefaultLayout(): string
    {
        return 'list';
    }

    /**
     * Deklarace stromového layoutu (#169 D8, D20). Null = viewer strom
     * nepodporuje. Viz docs/viewer-tree.md.
     *
     * - `parentColumn` — sloupec raw řádku s id rodiče (null / 0 = kořen)
     * - `columns` — sloupce ve tvaru sloupců gridu (`id`, `label`, `width?`,
     *   `align?`, `grow?`); první je stromový (odsazení, chevron, ikona)
     * - `maxNodes` — volitelný strop, výchozí {@see TREE_MAX_NODES}
     *
     * @return array{parentColumn: string, columns: list<array<string, mixed>>, maxNodes?: int}|null
     */
    public function getTreeOptions(): ?array
    {
        return null;
    }

    /**
     * Vybrané uzly stromu: filtr stavů, vlastní filtry a hledání jako
     * selectRows(), ale BEZ stránkování — nejvýš `maxNodes + 1` řádků
     * (řádek navíc je detekce stropu, D25). Raw řádky musí nést `id`
     * a sloupec rodiče. Pořadí neřeší — sourozence řadí compareTreeRows().
     *
     * @param array $filters Active filters [{id: string, value: mixed}]
     * @return list<array<string, mixed>>
     */
    public function selectTreeRows(?string $search, array $filters): array
    {
        return [];
    }

    /**
     * Raw řádky podle id bez ohledu na filtry — předci vybraných uzlů jako
     * kontext (D21). Stejný tvar jako selectTreeRows().
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function selectTreeRowsByIds(array $ids): array
    {
        return [];
    }

    /**
     * Pořadí sourozenců ve stromu (D9). Řadí se tady, ne v SQL — předci
     * přicházejí zvlášť a řazení dotazem by je postavilo za ostatní.
     * Výchozí: podle id.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public function compareTreeRows(array $a, array $b): int
    {
        return (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0);
    }

    /**
     * Render jednoho uzlu stromu. Volá se, jen když getTreeOptions() !==
     * null. `cells` jako u gridu (mapa id sloupce → span formát); `icon`
     * bez hodnoty doplní controller ikonou vieweru. `rowAction` je nejvýš
     * jedna akce ve formátu akcí detailu (`id`, `label`, `icon`, `kind`,
     * `target`) — tlačítko na konci řádku. `parent`, `depth`, `childCount`
     * a `match` doplní controller z {@see TreeRowsBuilder}.
     *
     * @param array<string, mixed> $rowData
     * @return array{id: int, cells: array<string, mixed>, icon?: ?string,
     *               stateStyle?: ?string, rowAction?: ?array<string, mixed>}
     */
    public function renderTreeRow(array $rowData): array
    {
        return [];
    }

    /**
     * Optional totals footer — aggregation over the WHOLE filtered set
     * (separate SELECT SUM(...) with the same WHERE as selectRows()).
     * Returns a map columnId => cell value (span format), or null.
     * The controller calls this only for layout=grid and page 0.
     * See docs/viewer-grid.md §3.5 (D7).
     */
    public function renderGridFooter(?string $search, array $filters): ?array
    {
        return null;
    }

    /**
     * Detail záznamu pro pravý panel vieweru — builder (#136 D18): viewer
     * dodá části přes háčky (`loadDetailRecord()`, `detailHeader()`,
     * `detailBadges()`, `detailTabs()`, `detailActions()`), celek skládá
     * tahle metoda: hlavička → štítky (stav z konfigurace stavů, pak
     * `detailBadges()`) → taby → přílohy záznamu podle `detailAttachments`
     * deklarace (skupiny ze služby `RecordAttachmentSection`, #202 U7) →
     * akce.
     *
     * Za štítky a taby vieweru přidá štítky a taby z modulů
     * (`detailExtensions` v `module.jsonc`, #172 D16 — sběr a kontrola
     * kontraktu v `DetailExtensions`); taby modulů jsou před tabem Přílohy.
     * Viewer bez tabulky rozšíření nemá.
     * Za akce vieweru přidá akce záznamu z modulů (`recordActions`,
     * #172 D12 — `RecordActions`), jen když zná uživatele.
     *
     * Tvar výsledku: `title`, `subtitle`, `badges`, `icon`, `tabs`,
     * volitelně `attachments {groups}` a `actions` (jen neprázdné);
     * nenalezený záznam → `{tabs: []}`. Zámek, tisky, odeslání a Odeslanou
     * poštu doplňuje `ViewerController::detail()`.
     *
     * Metoda je `final` (#136 task B): viewer detail neskládá, dodává háčky —
     * `DetailContractTest` hlídá, že žádná deklarace vieweru ji nepřepisuje.
     *
     * Typy obsahu tabů: `DetailContent::TYPES` (tvar v docs/frontend.md →
     * Formát detail panelu). HTML se vzhledem backend neposílá (#137 D30) —
     * hláška je `notice`, štítky `badges`, prázdný stav `empty`; jediné HTML
     * je `untrusted-html` v sandboxu.
     *
     * @return array<string, mixed>
     */
    final public function renderDetail(int $recordId): array
    {
        $record = $this->loadDetailRecord($recordId);
        if ($record === null) {
            return ['tabs' => []];
        }

        $header = $this->detailHeader($record);

        $badges = [];
        $stateBadge = $this->detailStateBadge($record);
        if ($stateBadge !== null) {
            $badges[] = $stateBadge;
        }
        $fromModules = $this->detailFromModules($record);
        $badges = [...$badges, ...$this->detailBadges($record), ...$fromModules['badges']];

        $detail = [
            'title'    => $header->title,
            'subtitle' => $header->subtitle,
            'badges'   => $badges,
            // Háček bez ikony = ikona z deklarace vieweru (stejná jako řádek seznamu).
            'icon'     => $header->icon ?? $this->definition?->icon,
            'tabs'     => [...$this->detailTabs($record), ...$fromModules['tabs']],
        ];

        $placement = $this->definition?->detailAttachments ?? ViewerDefinition::ATTACHMENTS_OVERVIEW;
        if ($placement !== ViewerDefinition::ATTACHMENTS_CONTENT) {
            $groups = $this->detailAttachmentSection($record);
            if ($groups !== []) {
                $detail['attachments'] = ['groups' => $groups];
                if ($placement === ViewerDefinition::ATTACHMENTS_TAB) {
                    $detail['tabs'][] = [
                        'id'      => 'attachments',
                        'label'   => $this->detailTabLabel('core.system.viewerDetailLabels', 'attachments', 'Attachments'),
                        'content' => ['type' => 'attachments'],
                    ];
                }
            }
        }

        $actions = [...$this->detailActions($record), ...$this->recordActionsFromModules($recordId)];
        if ($actions !== []) {
            $detail['actions'] = $actions;
        }

        return $detail;
    }

    /**
     * Taby a štítky z modulů pro záznam (`detailExtensions`, #172 D16).
     * Bez registru, bez deklarace nebo u vieweru bez tabulky nic.
     *
     * @param array<string, mixed> $record
     * @return array{tabs: list<array<string, mixed>>, badges: list<array{label: string, style: string}>}
     */
    private function detailFromModules(array $record): array
    {
        if ($this->uiExtensions === null
            || $this->table === ''
            || $this->uiExtensions->for(ModuleUiExtensions::DETAIL, $this->table) === []
        ) {
            return ['tabs' => [], 'badges' => []];
        }

        return DetailExtensions::collect($this->uiExtensions, $this->extensionContext(), $record);
    }

    /**
     * Akce záznamu z modulů pro záznam **jiné tabulky** (#225 D11) — pro
     * obsah nad seznamem ({@see getListHeader()}): seznam položek nabízí
     * akci nad záznamem, kterému položky patří (mapa, zdroj). Tytéž položky
     * jako v detailu toho záznamu (`{id, kind: "record_action", label,
     * variant, confirm, dialog, target}`); nedostupná akce v seznamu není.
     * Ve zdroji dat jen ke čtení a bez uživatele nic.
     *
     * @param array<string, mixed> $record holý řádek tabulky (stejný dostane `execute()`)
     * @return list<array<string, mixed>>
     */
    protected function recordActionsOf(string $table, array $record, int $recordId): array
    {
        if ($this->uiExtensions === null
            || $this->recordActionUser === null
            || $this->readOnly
            || $this->uiExtensions->for(ModuleUiExtensions::RECORD_ACTIONS, $table) === []
        ) {
            return [];
        }

        return RecordActions::forDetail(
            $this->uiExtensions,
            new RecordActionContext(
                $table,
                $this->db,
                $this->config,
                $this->dsConfig,
                $this->language ?? 'en',
                $this->tables[$table] ?? null,
                $this->recordActionUser['userId'],
                $this->recordActionUser['isAdmin'],
                $this->recordActionUser['serverConfig'],
            ),
            $record,
            $recordId,
        );
    }

    /**
     * Akce záznamu z modulů (`recordActions`, #172 D12) — za akce vieweru.
     * Akce dostává **holý řádek tabulky** (`loadRecord()`), ne záznam háčků
     * s JOINy: endpoint, který akci provede, viewer nemá a musí vidět
     * totéž. Dotaz navíc jen u tabulky, která nějakou akci má. Bez
     * uživatele ({@see self::setRecordActionUser()}) nic.
     *
     * @return list<array<string, mixed>>
     */
    private function recordActionsFromModules(int $recordId): array
    {
        if ($this->uiExtensions === null
            || $this->recordActionUser === null
            || $this->table === ''
            || $this->uiExtensions->for(ModuleUiExtensions::RECORD_ACTIONS, $this->table) === []
        ) {
            return [];
        }

        $row = $this->loadRecord($recordId);
        if ($row === null) {
            return [];
        }

        return RecordActions::forDetail(
            $this->uiExtensions,
            new RecordActionContext(
                $this->table,
                $this->db,
                $this->config,
                $this->dsConfig,
                $this->language ?? 'en',
                $this->tables[$this->table] ?? null,
                $this->recordActionUser['userId'],
                $this->recordActionUser['isAdmin'],
                $this->recordActionUser['serverConfig'],
            ),
            $row,
            $recordId,
        );
    }

    /**
     * Záznam pro detail; výchozí `loadRecord()`. Viewer, který v detailu
     * potřebuje JOINy (jména partnerů, číselníky), přepisuje. Null = detail
     * bez tabů (controller vrací 404 už podle `loadRecord()`).
     *
     * @return array<string, mixed>|null
     */
    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->loadRecord($recordId);
    }

    /**
     * Hlavička detailu (#136 D19). Výchozí: titulek z deklarace
     * `detailHeader.title`; deklarovaný vzor bez hodnoty (token AI bez
     * poznámky) spadne na `displayPattern` tabulky, teprve pak na `#id`.
     * Podtitul jen z deklarace `detailHeader.subtitle` a nikdy neopakuje
     * titulek. Vzory vyplňuje `RecordPattern` (prázdné hodnoty i
     * s oddělovačem vynechá). Viewer s hlavičkou mimo vzor (protistrana
     * dokladu) přepisuje; ikonu dává jen ten, u kterého závisí na záznamu
     * (Osoby: firma / osoba) — bez ní builder dosadí ikonu z deklarace.
     *
     * @param array<string, mixed> $record
     */
    protected function detailHeader(array $record): DetailHeader
    {
        $declared = $this->definition?->detailHeader ?? [];

        $title = null;
        foreach ([$declared['title'] ?? null, ($this->tables[$this->table] ?? null)?->displayPattern] as $pattern) {
            if (is_string($pattern) && $pattern !== '') {
                $title = (new RecordPattern($pattern))->render($record, '', $this->language ?? 'en');
            }
            if ($title !== null) {
                break;
            }
        }

        $subtitlePattern = $declared['subtitle'] ?? null;
        $subtitle = is_string($subtitlePattern) && $subtitlePattern !== ''
            ? (new RecordPattern($subtitlePattern))->render($record, '', $this->language ?? 'en')
            : null;
        if ($subtitle === $title) {
            $subtitle = null;
        }

        return new DetailHeader($title ?? '#' . (int) ($record['id'] ?? 0), $subtitle);
    }

    /**
     * Štítky za štítkem stavu (Chyba účtování, Po termínu…) ve tvaru
     * `{label, style}`; výchozí žádné.
     *
     * @param array<string, mixed> $record
     * @return list<array{label: string, style: string}>
     */
    protected function detailBadges(array $record): array
    {
        return [];
    }

    /**
     * Taby detailu `{id, label, content}`; první je Přehled
     * (`propertiesTab()` nad skupinami vlastností, nebo vlastní obsah).
     *
     * @param array<string, mixed> $record
     * @return list<array<string, mixed>>
     */
    protected function detailTabs(array $record): array
    {
        return [];
    }

    /**
     * Akce detailu (`detail.actions`, viz docs/frontend.md → Akce detailu);
     * výchozí žádné — builder klíč při prázdném seznamu vynechá.
     *
     * @param array<string, mixed> $record
     * @return list<array<string, mixed>>
     */
    protected function detailActions(array $record): array
    {
        return [];
    }

    /**
     * Tab Přehled nad skupinami vlastností (`properties`); prázdné skupiny
     * vynechá. Nahrazuje dřívější `overviewDetail()` viewerů.
     *
     * @param list<array{title: string, items: list<array{label: string, value: string}>}> $groups
     * @return array{id: string, label: string, content: array<string, mixed>}
     */
    protected function propertiesTab(array $groups): array
    {
        $groups = array_values(array_filter($groups, static fn(array $g): bool => ($g['items'] ?? []) !== []));
        return [
            'id'      => 'overview',
            'label'   => $this->defaultOverviewLabel(),
            'content' => ['type' => 'properties', 'groups' => $groups],
        ];
    }

    /**
     * Štítek stavu pro hlavičku (#136 D20): sada stavů z definice tabulky
     * (`docStates.cfgItem`, fallback `$docStatesCfgItem`), sloupec
     * `stateColumn` (výchozí `docState`); jen když stav `detailBadge`
     * nevypíná. Tabulka bez stavů nebo bez konfigurace = bez štítku.
     *
     * @param array<string, mixed> $record
     * @return array{label: string, style: string}|null
     */
    private function detailStateBadge(array $record): ?array
    {
        if ($this->config === null) {
            return null;
        }
        $states = ($this->tables[$this->table] ?? null)?->docStates;
        $cfgItemId = $states?->cfgItem ?? $this->docStatesCfgItem;
        if ($cfgItemId === null) {
            return null;
        }
        $column = $states?->stateColumn ?? 'docState';
        if (!isset($record[$column])) {
            return null;
        }

        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($cfgItemId));
        $docState = (int) $record[$column];
        if (!$cfg->showsDetailBadge($docState)) {
            return null;
        }
        $state = $cfg->getState($docState);
        $name = (string) ($state['stateName'] ?? '');
        if ($name === '') {
            return null;
        }
        return ['label' => $name, 'style' => (string) ($state['stateStyle'] ?? 'concept')];
    }

    /**
     * Skupiny příloh detailu — skládá je sdílená služba
     * `RecordAttachmentSection` (#202 U7): skupiny poskytovatelů
     * `attachmentGroups` z modulů (přílohy zdrojové pošty dokladu), pak
     * vlastní přílohy záznamu podle `tableId` definice tabulky (bez definic
     * tabulek ani ve zdroji dat bez tabulky příloh, např. hosting bez
     * `core.attachments`, se nenačítají). Tutéž službu volá panel náhledu ve formuláři,
     * takže detail i formulář ukazují stejné přílohy. Prázdné skupiny se
     * nevracejí.
     *
     * @param array<string, mixed> $record
     * @return list<array<string, mixed>>
     */
    private function detailAttachmentSection(array $record): array
    {
        return (new RecordAttachmentSection(
            $this->uiExtensions ?? ModuleUiExtensions::none(),
            $this->extensionContext(),
            isset($this->tables[RecordAttachments::TABLE]),
        ))->forRecord((int) ($record['id'] ?? 0));
    }

    /** Kontext poskytovatelů rozšíření UI pro tabulku vieweru. */
    private function extensionContext(): ModuleExtensionContext
    {
        return new ModuleExtensionContext(
            $this->table,
            $this->db,
            $this->config,
            $this->dsConfig,
            $this->language ?? 'en',
            $this->tables[$this->table] ?? null,
        );
    }

    /**
     * Bloky strukturovaného pole (#74, I6) pro obsah typu `properties`
     * v `renderDetail()`:
     *
     *     'content' => ['type' => 'properties',
     *                   'groups' => $this->structuredFieldProperties($record, 'filing_profile',
     *                                                                'economy.vat.filingProfileCz')]
     *
     * Schéma se vybírá podle `_schema` v uložené hodnotě (záznam se zobrazí
     * podle verze, kterou nese), `$fallbackSchemaKey` platí jen když ho
     * hodnota nemá. Prázdná hodnota / nedostupné schéma → `[]`, takže
     * volající může blok podle prázdnosti vynechat.
     *
     * @param array<string, mixed> $row
     * @return list<array{title: ?string, items: list<array{label: string, value: string}>}>
     */
    protected function structuredFieldProperties(
        array $row,
        string $column,
        ?string $fallbackSchemaKey = null,
    ): array {
        $value = $row[$column] ?? null;
        $schema = (new StructuredFieldResolver($this->config))->forValue($value, $fallbackSchemaKey);
        if ($schema === null) {
            return [];
        }
        return (new StructuredFieldRenderer($this->config, $this->language ?? 'en'))->properties($schema, $value);
    }

    /**
     * Akce lišty vieweru — **akce seznamu** (#213 D196, D197): Přidat,
     * Otevřít a další akce, které se netýkají jednoho záznamu. Seznam se
     * výběrem řádku nemění; Otevřít bez vybraného řádku kreslí frontend
     * neaktivní. Akce jednoho záznamu patří do {@see detailActions()}.
     *
     * Popisky a varianty jdou z cfgItem `core.system.viewerDefaults`
     * (lokalizuje ConfigLocalizer při kompilaci); bez něj anglicky.
     *
     * Metodu volá i odpověď detailu se záznamem (`toolbar` detailu —
     * hlavička draweru a horní pruh telefonu); viewer podle záznamu smí
     * akci jen vynechat, zámek záznamu odebírá `edit` controller.
     *
     * @param array|null $selectedRow záznam detailu, `null` pro lištu seznamu
     * @return array [{id: string, label: string, icon?: string, variant?: string}]
     */
    public function getToolbarActions(?array $selectedRow): array
    {
        $defs = ($this->config?->cfgItem('core.system.viewerDefaults') ?? [])['toolbarActions'] ?? [];

        $createDef = $defs['create'] ?? ['name' => 'Add', 'variant' => 'primary'];

        return [
            [
                'id'      => 'create',
                'label'   => $createDef['name'] ?? 'Add',
                'variant' => $createDef['variant'] ?? 'primary',
            ],
            $this->openToolbarAction(),
        ];
    }

    /**
     * Akce Otevřít (`edit`) pro viewery, které si lištu skládají samy
     * (bez Přidat) — jeden zdroj popisku a varianty.
     *
     * @return array{id: string, label: string, variant: string}
     */
    protected function openToolbarAction(): array
    {
        $defs = ($this->config?->cfgItem('core.system.viewerDefaults') ?? [])['toolbarActions'] ?? [];
        $editDef = $defs['edit'] ?? ['name' => 'Open', 'variant' => 'secondary'];

        return [
            'id'      => 'edit',
            'label'   => $editDef['name'] ?? 'Open',
            'variant' => $editDef['variant'] ?? 'secondary',
        ];
    }

    /**
     * Definice filtrů seznamu (lišta vieweru, #213). Kontrakt jedné
     * definice — typy, umístění (`placement`) a limit tlačítek — drží
     * {@see ViewerFilter}; popis v `docs/frontend.md` § Filtry vieweru.
     *
     * @return list<array<string, mixed>> [{id, label, type, placement?, options?, default?, …}]
     */
    public function getFilters(): array
    {
        return [];
    }

    /**
     * Popisky hodnot aktivních filtrů pro tlačítka lišty (#213 U6) —
     * odpověď `rows` je posílá jako `filterLabels`. Výchozí chování: label
     * z `options` definice. Viewer přepisuje u filtrů, jejichž hodnotu
     * frontend přeložit neumí (`lookup`, skrytý filtr z prokliku bez
     * `options`); filtr bez popisku ve výsledku chybí a frontend ukáže
     * syrovou hodnotu.
     *
     * @param array<string, string> $active id filtru → neprázdná hodnota
     * @return array<string, string> id filtru → text
     */
    public function filterValueLabels(array $active): array
    {
        $labels = [];
        foreach ($this->getFilters() as $filter) {
            $id = $filter['id'] ?? null;
            if (!is_string($id) || !isset($active[$id])) {
                continue;
            }
            foreach ($filter['options'] ?? [] as $option) {
                if ((string) ($option['value'] ?? '') === $active[$id]) {
                    $labels[$id] = (string) ($option['label'] ?? $active[$id]);
                    break;
                }
            }
        }
        return $labels;
    }

    /**
     * Prefill values for a new record initiated from this viewer's
     * "Add" toolbar action. The viewer meta endpoint exposes the result as
     * `newRecordDefaults` and the frontend passes it to the form dialog as
     * `defaultData`. Used by per-type viewers (e.g. issued invoices set
     * `doc_type` so the form can pre-select a matching number series).
     *
     * @return array<string, mixed>
     */
    public function getNewRecordDefaults(): array
    {
        return [];
    }

    /**
     * Tab bar of the row list. Empty list = no bar. Where the bar sits
     * says getBottomTabsPlacement() — below the list by default.
     *
     * Each tab: `id` (string|int, opaque to the frontend — sent back
     * unchanged as `filter[bottomTab]` and interpreted only by selectRows()),
     * `label` (localized), optional `newRecordDefaults` merged over
     * getNewRecordDefaults() when a record is created while the tab is
     * active, optional `hideEmpty` (true = the tab is shown only while it
     * has records — needs getBottomTabCounts()). The meta endpoint exposes
     * the result as `bottomTabs.tabs`.
     *
     * Consumers: DocsHeadsViewer (number series of the scoped doc_type),
     * RegistryDocumentsViewer (binders).
     *
     * @return list<array{id: string|int, label: string, newRecordDefaults?: array<string, mixed>, hideEmpty?: bool}>
     */
    public function getBottomTabs(): array
    {
        return [];
    }

    /**
     * Tab pre-selected when the viewer opens (`bottomTabs.default` in meta);
     * null = first tab of getBottomTabs().
     */
    public function getDefaultBottomTab(): string|int|null
    {
        return null;
    }

    /**
     * Kde lišta záložek leží (`bottomTabs.placement` v meta, #225 D10):
     * {@see ViewerTabs::PLACEMENT_BOTTOM} pod seznamem (výchozí), nebo
     * {@see ViewerTabs::PLACEMENT_TOP} nad seznamem pod lištou vieweru.
     */
    public function getBottomTabsPlacement(): string
    {
        return ViewerTabs::PLACEMENT_BOTTOM;
    }

    /**
     * Počty záznamů na záložkách pro aktuální hledání a filtry (#225 D10):
     * id záložky → počet, `null` = viewer počty nedává. Jedním dotazem pro
     * všechny záložky; `$filters` přicházejí bez `bottomTab`. Controller je
     * posílá s první stránkou řádků (`bottomTabs.counts`) a s řádkem
     * načteným po výběru v buňce.
     *
     * Podmínku záložky má viewer na jednom místě — počet a řádky záložky
     * se nesmějí rozejít.
     *
     * @param list<array{id: string, value: mixed}> $filters
     * @return array<string|int, int>|null
     */
    public function getBottomTabCounts(?string $search, array $filters): ?array
    {
        return null;
    }

    /**
     * Obsah nad seznamem (#225 D10, D11, D13): jeden blok sdíleného obsahu
     * ({@see \Shipard\Core\Viewer\Detail\DetailContent::SHARED_TYPES} —
     * věta `hint`, hláška `notice`, tlačítka `actions`, víc bloků
     * `composite`) pod lištou a záložkami, nad řádky. `null` = nic.
     *
     * Controller ho posílá s první stránkou řádků (`header`) a s řádkem
     * načteným po výběru v buňce — obsah tak sleduje hledání, filtry
     * i aktivní záložku (`$filters` nesou `bottomTab`, i tu, kterou vybral
     * server). **Viewer tu jen čte**: co se má stát, je akce v bloku
     * `actions` — akce záznamu ({@see recordActionsOf()}) nebo navigační —
     * a provede ji sdílený spouštěč akcí frontendu.
     *
     * @param list<array{id: mixed, value: mixed}> $filters
     * @return array<string, mixed>|null
     */
    public function getListHeader(?string $search, array $filters): ?array
    {
        return null;
    }

    /**
     * Sloupce gridu pro aktuální filtry (#225 D10); `null` = sloupce
     * z {@see getGridColumns()}. Viewer, jehož sloupce závisejí na filtru
     * (názvy podle zvolené mapy, sloupec navíc bez ní), je vrací tady
     * a controller je pošle s první stránkou řádků (`columns`). Id sloupců
     * musí být podmnožinou těch, které zná {@see renderGridRow()};
     * řaditelné sloupce se dál berou z getGridColumns().
     *
     * @param list<array{id: mixed, value: mixed}> $filters
     * @return list<array<string, mixed>>|null
     */
    public function getGridColumnsFor(array $filters): ?array
    {
        return null;
    }

    /**
     * Otevřít seznam na první záložce zleva, která má záznamy (#225 D10)?
     * Viewer s `true` musí dávat počty: požadavek bez `filter[bottomTab]`
     * pak záložku dostane od controlleru ({@see ViewerTabs::firstNonEmpty()})
     * a getDefaultBottomTab() se nepoužije.
     */
    public function opensOnFirstNonEmptyTab(): bool
    {
        return false;
    }

    /**
     * Look up a localized detail-tab label from a cfgItem of shape
     * `{tabs: {<key>: {name: "..."}}}`. The compiled config already holds
     * the language-resolved `name` thanks to ConfigLocalizer.
     *
     * Subclasses use this in renderDetail() instead of hardcoding labels —
     * fall back to the supplied English string when the cfgItem is missing
     * (e.g. config not yet compiled).
     */
    protected function detailTabLabel(string $cfgItemId, string $key, string $englishFallback): string
    {
        $defs = ($this->config?->cfgItem($cfgItemId) ?? [])['tabs'] ?? [];
        return $defs[$key]['name'] ?? $englishFallback;
    }

    /**
     * Text detailu z katalogu `*.viewerDetailLabels`, sekce `texts`
     * (`{texts: {<key>: {name: "..."}}}`, #137 D30): prázdný stav tabu,
     * nadpisy bloků. `{param}` v textu nahradí `$params` (prostý
     * `str_replace`, žádné ICU — plurály sem nepatří); bez cfgItem
     * (nezkompilovaná konfigurace) anglický fallback jako `detailTabLabel()`.
     *
     * @param array<string, scalar> $params
     */
    protected function detailText(string $cfgItemId, string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailSectionText($cfgItemId, 'texts', $key, $englishFallback, $params);
    }

    /**
     * Text z pojmenované sekce katalogu `*.viewerDetailLabels`
     * (`{<sekce>: {<key>: {name: "..."}}}`) — `detailText()` je případ se
     * sekcí `texts`; vlastní sekci má Spisovna (`fields`, popisky polí
     * metadat). Náhrada parametrů a fallback jako `labelText()`.
     *
     * @param array<string, scalar> $params
     */
    protected function detailSectionText(
        string $cfgItemId,
        string $section,
        string $key,
        string $fallback,
        array $params = [],
    ): string {
        $catalog = $this->config?->cfgItem($cfgItemId);
        return self::catalogText(is_array($catalog) ? ($catalog[$section] ?? null) : null, $key, $fallback, $params);
    }

    /**
     * Text z plochého katalogu popisků `*.viewerLabels`
     * (`{<key>: {name: "..."}}`, lokalizovaný kompilací konfigurace).
     * `{param}` v textu nahradí `$params` (prostý `str_replace`, žádné
     * ICU); bez cfgItem (nezkompilovaná konfigurace) i pro chybějící klíč
     * anglický fallback. Plochý katalog a `*.viewerDetailLabels` se
     * sekcemi jsou dva různé tvary — pro sekce je `detailSectionText()`.
     *
     * @param array<string, scalar> $params
     */
    protected function labelText(string $cfgItemId, string $key, string $englishFallback, array $params = []): string
    {
        return self::catalogText($this->config?->cfgItem($cfgItemId), $key, $englishFallback, $params);
    }

    /**
     * Text z definic `{<key>: {name}}` — implementaci sdílí s formuláři
     * (`TableForm::formText()`) třída {@see CatalogText}.
     *
     * @param array<string, scalar> $params
     */
    private static function catalogText(mixed $defs, string $key, string $fallback, array $params): string
    {
        return CatalogText::resolve($defs, $key, $fallback, $params);
    }

    /**
     * Sdílený text viewerů z `core.system.viewerDetailLabels`, sekce
     * `texts` (#133 D66): text, který se opakuje ve třech a více modulech
     * (Ano / Ne, „od {date}“, stavová slova, relativní čas…). Text jednoho
     * modulu patří do jeho katalogu, ne sem.
     *
     * @param array<string, scalar> $params
     */
    protected function sharedText(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText('core.system.viewerDetailLabels', $key, $englishFallback, $params);
    }

    /** Ano / Ne pro logickou hodnotu v detailu (sdílený text). */
    protected function yesNoText(bool $value): string
    {
        return $value ? $this->sharedText('yes', 'Yes') : $this->sharedText('no', 'No');
    }

    /**
     * Datum pro obrazovku v jazyce požadavku (#133 D73): česky
     * `01.01.2026`, anglicky `2026-01-01`. Prázdná hodnota → null (vlastnost
     * se v detailu vynechá), hodnota, která datem není, beze změny. Viewery
     * si vlastní formát data nepíší — zápis tvoří jen `DisplayDate`.
     */
    protected function formatDate(mixed $value): ?string
    {
        return DisplayDate::date($value, $this->language ?? 'en');
    }

    /** Datum s časem na minuty (`01.01.2026 14:05` / `2026-01-01 14:05`). */
    protected function formatDateTime(mixed $value): ?string
    {
        return DisplayDate::dateTime($value, $this->language ?? 'en');
    }

    /**
     * Shortcut for the most common case — the "Overview" tab shared by
     * almost every viewer's detail panel. Lives in core.system so all
     * modules pick up the same translation.
     */
    protected function defaultOverviewLabel(): string
    {
        return $this->detailTabLabel('core.system.viewerDetailLabels', 'overview', 'Overview');
    }

    /**
     * Build an accent-insensitive search condition for multiple columns.
     * Helper for subclasses to use in selectRows(). Column names are bare
     * (wrapped in backticks here, not qualified); viewers with aliased
     * columns call SearchCondition::anyContains() directly.
     *
     * @param string[] $columns Column names to search
     * @param string $search Raw search term (no wildcards — Dibi adds them)
     * @return array{0: string, 1: array} [sql_fragment, params]
     */
    protected function buildSearchCondition(array $columns, string $search): array
    {
        $columnSqls = array_map(static fn (string $col) => "`{$col}`", $columns);
        return SearchCondition::anyContains($columnSqls, $search);
    }

    /**
     * Build the ORDER BY clause honouring the active grid sort (D9).
     *
     * $columnMap maps grid column ids to SQL expressions (grid id is not
     * necessarily a column of this table — e.g. partner_name → p.`full_name`).
     * With an active sort whose column is in the map, returns
     * 'ORDER BY {expr} {DIR}, {uniqueTail} {DIR}'; otherwise returns
     * $default unchanged. $uniqueTail (typically the qualified `id`) is
     * ALWAYS appended — the deterministic-pagination rule; it follows the
     * sort direction for stable keyset behaviour.
     * See docs/viewer-grid.md §7.1.
     *
     * @param array<string, string> $columnMap  grid column id => SQL expression
     * @param string $default    full default clause incl. 'ORDER BY'
     * @param string $uniqueTail qualified unique column, e.g. 'j.`id`'
     */
    protected function buildSortedOrderBy(array $columnMap, string $default, string $uniqueTail): string
    {
        $column = $this->sort['column'] ?? null;
        if ($column === null || !isset($columnMap[$column])) {
            return $default;
        }
        $dir = strtolower((string) ($this->sort['dir'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
        return 'ORDER BY ' . $columnMap[$column] . ' ' . $dir . ', ' . $uniqueTail . ' ' . $dir;
    }

    /**
     * Compute LIMIT clause values for offset-based pagination.
     * Fetches pageSize + 1 to detect whether more rows exist.
     *
     * @param int $pageNumber Zero-based page number
     * @return array{0: int, 1: int} [offset, limit] -- use as "LIMIT offset, limit"
     */
    protected function buildPaginationLimit(int $pageNumber): array
    {
        $offset = $pageNumber * $this->pageSize;
        $limit = $this->pageSize + 1;
        return [$offset, $limit];
    }
}
