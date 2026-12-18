<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\RecordPattern;
use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Doklady převodu (sekce Import dat, #185 D117, task import-records U9):
 * výsledky převodu oblasti záznamů po jednotlivých záznamech zdroje — číslo,
 * datum, skupina, stav a první nález; detail se všemi nálezy a poznámkami.
 * Výchozí layout je tabulka.
 *
 * Viewer jen čte: řádky píše běh Převést a Zkontrolovat
 * ({@see RecordStore}). Záznam založený v cíli vede akcí na svůj detail ve
 * vieweru, který oblast jmenuje v plánu (`preview.viewer`). **Surová vrstva
 * prohlížeč nemá** — o záznamu zdroje je vidět jen jeho klíč.
 */
class RecordsViewer extends ImportsViewerBase
{
    public const string VIEWER_ID = AreaTelling::RECORDS_VIEWER;
    public const string STATES = 'imports.core.recordStates';

    private const string SELECT = 'SELECT r.*, s.`code` AS `source_code` FROM `' . RecordStore::TABLE . '` r'
        . ' LEFT JOIN `' . RawRegistry::SOURCES . '` s ON s.`id` = r.`source`';

    /** Záznam s nálezem: stav-nález, nebo převedený záznam s chybou účtování. */
    private const string FINDING_SQL = '(r.`state` IN %in OR (r.`state` = %s AND r.`findings` IS NOT NULL))';

    /** @var array<string, string>|null id skupiny → název v jazyce uživatele */
    private ?array $groupNames = null;

    /** Výsledek převodu nemá formulář — vzniká jen během Převést a Zkontrolovat. */
    public function getToolbarActions(?array $selectedRow): array
    {
        return [];
    }

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $conditions = [];
        $params = [];
        foreach (self::filterValues($filters) as $id => $value) {
            if ($id === 'area' || $id === 'state') {
                $conditions[] = 'r.`' . $id . '` = %s';
                $params[] = $value;
            } elseif ($id === 'group') {
                $conditions[] = 'r.`record_group` = %s';
                $params[] = $value;
            } elseif ($id === 'finding') {
                $conditions[] = $value === '1' ? self::FINDING_SQL : 'NOT ' . self::FINDING_SQL;
                $params[] = RecordState::findingValues();
                $params[] = RecordState::Converted->value;
            }
        }
        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains(['r.`source_key`', 'r.`label`'], $search);
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }
        $sql = self::SELECT . ($conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '')
            . ' ORDER BY s.`code`, r.`area`, r.`record_date`, r.`source_key`';
        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;
        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $t2 = [$this->stateSpan($rowData)];
        $group = $this->groupName((string) ($rowData['record_group'] ?? ''));
        if ($group !== '') {
            $t2[] = ['text' => $group, 'class' => 'muted'];
        }
        return [
            'id'         => (int) $rowData['id'],
            't1'         => $this->title($rowData),
            'i1'         => $this->formatDate($rowData['record_date'] ?? null),
            't2'         => $t2,
            't3'         => $this->firstFinding($rowData),
            'stateStyle' => $this->enumStyle(self::STATES, (string) $rowData['state']),
        ];
    }

    public function getGridColumns(): ?array
    {
        return [
            ['id' => 'label', 'label' => $this->text('record.number', 'Number'), 'width' => 160],
            ['id' => 'date', 'label' => $this->columnLabel('record_date', 'Date'), 'width' => 100],
            ['id' => 'group', 'label' => $this->columnLabel('record_group', 'Group'), 'width' => 180],
            ['id' => 'state', 'label' => $this->columnLabel('state', 'State'), 'width' => 150],
            ['id' => 'finding', 'label' => $this->text('record.firstFinding', 'First finding'), 'grow' => true],
        ];
    }

    public function getDefaultLayout(): string
    {
        return 'grid';
    }

    public function renderGridRow(array $rowData): array
    {
        return [
            'id'         => (int) $rowData['id'],
            'stateStyle' => $this->enumStyle(self::STATES, (string) $rowData['state']),
            'cells'      => [
                'label'   => ['text' => $this->title($rowData), 'class' => 'primary'],
                'date'    => $this->formatDate($rowData['record_date'] ?? null),
                'group'   => $this->groupName((string) ($rowData['record_group'] ?? '')),
                'state'   => $this->stateSpan($rowData),
                'finding' => $this->firstFinding($rowData),
            ],
        ];
    }

    public function getFilters(): array
    {
        $areas = [];
        $groups = [];
        foreach ($this->db->fetchAll(
            'SELECT DISTINCT [area], [record_group] FROM %n ORDER BY [area], [record_group]',
            RecordStore::TABLE,
        ) as $row) {
            $areas[(string) $row['area']] = ['value' => (string) $row['area'], 'label' => $this->areaName((string) $row['area'])];
            $group = (string) $row['record_group'];
            if ($group !== '') {
                $groups[$group] = ['value' => $group, 'label' => $this->groupName($group)];
            }
        }
        return [
            ['id' => 'area', 'label' => $this->columnLabel('area', 'Area'), 'type' => 'select', 'keyword' => 'area', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => array_values($areas)],
            ['id' => 'state', 'label' => $this->columnLabel('state', 'State'), 'type' => 'select', 'keyword' => 'state', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $this->enumOptions(self::STATES)],
            ['id' => 'group', 'label' => $this->columnLabel('record_group', 'Group'), 'type' => 'select', 'keyword' => 'group', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => array_values($groups)],
            ['id' => 'finding', 'label' => $this->text('record.withFinding', 'With a finding'), 'type' => 'select', 'keyword' => 'finding', 'options' => $this->yesNoOptions()],
        ];
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->db->fetchRow(self::SELECT . ' WHERE r.`id` = %i', $recordId);
    }

    protected function detailHeader(array $record): DetailHeader
    {
        $group = $this->groupName((string) ($record['record_group'] ?? ''));
        return new DetailHeader($this->title($record), $group !== '' ? $group : null);
    }

    protected function detailBadges(array $record): array
    {
        $state = (string) $record['state'];
        return [['label' => $this->enumLabel(self::STATES, $state), 'style' => $this->enumStyle(self::STATES, $state)]];
    }

    protected function detailTabs(array $record): array
    {
        $areaId = (string) $record['area'];
        $source = [];
        $this->addItem($source, $this->columnLabel('record_date', 'Date'), $this->formatDate($record['record_date'] ?? null));
        // Surová vrstva prohlížeč nemá — o záznamu zdroje je vidět jen jeho klíč.
        $this->addItem($source, $this->columnLabel('source_key', 'Source key'), (string) $record['source_key']);
        $this->addItem($source, $this->columnLabel('source', 'Source'), (string) ($record['source_code'] ?? ''));
        $this->addItem($source, $this->columnLabel('area', 'Area'), $this->areaName($areaId));

        $conversion = [];
        $this->addItem($conversion, $this->columnLabel('checked_at', 'Checked at'), $this->formatDateTime($record['checked_at'] ?? null));
        $this->addItem($conversion, $this->columnLabel('converted_at', 'Converted at'), $this->formatDateTime($record['converted_at'] ?? null));
        $this->addItem($conversion, $this->columnLabel('target_id', 'Record in the data source'), $this->targetLabel($record));

        $overview = $this->propertiesTab([
            ['title' => $this->text('record.groupSource', 'Record of the source'), 'items' => $source],
            ['title' => $this->text('group.conversion', 'Conversion'), 'items' => $conversion],
        ]);

        $blocks = [];
        $advice = $this->advice($record);
        if ($advice !== null) {
            $blocks[] = ['type' => 'notice', 'tone' => 'info', 'text' => $advice];
        }
        $blocks[] = $overview['content'];
        $findings = RecordStore::decode($record['findings'] ?? null);
        if ($findings !== []) {
            $blocks[] = ['type' => 'heading', 'text' => $this->columnLabel('findings', 'Findings')];
            $blocks[] = $this->entriesTable($findings);
        }
        $notes = RecordStore::decode($record['notes'] ?? null);
        if ($notes !== []) {
            $blocks[] = ['type' => 'heading', 'text' => $this->columnLabel('notes', 'Notes')];
            $blocks[] = $this->entriesTable($notes);
        }
        if (count($blocks) > 1) {
            $overview['content'] = ['type' => 'composite', 'blocks' => $blocks];
        }
        return [$overview];
    }

    /** Záznam v cíli a oblast, které výsledek patří. */
    protected function detailActions(array $record): array
    {
        $actions = [];
        $viewer = $this->plan()->area((string) $record['area'])?->preview?->viewer;
        $targetId = (int) ($record['target_id'] ?? 0);
        if ($viewer !== null && $targetId > 0) {
            $actions[] = [
                'id'      => 'openTarget',
                'label'   => $this->text('record.openTarget', 'Open the record in the data source'),
                'kind'    => 'open_detail',
                'variant' => 'secondary',
                'target'  => ['viewerId' => $viewer, 'recordId' => $targetId],
            ];
        }
        return $actions;
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $row */
    private function title(array $row): string
    {
        $label = trim((string) ($row['label'] ?? ''));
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

    /** @param array<string, mixed> $row */
    private function firstFinding(array $row): string
    {
        $first = RecordStore::decode($row['findings'] ?? null)[0] ?? null;
        return $first === null ? '' : trim((string) ($first['message'] !== '' ? $first['message'] : $first['code']));
    }

    /**
     * Název skupiny záznamů v jazyce uživatele — skupiny dává konektor
     * otevřeného zdroje převodu; skupina, kterou nezná (zamčený zdroj,
     * starší snímek), se vypíše svým id.
     */
    private function groupName(string $group): string
    {
        if ($this->groupNames === null) {
            $this->groupNames = [];
            $source = $this->openSource();
            $plan = $source === null ? null : $this->planStatus($source);
            foreach ($plan?->areas() ?? [] as $area) {
                foreach ($area->records?->groups ?? [] as $definition) {
                    $this->groupNames[$definition->id] = $definition->nameIn($this->language ?? 'en');
                }
            }
        }
        return $this->groupNames[$group] ?? $group;
    }

    /**
     * Záznam v cíli popiskem podle `displayPattern` tabulky oblasti; bez
     * vzoru nebo bez řádku jeho číslem.
     *
     * @param array<string, mixed> $record
     */
    private function targetLabel(array $record): ?string
    {
        $id = (int) ($record['target_id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        $table = $this->plan()->area((string) $record['area'])?->table;
        $pattern = $table === null ? null : ($this->tables[$table] ?? null)?->displayPattern;
        if ($table === null || $pattern === null || $pattern === '') {
            return '#' . $id;
        }
        $pattern = new RecordPattern($pattern);
        $row = $this->db->fetchRow('SELECT %n FROM %n WHERE [id] = %i', ['id', ...$pattern->columns()], $table, $id);
        return ($row === null ? null : $pattern->render($row, '', $this->language ?? 'en')) ?? '#' . $id;
    }

    /**
     * Co s nálezem — kde se řeší. Převedený záznam s nálezem má chybu
     * účtování; stav bez nálezu radu nemá.
     *
     * @param array<string, mixed> $record
     */
    private function advice(array $record): ?string
    {
        $state = RecordState::tryFrom((string) $record['state']);
        return match (true) {
            $state === RecordState::Unresolved => $this->text(
                'record.advice.unresolved',
                'A reference of the record cannot be resolved — decide the entry in the map of the referenced area, then run Check or Convert again.',
            ),
            $state === RecordState::Blocked => $this->text(
                'record.advice.blocked',
                'The connector cannot convert this record — the reason is in the finding. Such a record is entered by hand, or it waits for a later stage of the conversion.',
            ),
            $state === RecordState::Failed => $this->text(
                'record.advice.failed',
                'The record was refused when it was saved — the finding says why. Fix what it refers to (a decision in a map, the setup of the data source), then run Convert again.',
            ),
            $state === RecordState::Changed => $this->text(
                'record.advice.changed',
                'The record changed in the source after it was converted. The conversion does not rewrite a converted record — correct it by hand, or use Rebuild from decisions.',
            ),
            $state === RecordState::Gone => $this->text(
                'record.advice.gone',
                'The record is in the data source, but the source does not have it any more. The conversion does not delete it — remove it by hand, or use Rebuild from decisions.',
            ),
            $state === RecordState::Converted && RecordStore::decode($record['findings'] ?? null) !== [] => $this->text(
                'record.advice.accounting',
                'The record is converted, but its accounting failed — open it in the data source and correct what the accounting reports.',
            ),
            default => null,
        };
    }

    /**
     * Nálezy nebo poznámky záznamu jako tabulka.
     *
     * @param list<array{code: string, path: string, message: string}> $entries
     * @return array<string, mixed> blok `table`
     */
    private function entriesTable(array $entries): array
    {
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = ['message' => $entry['message'], 'path' => $entry['path'], 'code' => $entry['code']];
        }
        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'message', 'label' => $this->text('record.message', 'Message')],
                ['id' => 'path', 'label' => $this->text('record.path', 'Where')],
                ['id' => 'code', 'label' => $this->text('record.code', 'Code')],
            ],
            'rows'    => $rows,
        ];
    }
}
