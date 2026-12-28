<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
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
 */
class MapEntriesViewer extends ImportsViewerBase
{
    private const string STATES = 'imports.core.entryStates';
    private const string ACTIONS = 'imports.core.entryActions';
    private const string PROPOSERS = 'imports.core.entryProposers';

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
                $conditions[] = 'e.`' . NeededEntries::COLUMN . '` = %i';
                $params[] = (int) $value;
            } elseif ($id === 'pending') {
                [$pendingSql, $pendingParams] = $this->pendingCondition();
                $conditions[] = $value === '1' ? $pendingSql : 'NOT ' . $pendingSql;
                $params = array_merge($params, $pendingParams);
            } elseif ($id === 'targetMissing') {
                [$missingSql, $missingParams] = $this->targetMissingCondition(isset($values['map']) ? (int) $values['map'] : null);
                $conditions[] = $value === '1' ? $missingSql : 'NOT ' . $missingSql;
                $params = array_merge($params, $missingParams);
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
                'amount'   => $stats->amount === null ? null : ['text' => $this->money($stats->amount), 'class' => 'amount'],
                'last_use' => $this->formatDate($stats->lastUse ?? $stats->lastUseTotal),
                'action'   => $this->enumLabel(self::ACTIONS, $rowData['action'] ?? null),
                'target'   => $target,
                'state'    => empty($rowData['target_missing'])
                    ? $this->stateSpan($rowData)
                    : [$this->stateSpan($rowData), $this->targetMissingSpan()],
                'proposer' => $this->enumLabel(self::PROPOSERS, $rowData['proposed_by'] ?? null),
                'reason'   => $this->reason($rowData, $stats),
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
            ['id' => 'need', 'label' => $this->columnLabel(NeededEntries::COLUMN, 'Need'), 'type' => 'select', 'keyword' => 'need', 'options' => [
                ['value' => (string) NeededEntries::NEEDED, 'label' => $this->text('need.2', 'Needed')],
                ['value' => (string) NeededEntries::OPTIONAL, 'label' => $this->text('need.1', 'Offered — the conversion does not wait for it')],
                ['value' => (string) NeededEntries::NONE, 'label' => $this->text('need.0', 'Not needed by the scope of the conversion')],
            ]],
            ['id' => 'targetMissing', 'label' => $this->text('filter.targetMissing', 'Target missing'), 'type' => 'select', 'keyword' => 'missing-target', 'options' => $this->yesNoOptions()],
            ['id' => 'state', 'label' => $this->columnLabel('state', 'State'), 'type' => 'select', 'keyword' => 'state', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $this->enumOptions(self::STATES)],
            ['id' => 'action', 'label' => $this->columnLabel('action', 'Action'), 'type' => 'select', 'keyword' => 'action', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $this->enumOptions(self::ACTIONS)],
            ['id' => 'proposed_by', 'label' => $this->columnLabel('proposed_by', 'Proposed by'), 'type' => 'select', 'keyword' => 'proposed-by', 'options' => $this->enumOptions(self::PROPOSERS)],
            ['id' => 'used_in_period', 'label' => $this->columnLabel('used_in_period', 'Used in the period'), 'type' => 'select', 'keyword' => 'used', 'options' => $this->yesNoOptions()],
            ['id' => 'present', 'label' => $this->columnLabel('present', 'In the snapshot'), 'type' => 'select', 'keyword' => 'present', 'options' => $this->yesNoOptions()],
        ];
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
        foreach ($refs as $table => $tableRefs) {
            $labels[$table] = $this->targets()->labels($table, array_values(array_unique($tableRefs)), $language);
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
        foreach ($rows as &$row) {
            $table = (string) $row['target_table'];
            $row['target_label'] = $labels[$table][trim((string) ($row['target_ref'] ?? ''))] ?? null;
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
        return match (EntryProposer::tryFrom((string) ($row['proposed_by'] ?? ''))) {
            EntryProposer::Unused => $stats->lastUseTotal !== null
                ? $this->text('reason.unusedSince', 'Unused in the converted period (last used {date})', ['date' => (string) $this->formatDate($stats->lastUseTotal)])
                : $this->text('reason.neverUsed', 'Never used in the source'),
            EntryProposer::SameCode => $this->text('reason.sameCode', 'Same code in the target'),
            EntryProposer::SamePrefix => $this->samePrefixReason($row),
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
