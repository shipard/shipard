<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Imports\Core\Maps\FilledInProposals;
use Shipard\Module\Imports\Core\Maps\KeyConflicts;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Actions\ChooseTargetAction;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Areas\ValueReferences;
use Shipard\Module\Imports\Core\Connector\CreateInputRules;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Maps\CreateInputs;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\NeededEntries;
use Shipard\Module\Imports\Core\Maps\PendingEntries;
use Shipard\Module\Imports\Core\Maps\PrefixProposals;
use Shipard\Module\Imports\Core\Maps\TargetChoices;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Položky map převodu (sekce Import dat, #185 D34, task U9): hodnota zdroje
 * (klíč, popis), její použití v převáděném období, navržená nebo schválená
 * akce s cílem, stav a kdo a proč to navrhl. Výchozí layout je tabulka.
 *
 * Důvod návrhu heuristiky se neukládá — skládá se tady z `proposed_by`
 * a statistiky v jazyce uživatele; uložený `reason` je volný text (AI).
 *
 * **Cíl neexistuje** (#195 D154): schválené „zmapovat“, jehož cíl
 * v cílové tabulce není, má filtr „Cíl neexistuje“, štítek ve stavu řádku
 * a odznak v detailu — všechno týmž pravidlem
 * {@see TargetTables::targetMissingCondition()} jako plán oblasti
 * (filtr podmínkou v dotazu, řádky a detail jedním dotazem na cílovou
 * tabulku stránky — {@see withTargetLabels()}).
 *
 * **Výběr cíle v řádku** (#225 D9): sloupec Cíl tabulky je u mapy, jejíž
 * oblast má v plánu `targetChoice` a jejíž položky jdou rozhodovat, výběr
 * z cílové tabulky — volá akci `chooseTarget` ({@see TargetChoices}).
 * Řádek po výběru zůstává na místě ({@see gridRecord()}).
 */
class MapEntriesViewer extends ImportsViewerBase
{
    private const string STATES = 'imports.core.entryStates';
    private const string ACTIONS = 'imports.core.entryActions';
    private const string PROPOSERS = 'imports.core.entryProposers';

    /** @var array<int, PrefixProposals> id mapy → kandidáti podle předpony (jedno čtení na mapu a odpověď) */
    private array $prefixes = [];
    /** @var array<string, AreaMode>|null způsoby oblastí */
    private ?array $areaModes = null;
    private ?KeyConflicts $keyConflicts = null;
    /** @var array<int, FilledInProposals> id mapy → hodnoty doplněné u odkazujících záznamů */
    private array $filledIn = [];

    private const string SELECT = 'SELECT e.*, m.`map_id`, m.`target_table`, m.`area`, m.`source` AS `source_id`,'
        . ' s.`code` AS `source_code`, s.`source_kind`, u.`full_name` AS `approver_name`, u.`login` AS `approver_login`'
        . ' FROM `' . MapStore::ENTRIES . '` e'
        . ' JOIN `' . MapStore::MAPS . '` m ON m.`id` = e.`map`'
        . ' JOIN `' . RawRegistry::SOURCES . '` s ON s.`id` = m.`source`'
        . ' LEFT JOIN `core_system_users` u ON u.`id` = e.`approved_by`';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $conditions = [];
        $params = [];
        $values = self::filterValues($filters);
        foreach ($values as $id => $value) {
            if ($id === 'map') {
                $conditions[] = 'e.`map` = %i';
                $params[] = (int) $value;
            } elseif ($id === 'state') {
                $conditions[] = 'e.`state` = %s';
                $params[] = $value;
            } elseif ($id === 'action') {
                $conditions[] = 'e.`action` = %s';
                $params[] = $value;
            } elseif ($id === 'proposed_by') {
                $conditions[] = 'e.`proposed_by` = %s';
                $params[] = $value;
            } elseif ($id === 'used_in_period' || $id === 'present') {
                $conditions[] = 'e.`' . $id . '` = %i';
                $params[] = $value === '1' ? 1 : 0;
            } elseif ($id === 'need') {
                [$needSql, $needParams] = $this->needCondition((string) $value);
                if ($needSql !== '') {
                    $conditions[] = $needSql;
                    $params = array_merge($params, $needParams);
                }
            } elseif ($id === 'pending') {
                [$pendingSql, $pendingParams] = $this->pendingCondition();
                $conditions[] = $value === '1' ? $pendingSql : 'NOT ' . $pendingSql;
                $params = array_merge($params, $pendingParams);
            } elseif ($id === 'targetMissing') {
                [$missingSql, $missingParams] = $this->targetMissingCondition(isset($values['map']) ? (int) $values['map'] : null);
                $conditions[] = $value === '1' ? $missingSql : 'NOT ' . $missingSql;
                $params = array_merge($params, $missingParams);
            } elseif ($id === 'conflict') {
                // Konflikt říká plán převodu mapy (#225 D12) — platí jen s jednou
                // zvolenou mapou, plán se čte jednou na požadavek.
                $map = isset($values['map']) ? (new MapStore($this->db))->map((int) $values['map']) : null;
                $ids = $map === null ? null : array_keys($this->keyConflicts()->ofMap($map));
                if ($ids === []) {
                    $conditions[] = $value === '1' ? '(1 = 0)' : '(1 = 1)';
                } elseif ($ids !== null) {
                    $conditions[] = 'e.`id` ' . ($value === '1' ? 'IN' : 'NOT IN') . ' %in';
                    $params[] = $ids;
                }
            }
        }
        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains(
                ['e.`source_key`', 'e.`source_label`', 'e.`target_ref`'],
                $search,
            );
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }

        $sql = self::SELECT . ($conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '')
            . ' ORDER BY s.`code`, m.`id`, e.`source_key`';
        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->withTargetLabels($this->db->fetchAll($sql, ...$params));
    }

    /** Hodnoty filtru Potřeba (#225 D9). */
    public const string NEED_NEEDED = 'needed';
    public const string NEED_PROPOSED = 'proposed';
    public const string NEED_TO_CHOOSE = 'toChoose';
    public const string NEED_OTHER = 'other';

    /**
     * Podmínka filtru Potřeba (#225 D9): položky, které rozsah převodu
     * potřebuje nebo aspoň nabízí („Potřebné“, `need > 0`), z nich ty bez
     * platného rozhodnutí, které návrh mají („S návrhem“) nebo nemají
     * („K výběru“ — {@see PendingEntries::offeredCondition()}), a položky,
     * které rozsah nepotřebuje („Ostatní“). Ptá se „má se to nabídnout?“,
     * ne „čeká na to převod?“ — to je filtr „K rozhodnutí“. Neznámá
     * hodnota nefiltruje.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function needCondition(string $value): array
    {
        $need = 'e.`' . NeededEntries::COLUMN . '`';
        if ($value === self::NEED_NEEDED) {
            return [$need . ' > %i', [NeededEntries::NONE]];
        }
        if ($value === self::NEED_OTHER) {
            return [$need . ' = %i', [NeededEntries::NONE]];
        }
        if ($value !== self::NEED_PROPOSED && $value !== self::NEED_TO_CHOOSE) {
            return ['', []];
        }
        $store = new MapStore($this->db);
        [$offeredSql, $offeredParams] = PendingEntries::offeredCondition(
            'e',
            $store->mapsWithoutCreate($this->plan()),
            $store->requiredCreateInputs($this->connectors()),
        );
        return [
            '(' . $offeredSql . ' AND e.`state` = %s)',
            [...$offeredParams, $value === self::NEED_PROPOSED ? EntryState::Proposed->value : EntryState::Unmapped->value],
        ];
    }

    /**
     * Podmínka filtru „K rozhodnutí“ — položky, které počítá stav oblasti
     * (akce Rozhodnout položky): pravidlo {@see PendingEntries}, mapy, kde
     * schválené „založit“ neplatí, z evidence oblastí, povinné vstupy
     * založení z definic map konektoru (D127). Mapa, která se nepřevádí,
     * rozhodnutí nepotřebuje.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function pendingCondition(): array
    {
        $store = new MapStore($this->db);
        [$sql, $params] = PendingEntries::condition(
            'e',
            $store->mapsWithoutCreate($this->plan()),
            $store->requiredCreateInputs($this->connectors()),
        );
        return ['(' . $sql . ' AND m.`policy` <> %s)', [...$params, MapPolicy::Skip->value]];
    }

    /**
     * Podmínka filtru „Cíl neexistuje“ (#195 D154): schválené „zmapovat“
     * na cíl, který v cílové tabulce není — pravidlo
     * {@see TargetTables::targetMissingCondition()} pro každou cílovou
     * tabulku map (jen mapy zvolené filtrem Mapa), spojené `OR`.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function targetMissingCondition(?int $mapId): array
    {
        $tables = $this->db->fetchAll(
            'SELECT DISTINCT `target_table` FROM `' . MapStore::MAPS . '`' . ($mapId === null ? '' : ' WHERE `id` = %i'),
            ...($mapId === null ? [] : [$mapId]),
        );
        $parts = [];
        $params = [];
        foreach ($tables as $row) {
            $table = (string) $row['target_table'];
            [$sql, $args] = $this->targets()->targetMissingCondition($table, 'e');
            $parts[] = '(m.`target_table` = %s AND ' . $sql . ')';
            $params = [...$params, $table, ...$args];
        }
        return $parts === [] ? ['(1 = 0)', []] : ['(' . implode(' OR ', $parts) . ')', $params];
    }

    public function renderRow(array $rowData): array
    {
        $stats = self::stats($rowData);
        $stateStyle = $this->enumStyle(self::STATES, (string) $rowData['state']);

        $t2 = [['text' => (string) $rowData['source_key'], 'class' => 'muted'], $this->stateSpan($rowData)];
        if (!empty($rowData['target_missing'])) {
            $t2[] = $this->targetMissingSpan();
        }
        if (($rowData['conflict'] ?? null) !== null) {
            $t2[] = $this->conflictSpan();
        }
        $decision = $this->decisionText($rowData);
        if ($decision !== '') {
            $t2[] = ['text' => $decision];
        }
        if ((int) ($rowData['present'] ?? 1) === 0) {
            $t2[] = ['text' => $this->text('entry.absent', 'not in the snapshot'), 'class' => 'muted'];
        }
        $need = $this->needSpan($rowData);
        if ($need !== null) {
            $t2[] = $need;
        }
        if (is_string($rowData['inputs_text'] ?? null)) {
            $t2[] = ['text' => $rowData['inputs_text'], 'class' => 'muted'];
        }
        if ($this->missingInputs($rowData) !== []) {
            $t2[] = ['text' => $this->text('entry.inputMissing', 'input missing'), 'class' => 'warning'];
        }

        $t3 = [$this->mapName((string) $rowData['source_kind'], (string) $rowData['map_id'])];
        $t3[] = $this->text('entry.usedTimes', 'Used: {count}', ['count' => $stats->count]);
        $reason = $this->reason($rowData, $stats);
        if ($reason !== '') {
            $t3[] = $reason;
        }

        return [
            'id'         => (int) $rowData['id'],
            't1'         => $this->title($rowData),
            'i1'         => $this->formatDate($stats->lastUse ?? $stats->lastUseTotal),
            't2'         => $t2,
            't3'         => implode(' • ', $t3),
            'stateStyle' => $stateStyle,
        ];
    }

    public function getGridColumns(): ?array
    {
        return [
            ['id' => 'key', 'label' => $this->columnLabel('source_key', 'Source key'), 'width' => 120],
            ['id' => 'label', 'label' => $this->columnLabel('source_label', 'Source label'), 'grow' => true],
            ['id' => 'count', 'label' => $this->text('column.count', 'Uses'), 'width' => 70, 'align' => 'right'],
            ['id' => 'used_by', 'label' => $this->columnLabel(NeededEntries::COUNT_COLUMN, 'Used by'), 'width' => 90, 'align' => 'right'],
            ['id' => 'amount', 'label' => $this->text('column.amount', 'Turnover'), 'width' => 120, 'align' => 'right'],
            ['id' => 'last_use', 'label' => $this->text('column.lastUse', 'Last use'), 'width' => 100],
            ['id' => 'action', 'label' => $this->columnLabel('action', 'Action'), 'width' => 130],
            ['id' => 'target', 'label' => $this->columnLabel('target_ref', 'Target'), 'grow' => true],
            ['id' => 'state', 'label' => $this->columnLabel('state', 'State'), 'width' => 110],
            ['id' => 'proposer', 'label' => $this->columnLabel('proposed_by', 'Proposed by'), 'width' => 130],
            ['id' => 'reason', 'label' => $this->columnLabel('reason', 'Reason'), 'grow' => true],
        ];
    }

    public function getDefaultLayout(): string
    {
        return 'grid';
    }

    public function renderGridRow(array $rowData): array
    {
        $stats = self::stats($rowData);
        $label = [['text' => $this->title($rowData)]];
        if ((int) ($rowData['present'] ?? 1) === 0) {
            $label[] = ['text' => $this->text('entry.absent', 'not in the snapshot'), 'class' => 'muted'];
        }
        $need = $this->needSpan($rowData);
        if ($need !== null) {
            $label[] = $need;
        }
        if ($this->missingInputs($rowData) !== []) {
            $label[] = ['text' => $this->text('entry.inputMissing', 'input missing'), 'class' => 'warning'];
        }

        // Vstupy založení u cíle — doplnil je člověk a vzniknou s ním.
        $target = $this->targetSpans($rowData);
        if (is_string($rowData['inputs_text'] ?? null)) {
            $target[] = ['text' => $rowData['inputs_text'], 'class' => 'muted'];
        }

        return [
            'id'         => (int) $rowData['id'],
            'stateStyle' => $this->enumStyle(self::STATES, (string) $rowData['state']),
            'cells'      => [
                'key'      => ['text' => (string) $rowData['source_key'], 'class' => 'primary'],
                'label'    => $label,
                'count'    => $this->count($stats->count),
                'used_by'  => isset($rowData[NeededEntries::COUNT_COLUMN]) ? $this->count((int) $rowData[NeededEntries::COUNT_COLUMN]) : null,
                'amount'   => $stats->amount === null ? null : ['text' => $this->money($stats->amount), 'class' => 'amount'],
                'last_use' => $this->formatDate($stats->lastUse ?? $stats->lastUseTotal),
                'action'   => $this->enumLabel(self::ACTIONS, $rowData['action'] ?? null),
                'target'   => $this->targetChoice($rowData) ?? $target,
                'state'    => match (true) {
                    !empty($rowData['target_missing']) => [$this->stateSpan($rowData), $this->targetMissingSpan()],
                    ($rowData['conflict'] ?? null) !== null => [$this->stateSpan($rowData), $this->conflictSpan()],
                    default => $this->stateSpan($rowData),
                },
                'proposer' => $this->enumLabel(self::PROPOSERS, $rowData['proposed_by'] ?? null),
                'reason'   => $this->reason($rowData, $stats),
            ],
        ];
    }

    /**
     * Řádek po výběru cíle v buňce — bez ohledu na filtry seznamu, aby
     * rozhodnutá položka z filtru „K výběru“ nezmizela pod rukama.
     */
    public function gridRecord(int $id): ?array
    {
        return $this->loadDetailRecord($id);
    }

    /**
     * Buňka sloupce Cíl jako výběr z cílové tabulky (#225 D9); `null` =
     * položka výběr nemá, nebo ho uživatel dostat nesmí — buňka je text.
     *
     * @param array<string, mixed> $row
     * @return array{choice: array<string, mixed>}|null
     */
    private function targetChoice(array $row): ?array
    {
        $area = $this->plan()->area((string) ($row['area'] ?? ''));
        if ($area === null || !TargetChoices::offered($area, $row, $this->readOnlyReason((int) $row['map']) !== null)) {
            return null;
        }
        $candidate = $row['same_code_candidate'] ?? null;
        $id = isset($row['target_id']) ? (int) $row['target_id'] : null;
        // Cíl, který v cílové tabulce není (#195 D154), výběr pojmenuje — vybrat jde jiný.
        $ref = trim((string) ($row['target_ref'] ?? ''));
        $placeholder = $id === null && $ref !== ''
            ? $this->text('target.missing', '{target} — not in the data source', ['target' => $ref])
            : $this->text('entry.chooseTarget', 'Choose the target');
        return $this->choiceCell(
            (int) $row['id'],
            ChooseTargetAction::ID,
            ChooseTargetAction::FIELD,
            TargetChoices::lookup($area, $this->targets(), (string) $row['target_table'], is_string($candidate) && $candidate !== '' ? $candidate : null),
            $id,
            $id === null ? null : ['primary' => (string) ($row['target_label'] ?? $ref)],
            $placeholder,
        );
    }

    /**
     * Otevřít a odkaz zpět na stránku Převod dat (#225 D9) — položky se
     * rozhodují z jejích kroků.
     */
    public function getToolbarActions(?array $selectedRow): array
    {
        return [
            ...parent::getToolbarActions($selectedRow),
            [
                'id'      => 'openConversion',
                'label'   => $this->text('action.backToPage', 'Data conversion'),
                'variant' => 'secondary',
                'kind'    => 'open_page',
                'target'  => ['pageId' => ConversionPage::PAGE_ID],
            ],
        ];
    }

    public function getFilters(): array
    {
        $maps = [];
        foreach ($this->db->fetchAll(
            'SELECT m.`id`, m.`map_id`, s.`code`, s.`source_kind` FROM `' . MapStore::MAPS . '` m'
            . ' JOIN `' . RawRegistry::SOURCES . '` s ON s.`id` = m.`source` ORDER BY s.`code`, m.`id`',
        ) as $row) {
            $maps[] = [
                'value' => (int) $row['id'],
                'label' => $this->mapName((string) $row['source_kind'], (string) $row['map_id']) . ' · ' . $row['code'],
            ];
        }
        return [
            ['id' => 'map', 'label' => $this->columnLabel('map', 'Map'), 'type' => 'select', 'keyword' => 'map', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $maps],
            ['id' => 'pending', 'label' => $this->text('filter.pending', 'To decide'), 'type' => 'select', 'keyword' => 'pending', 'options' => $this->yesNoOptions()],
            // Potřeba se počítá z vybraného rozsahu — bez něj je potřebné všechno
            // a filtr se nenabízí; platí jen z odkazu (Rozhodnout účty).
            ['id' => 'need', 'label' => $this->columnLabel(NeededEntries::COLUMN, 'Need'), 'type' => 'select', 'keyword' => 'need', 'placement' => $this->needPlacement(), 'options' => [
                ['value' => self::NEED_NEEDED, 'label' => $this->text('need.needed', 'Needed')],
                ['value' => self::NEED_PROPOSED, 'label' => $this->text('need.proposed', 'With a proposal')],
                ['value' => self::NEED_TO_CHOOSE, 'label' => $this->text('need.toChoose', 'To choose')],
                ['value' => self::NEED_OTHER, 'label' => $this->text('need.other', 'Others')],
            ]],
            ['id' => 'targetMissing', 'label' => $this->text('filter.targetMissing', 'Target missing'), 'type' => 'select', 'keyword' => 'missing-target', 'options' => $this->yesNoOptions()],
            // Konflikt plánu převodu (#225 D12) — jen z odkazu oblasti (akce Konflikty), s jednou mapou.
            ['id' => 'conflict', 'label' => $this->text('filter.conflict', 'Conflict'), 'type' => 'select', 'placement' => ViewerFilter::PLACEMENT_HIDDEN, 'options' => $this->yesNoOptions()],
            ['id' => 'state', 'label' => $this->columnLabel('state', 'State'), 'type' => 'select', 'keyword' => 'state', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $this->enumOptions(self::STATES)],
            ['id' => 'action', 'label' => $this->columnLabel('action', 'Action'), 'type' => 'select', 'keyword' => 'action', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $this->enumOptions(self::ACTIONS)],
            ['id' => 'proposed_by', 'label' => $this->columnLabel('proposed_by', 'Proposed by'), 'type' => 'select', 'keyword' => 'proposed-by', 'options' => $this->enumOptions(self::PROPOSERS)],
            ['id' => 'used_in_period', 'label' => $this->columnLabel('used_in_period', 'Used in the period'), 'type' => 'select', 'keyword' => 'used', 'options' => $this->yesNoOptions()],
            ['id' => 'present', 'label' => $this->columnLabel('present', 'In the snapshot'), 'type' => 'select', 'keyword' => 'present', 'options' => $this->yesNoOptions()],
        ];
    }

    /** Filtr Potřeba se nabízí jen s vybraným rozsahem; bez něj platí jen z odkazu. */
    private function needPlacement(): string
    {
        return $this->scopeChosen() ? ViewerFilter::PLACEMENT_MORE : ViewerFilter::PLACEMENT_HIDDEN;
    }

    /** Má některý zdroj převodu vybraný rozsah? */
    private function scopeChosen(): bool
    {
        foreach ($this->db->fetchAll('SELECT `scope` FROM `' . RawRegistry::SOURCES . '` WHERE `scope` IS NOT NULL') as $row) {
            if (SourceScope::decode($row['scope']) !== null) {
                return true;
            }
        }
        return false;
    }

    /**
     * Štítek položky ve snímku bez rozhodnutí, na kterou převod nečeká
     * (#225 D4) — potřebná a rozhodnutá položka štítek nemá.
     *
     * @param array<string, mixed> $row
     * @return array{text: string, class: string}|null
     */
    private function needSpan(array $row): ?array
    {
        $need = NeededEntries::of($row);
        if ($need === NeededEntries::NEEDED || !PendingEntries::isOpen($row, true)) {
            return null;
        }
        return [
            'text'  => $need === NeededEntries::OPTIONAL
                ? $this->text('entry.needOptional', 'the conversion does not wait for it')
                : $this->text('entry.needNone', 'not needed'),
            'class' => 'muted',
        ];
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        $row = $this->db->fetchRow(self::SELECT . ' WHERE e.`id` = %i', $recordId);
        return $row === null ? null : $this->withTargetLabels([$row])[0];
    }

    protected function detailHeader(array $record): DetailHeader
    {
        $title = $this->title($record);
        $key = (string) $record['source_key'];
        return new DetailHeader($title, $title !== $key ? $key : null);
    }

    protected function detailBadges(array $record): array
    {
        $state = (string) $record['state'];
        $badges = [['label' => $this->enumLabel(self::STATES, $state), 'style' => $this->enumStyle(self::STATES, $state)]];
        if ($this->missingInputs($record) !== []) {
            $badges[] = ['label' => $this->text('badge.inputMissing', 'Input missing'), 'style' => 'warning'];
        }
        if (!empty($record['target_missing'])) {
            $badges[] = ['label' => $this->text('badge.targetMissing', 'Target missing'), 'style' => 'danger'];
        }
        if (($record['conflict'] ?? null) !== null) {
            $badges[] = ['label' => $this->text('badge.conflict', 'Conflict'), 'style' => 'danger'];
        }
        return $badges;
    }

    protected function detailTabs(array $record): array
    {
        $stats = self::stats($record);

        $decision = [];
        $this->addItem($decision, $this->columnLabel('action', 'Action'), $this->enumLabel(self::ACTIONS, $record['action'] ?? null));
        $target = trim((string) ($record['target_ref'] ?? ''));
        if ($target !== '') {
            $this->addItem(
                $decision,
                $this->columnLabel('target_ref', 'Target'),
                $record['target_label'] ?? $this->text('target.missing', '{target} — not in the data source', ['target' => $target]),
            );
        } elseif (self::approvedCreate($record)) {
            $this->addItem($decision, $this->columnLabel('target_ref', 'Target'), $record['target_label'] ?? $record['target_pending'] ?? null);
        }
        // Potřeba říká něco jen u položky, na kterou převod nečeká (#225 D4).
        $need = NeededEntries::of($record);
        if ($need !== NeededEntries::NEEDED) {
            $this->addItem($decision, $this->columnLabel(NeededEntries::COLUMN, 'Need'), $need === NeededEntries::OPTIONAL
                ? $this->text('need.1', 'Offered — the conversion does not wait for it')
                : $this->text('need.0', 'Not needed by the scope of the conversion'));
        }
        // Klíč od člověka (řešení konfliktu, #225 D12) a konflikt, který plán položce hlásí.
        $this->addItem($decision, $this->columnLabel(MapStore::CREATE_KEY, 'Key of the new record'), MapStore::createKeyOf($record));
        if (($record['conflict'] ?? null) instanceof AreaDiffItem) {
            $this->addItem($decision, $this->text('badge.conflict', 'Conflict'), ConvertTelling::conflict($this->config, $record['conflict'], $this->tables, (string) $record['target_table']));
        }
        $this->addItem($decision, $this->columnLabel('proposed_by', 'Proposed by'), $this->enumLabel(self::PROPOSERS, $record['proposed_by'] ?? null));
        $this->addItem($decision, $this->columnLabel('reason', 'Reason'), $this->reason($record, $stats));
        $approver = trim((string) ($record['approver_name'] ?? '')) ?: trim((string) ($record['approver_login'] ?? ''));
        $this->addItem($decision, $this->columnLabel('approved_by', 'Approved by'), $approver);
        $this->addItem($decision, $this->columnLabel('approved_at', 'Approved at'), $this->formatDateTime($record['approved_at'] ?? null));

        $period = [];
        $this->addItem($period, $this->text('column.count', 'Uses'), $this->count($stats->count));
        $this->addItem($period, $this->text('column.amount', 'Turnover'), $stats->amount === null ? null : $this->money($stats->amount));
        $this->addItem($period, $this->text('stats.firstUse', 'First use'), $this->formatDate($stats->firstUse));
        $this->addItem($period, $this->text('column.lastUse', 'Last use'), $this->formatDate($stats->lastUse));

        $history = [];
        $this->addItem($history, $this->text('column.count', 'Uses'), $this->count($stats->countTotal));
        $this->addItem($history, $this->text('column.lastUse', 'Last use'), $this->formatDate($stats->lastUseTotal));
        $this->addItem($history, $this->columnLabel('present', 'In the snapshot'), $this->yesNoText((int) ($record['present'] ?? 1) === 1));

        $map = [];
        $this->addItem($map, $this->columnLabel('map', 'Map'), $this->mapName((string) $record['source_kind'], (string) $record['map_id']));
        $areaId = trim((string) ($record['area'] ?? ''));
        if ($areaId !== '') {
            $this->addItem($map, $this->columnLabel('area', 'Area', MapStore::MAPS), $this->areaName($areaId));
        }
        $this->addItem($map, $this->columnLabel('source', 'Import source', MapStore::MAPS), (string) $record['source_code']);
        $this->addItem($map, $this->columnLabel('target_table', 'Target table', MapStore::MAPS), $this->tableName((string) $record['target_table']));

        // Co konektor dodal pro založení v cíli: na co hodnoty odkazují (D103),
        // závislé záznamy po tabulkách, nebo důvod, proč záznam založit nejde
        // (etapa 3b). Před tím vstupy, které při „založit“ doplňuje člověk (D127).
        $create = [];
        foreach ($this->inputItems($record) as [$label, $value]) {
            $this->addItem($create, $label, $value);
        }
        foreach ($this->referenceItems($record) as [$label, $value]) {
            $this->addItem($create, $label, $value);
        }
        foreach (self::json($record['create_children'] ?? null) as $table => $rows) {
            $this->addItem($create, $this->tableName((string) $table), $this->count(is_array($rows) ? count($rows) : 0));
        }
        if (!empty($record['create_archived'])) {
            // Zdroj vede hodnotu v archivu — Převést ji tam založí i drží (D142).
            $this->addItem(
                $create,
                $this->columnLabel('create_archived', 'Created in the archive'),
                $this->text('create.archived', 'Archived in the source — the conversion creates the record in the archive'),
            );
        }
        $this->addItem($create, $this->columnLabel('create_blocked', 'Why the record cannot be created'), trim((string) ($record['create_blocked'] ?? '')));

        $overview = $this->propertiesTab([
            ['title' => $this->text('group.decision', 'Decision'), 'items' => $decision],
            ['title' => $this->text('group.create', 'Creating in the data source'), 'items' => $create],
            ['title' => $this->text('group.period', 'Use in the converted period'), 'items' => $period],
            ['title' => $this->text('group.history', 'Whole history'), 'items' => $history],
            ['title' => $this->text('group.map', 'Map'), 'items' => $map],
        ]);
        $readOnly = $this->readOnlyNotice((int) $record['map'], $areaId);
        if ($readOnly !== null) {
            $overview['content'] = ['type' => 'composite', 'blocks' => [$readOnly, $overview['content']]];
        }
        return [$overview];
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    /**
     * Doplní řádkům popisek cílového záznamu (`target_label`) — jeden dotaz
     * na cílovou tabulku za stránku a jeden na řádky, které převodník
     * založil ze schválených „založit“ (podle původu záznamu, D68). Schválené
     * „založit“ bez řádku dostane `target_pending` — záznam teprve vznikne.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withTargetLabels(array $rows): array
    {
        $refs = [];
        $creates = [];
        foreach ($rows as $row) {
            $ref = trim((string) ($row['target_ref'] ?? ''));
            if ($ref !== '') {
                $refs[(string) $row['target_table']][] = $ref;
            } elseif (self::approvedCreate($row)) {
                $creates[(string) $row['target_table']][(string) $row['source_kind']][] = (string) $row['source_key'];
            }
        }
        $language = $this->language ?? 'en';
        $labels = [];
        $targetIds = [];
        foreach ($refs as $table => $tableRefs) {
            $labels[$table] = $this->targets()->labels($table, array_values(array_unique($tableRefs)), $language);
            // Výběr v řádku nese id cíle (#225 D9).
            $targetIds[$table] = $this->targets()->ids($table, array_values(array_unique($tableRefs)));
        }
        $converted = [];
        foreach ($creates as $table => $kinds) {
            foreach ($kinds as $kind => $sourceKeys) {
                $converted[$table][$kind] = $this->targets()->lineageRows($table, $kind, $sourceKeys, $language);
            }
        }
        // Schválené „zmapovat“ bez cíle (#195 D154) — jeden dotaz na cílovou
        // tabulku týmž pravidlem jako plán oblasti a filtr; popisek cíle
        // (`labels()`) by nejednoznačný klíč nepoznal.
        $missing = [];
        foreach ($this->approvedMapIds($rows) as $table => $ids) {
            [$sql, $args] = $this->targets()->targetMissingCondition($table, 'e');
            foreach ($this->db->fetchAll('SELECT e.`id` FROM `' . MapStore::ENTRIES . '` e WHERE e.`id` IN %in AND ' . $sql, $ids, ...$args) as $hit) {
                $missing[(int) $hit['id']] = true;
            }
        }
        $conflicts = $this->conflictsOf($rows);
        foreach ($rows as &$row) {
            $table = (string) $row['target_table'];
            $row['conflict'] = $conflicts[(int) $row['id']] ?? null;
            $row['target_label'] = $labels[$table][trim((string) ($row['target_ref'] ?? ''))] ?? null;
            $row['target_id'] = $targetIds[$table][trim((string) ($row['target_ref'] ?? ''))] ?? null;
            $row['target_missing'] = isset($missing[(int) $row['id']]);
            if (self::approvedCreate($row)) {
                $target = $converted[$table][(string) $row['source_kind']][(string) $row['source_key']] ?? null;
                $row['target_label'] = $target['label'] ?? null;
                $row['target_pending'] = $target === null ? $this->pendingTarget($row) : null;
            }
        }
        unset($row);
        return $this->withInputTexts($rows);
    }

    /**
     * Doplní řádkům vyplněné vstupy založení jedním textem (`inputs_text`,
     * #185 D127): „Měna: Euro · Účet: 221 …“ — enum názvem z číselníku
     * sloupce, odkaz popiskem záznamu (jeden dotaz na odkazovanou tabulku
     * za stránku), bez záznamu klíčem.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withInputTexts(array $rows): array
    {
        $inputs = [];
        $refs = [];
        foreach ($rows as $index => $row) {
            $stored = CreateInputs::stored($row);
            $table = $this->tables[(string) $row['target_table']] ?? null;
            $definition = $stored === [] || $table === null
                ? null
                : $this->connectors()->map((string) $row['source_kind'], (string) $row['map_id']);
            foreach ($definition?->createInputs ?? [] as $input) {
                $value = $stored[$input->column] ?? null;
                $column = CreateInputRules::column($table, $input->column);
                $kind = CreateInputs::kindOf($definition, $table, $this->tables, $input->column);
                if ($value === null || $column === null || $kind === null) {
                    continue;
                }
                $reference = $kind === CreateInputRules::KIND_REFERENCE ? (string) $column->reference : null;
                $inputs[$index][] = [$input->column, $value, $reference];
                if ($reference !== null) {
                    $refs[$reference][] = $value;
                }
            }
        }
        $language = $this->language ?? 'en';
        $labels = [];
        foreach ($refs as $table => $values) {
            $labels[$table] = $this->targets()->labels($table, array_values(array_unique($values)), $language);
        }
        foreach ($inputs as $index => $list) {
            $table = (string) $rows[$index]['target_table'];
            $parts = [];
            foreach ($list as [$column, $value, $reference]) {
                $text = $reference !== null
                    ? ($labels[$reference][$value] ?? $value)
                    : (string) (CreateInputs::enumOptions($this->tables[$table], $column, $this->config)[$value]['name'] ?? $value);
                $parts[] = ConvertTelling::columnName($this->tables, $table, $column) . ': ' . $text;
            }
            $rows[$index]['inputs_text'] = implode(' · ', $parts);
        }
        return $rows;
    }

    /**
     * Odkazy v hodnotách položky (`create_values`, #185 D103): sloupec
     * a na co odkazuje — vyřešený odkaz popiskem cílového záznamu,
     * nevyřešený důvodem, „založit“ odkazované položky bez řádku klíčem
     * s dovětkem „(založí se)“, odkaz do volitelné oblasti, která se
     * nepřevádí, dovětkem o prázdné hodnotě (D159). Vyhodnocuje je táž
     * služba jako plán převodu, tady bez ohledu na rozhodnutí položky.
     *
     * @param array<string, mixed> $record
     * @return list<array{0: string, 1: string}> název sloupce a cíl
     */
    private function referenceItems(array $record): array
    {
        $values = self::json($record['create_values'] ?? null);
        $table = (string) $record['target_table'];
        $known = [];
        foreach (($this->tables[$table] ?? null)?->columns ?? [] as $column) {
            $known[$column->id] = true;
        }
        // Sloupec, který tabulka ve zdroji dat nemá, převod vynechává.
        $references = array_intersect_key(ValueReferences::referencesIn($values), $known);
        if ($references === []) {
            return [];
        }
        $service = ValueReferences::forTables($this->db, $this->tables, $this->config);
        $sourceKey = (string) $record['source_key'];
        [$resolved, $unresolved] = $service->resolve(
            [['source_key' => $sourceKey, 'create_values' => array_intersect_key($values, $known), 'create_children' => null]],
            $table,
            [],
            (int) $record['source_id'],
            (string) $record['source_kind'],
            onlyApprovedCreates: false,
            plan: $this->plan(),
        );
        $open = [];
        foreach ($unresolved[$sourceKey]['values'] ?? [] as $reference) {
            $open[$reference->column] = $reference;
        }
        $tables = $service->referenceColumns($table);
        $language = $this->language ?? 'en';

        $items = [];
        foreach ($references as $column => $reference) {
            $problem = $open[$column] ?? null;
            if ($problem !== null) {
                $target = $problem->reason === UnresolvedReference::NOT_CREATED
                    ? $this->text('target.willBeCreated', '{target} (will be created)', ['target' => (string) $reference->key])
                    : ConvertTelling::unresolvedReason($this->config, $problem, $this->plan(), $this->tables);
            } elseif (($resolved[0]['create_values'][$column] ?? null) === null) {
                // Volitelná oblast, která se nepřevádí — hodnota zůstane prázdná (D159).
                $target = $this->text('target.emptyNotConverted', '{target} — not converted, the value stays empty', ['target' => $reference->isMap() ? (string) $reference->key : $reference->describe()]);
            } else {
                $id = (int) ($resolved[0]['create_values'][$column] ?? 0);
                $key = $service->keyOf($tables[$column] ?? '', $id);
                $target = $key === null
                    ? $reference->describe()
                    : ($this->targets()->labels($tables[$column], ['@' . $key], $language)['@' . $key] ?? $key);
            }
            $items[] = [ConvertTelling::columnName($this->tables, $table, $column), $target];
        }
        return $items;
    }

    /**
     * Povinné vstupy založení, které položce s akcí „založit“ chybí (#185
     * D127) — navržená ji bez nich neschválí hromadné schválení, schválená
     * čeká na rozhodnutí. Bez konektoru vstupy nejsou známé.
     *
     * @param array<string, mixed> $row
     * @return list<string> sloupce
     */
    private function missingInputs(array $row): array
    {
        if ((string) ($row['action'] ?? '') !== EntryAction::Create->value || (int) ($row['present'] ?? 1) === 0) {
            return [];
        }
        $definition = $this->connectors()->map((string) $row['source_kind'], (string) $row['map_id']);
        return $definition === null ? [] : CreateInputs::missing($definition, CreateInputs::stored($row));
    }

    /**
     * Vstupy založení položky pro detail: sloupec a hodnota — enum názvem
     * z číselníku, odkaz popiskem záznamu. Nevyplněný povinný vstup je
     * vidět slovem, nevyplněný nepovinný se nevypisuje.
     *
     * @param array<string, mixed> $record
     * @return list<array{0: string, 1: string}> název sloupce a hodnota
     */
    private function inputItems(array $record): array
    {
        $definition = $this->connectors()->map((string) $record['source_kind'], (string) $record['map_id']);
        $table = $this->tables[(string) $record['target_table']] ?? null;
        if ($definition === null || $table === null || $definition->createInputs === []) {
            return [];
        }
        $stored = CreateInputs::stored($record);
        $create = (string) ($record['action'] ?? '') === EntryAction::Create->value;
        $language = $this->language ?? 'en';

        $items = [];
        foreach ($definition->createInputs as $input) {
            $column = CreateInputRules::column($table, $input->column);
            $kind = CreateInputs::kindOf($definition, $table, $this->tables, $input->column);
            if ($column === null || $kind === null) {
                continue;
            }
            $value = $stored[$input->column] ?? null;
            if ($value === null) {
                $text = $input->required && $create ? $this->text('input.notFilled', 'not filled in') : '';
            } elseif ($kind === CreateInputRules::KIND_REFERENCE) {
                $text = $this->targets()->labels((string) $column->reference, [$value], $language)[$value]
                    ?? $this->text('target.missing', '{target} — not in the data source', ['target' => $value]);
            } else {
                $text = (string) (CreateInputs::enumOptions($table, $input->column, $this->config)[$value]['name'] ?? $value);
            }
            $items[] = [ConvertTelling::columnName($this->tables, (string) $record['target_table'], $input->column), $text];
        }
        return $items;
    }

    /** @return array<mixed> sloupec JSON položky jako pole (prázdné, když hodnotu nemá) */
    private static function json(mixed $value): array
    {
        $value = is_string($value) ? json_decode($value, true) : $value;
        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $row */
    private static function approvedCreate(array $row): bool
    {
        return (string) ($row['state'] ?? '') === EntryState::Approved->value
            && (string) ($row['action'] ?? '') === EntryAction::Create->value;
    }

    /**
     * Cíl schváleného „založit“, který ještě nevznikl: klíč záznamu
     * z hodnot konektoru s dovětkem „(založí se)“.
     *
     * @param array<string, mixed> $row
     */
    private function pendingTarget(array $row): string
    {
        $values = $row['create_values'] ?? null;
        $values = is_string($values) ? json_decode($values, true) : $values;
        $keyColumn = $this->targets()->keyColumn((string) $row['target_table']);
        $key = is_array($values) && $keyColumn !== null ? trim((string) ($values[$keyColumn] ?? '')) : '';
        return $this->text('target.willBeCreated', '{target} (will be created)', ['target' => $key !== '' ? $key : (string) $row['source_key']]);
    }

    /** @param array<string, mixed> $row */
    private function title(array $row): string
    {
        $label = trim((string) ($row['source_label'] ?? ''));
        return $label !== '' ? $label : (string) $row['source_key'];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{text: string, class: string}
     */
    private function stateSpan(array $row): array
    {
        $state = (string) $row['state'];
        return ['text' => $this->enumLabel(self::STATES, $state), 'class' => $this->rowStateClass($this->enumStyle(self::STATES, $state))];
    }

    /** Štítek „Cíl neexistuje“ ve stavu řádku (#195 D154). */
    private function conflictSpan(): array
    {
        return ['text' => $this->text('state.conflict', 'Conflict'), 'class' => 'danger'];
    }

    /**
     * Konflikty, které položkám stránky hlásí plán převodu jejich mapy
     * (#225 D12) — konflikt může mít jen schválené „založit“ ve snímku,
     * takže plán se čte jen pro mapy, které takový řádek na stránce mají,
     * a jednou na požadavek ({@see KeyConflicts}).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, AreaDiffItem> id položky → nález
     */
    private function conflictsOf(array $rows): array
    {
        $maps = [];
        foreach ($rows as $row) {
            if (self::approvedCreate($row) && (int) ($row['present'] ?? 1) === 1) {
                $maps[(int) $row['map']] = true;
            }
        }
        $found = [];
        $store = new MapStore($this->db);
        foreach (array_keys($maps) as $mapId) {
            $map = $store->map($mapId);
            if ($map !== null) {
                $found += $this->keyConflicts()->ofMap($map);
            }
        }
        return $found;
    }

    private function keyConflicts(): KeyConflicts
    {
        return $this->keyConflicts ??= new KeyConflicts($this->db, $this->targets(), $this->plan(), $this->connectors(), $this->config);
    }

    private function targetMissingSpan(): array
    {
        return ['text' => $this->text('state.targetMissing', 'Target missing'), 'class' => 'danger'];
    }

    /**
     * Id schválených „zmapovat“ po cílových tabulkách — jen ty má smysl
     * ptát se na existenci cíle.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, list<int>> cílová tabulka → id položek
     */
    private static function approvedMapIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ((string) $row['state'] === EntryState::Approved->value && (string) ($row['action'] ?? '') === EntryAction::Map->value) {
                $ids[(string) $row['target_table']][] = (int) $row['id'];
            }
        }
        return $ids;
    }

    /**
     * Cíl položky: popisek cílového záznamu; reference, kterou cílová
     * tabulka nezná, je vidět červeně.
     *
     * @param array<string, mixed> $row
     * @return list<array{text: string, class?: string}>|null
     */
    private function targetSpans(array $row): ?array
    {
        $target = trim((string) ($row['target_ref'] ?? ''));
        if ($target === '') {
            // Schválené „založit“: řádek z cíle, nebo klíč s dovětkem „(založí se)“.
            $created = $row['target_label'] ?? null;
            $pending = $row['target_pending'] ?? null;
            return match (true) {
                is_string($created) => [['text' => $created]],
                is_string($pending) => [['text' => $pending, 'class' => 'muted']],
                default => null,
            };
        }
        return isset($row['target_label'])
            ? [['text' => (string) $row['target_label']]]
            : [['text' => $target, 'class' => 'danger']];
    }

    /** Akce s cílem jedním textem — pro řádek seznamu. */
    private function decisionText(array $row): string
    {
        $action = $this->enumLabel(self::ACTIONS, $row['action'] ?? null);
        $target = trim((string) ($row['target_label'] ?? $row['target_pending'] ?? $row['target_ref'] ?? ''));
        return $target !== '' ? $action . ': ' . $target : $action;
    }

    /**
     * Důvod návrhu: u heuristik složený z druhu návrhu a statistiky, jinak
     * uložený text.
     *
     * @param array<string, mixed> $row
     */
    private function reason(array $row, SourceStats $stats): string
    {
        if ((string) ($row['state'] ?? '') === EntryState::Unmapped->value) {
            $choice = $this->filledInDiffersReason($row) ?? $this->prefixChoiceReason($row);
            if ($choice !== null) {
                return $choice;
            }
        }
        return match (EntryProposer::tryFrom((string) ($row['proposed_by'] ?? ''))) {
            EntryProposer::Unused => $stats->lastUseTotal !== null
                ? $this->text('reason.unusedSince', 'Unused in the converted period (last used {date})', ['date' => (string) $this->formatDate($stats->lastUseTotal)])
                : $this->text('reason.neverUsed', 'Never used in the source'),
            EntryProposer::SameCode => $this->text('reason.sameCode', 'Same code in the target'),
            EntryProposer::SamePrefix => $this->samePrefixReason($row),
            EntryProposer::FilledIn => $this->text('reason.filledIn', 'Filled in at the items that refer to it'),
            EntryProposer::Create => $this->text('reason.create', 'Missing in the target — to be created from the source'),
            default => trim((string) ($row['reason'] ?? '')),
        };
    }

    /**
     * Důvod návrhu „jediný záznam pod předponou“ (#225 D5) — předponu dává
     * pravidlo oblasti mapy a kandidát položky („Jediný účet pod 518“).
     *
     * @param array<string, mixed> $row
     */
    private function samePrefixReason(array $row): string
    {
        $length = $this->plan()->area((string) ($row['area'] ?? ''))?->proposeByPrefix?->length;
        $candidate = (string) ($row['same_code_candidate'] ?? '');
        return $length === null || $candidate === ''
            ? $this->text('reason.samePrefixPlain', 'The only account under the same synthetic account')
            : $this->text('reason.samePrefix', 'The only account under {prefix}', ['prefix' => mb_substr($candidate, 0, $length)]);
    }

    /**
     * Důvod u položky bez návrhu, jejíž odkazující záznamy mají vyplněné
     * **různé** hodnoty (#225 D15) — návrh „doplněno u položek“ proto
     * nevznikl. `null` = mapa pravidlo nemá, ještě platí, nebo se hodnoty
     * neliší. Počítá viewer jedním načtením na mapu; do `reason` se neukládá.
     *
     * @param array<string, mixed> $row
     */
    private function filledInDiffersReason(array $row): ?string
    {
        if ((int) ($row['present'] ?? 1) !== 1 || trim((string) ($row['area'] ?? '')) === '') {
            return null;
        }
        $mapId = (int) $row['map'];
        if (!isset($this->filledIn[$mapId])) {
            $this->areaModes ??= AreaStore::modesOf((new AreaStore($this->db))->rows());
            $modes = $this->areaModes;
            $this->filledIn[$mapId] = FilledInProposals::load(
                $this->db,
                $this->targets(),
                $this->plan(),
                static fn (string $areaId): AreaMode => $modes[$areaId] ?? AreaMode::Undecided,
                ['id' => $mapId, 'source' => (int) $row['source_id'], 'map_id' => (string) $row['map_id'], 'area' => (string) $row['area'], 'target_table' => (string) $row['target_table']],
                (string) $row['source_kind'],
                $this->config,
            );
        }
        $keys = $this->filledIn[$mapId]->keysFor((string) $row['source_key']);
        return count($keys) < 2
            ? null
            : $this->text('reason.filledInDiffers', 'The items have different accounts: {keys}', ['keys' => implode(', ', $keys)]);
    }

    /**
     * Důvod u položky bez návrhu v mapě s návrhem podle předpony (#225 D9):
     * z kolika záznamů pod předponou se vybírá („Vyber z 3 účtů pod 518“).
     * `null` = mapa pravidlo nemá, nebo pod předponou nic není.
     *
     * @param array<string, mixed> $row
     */
    private function prefixChoiceReason(array $row): ?string
    {
        $area = $this->plan()->area((string) ($row['area'] ?? ''));
        if ($area?->proposeByPrefix === null || (int) ($row['present'] ?? 1) !== 1) {
            return null;
        }
        $mapId = (int) $row['map'];
        if (!isset($this->prefixes[$mapId])) {
            $this->areaModes ??= AreaStore::modesOf((new AreaStore($this->db))->rows());
            $this->prefixes[$mapId] = PrefixProposals::load(
                $this->targets(),
                $area,
                $this->areaModes[$area->id] ?? AreaMode::Undecided,
                (string) $row['target_table'],
                (string) $row['source_kind'],
                $this->config,
            );
        }
        $candidate = $row['same_code_candidate'] ?? null;
        $choice = $this->prefixes[$mapId]->choiceFor(is_string($candidate) ? $candidate : null, (string) $row['source_key']);
        return $choice['count'] < 2
            ? null
            : $this->text('reason.choosePrefix', 'Choose from {count} accounts under {prefix}', ['count' => $choice['count'], 'prefix' => $choice['prefix']]);
    }

    /** @param array<string, mixed> $row */
    private static function stats(array $row): SourceStats
    {
        $raw = $row['stats'] ?? null;
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
        return SourceStats::fromArray(is_array($decoded) ? $decoded : []);
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }
}
