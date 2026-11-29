<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SnapshotState;

/**
 * Zdroje převodu (sekce Import dat, #185 D32, D33, task U9): cizí systémy,
 * ze kterých se do zdroje dat převádí — jejich snímky surové vrstvy a mapy.
 * Detail upozorní na chybějící konektor, nezvolený první převáděný rok
 * a na mapy se statistikou za jiné období.
 */
class SourcesViewer extends ImportsViewerBase
{
    public const string MAPS_VIEWER = 'imports.core.maps';

    private const string STATES = 'imports.core.sourceStates';
    private const string SNAPSHOT_STATES = 'imports.core.snapshotStates';
    private const string ATT_STATES = 'imports.core.attStates';
    private const string POLICIES = 'imports.core.mapPolicies';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT s.*, sn.`snapshot_at` AS `active_snapshot_at`,'
            . ' (SELECT COUNT(*) FROM `' . MapStore::MAPS . '` m WHERE m.`source` = s.`id`) AS `maps_count`'
            . ' FROM `' . $this->table . '` s'
            . ' LEFT JOIN `' . RawRegistry::SNAPSHOTS . '` sn ON sn.`source` = s.`id` AND sn.`state` = %s';
        $params = [SnapshotState::Active->value];

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains(['s.`code`', 's.`name`'], $search);
            if ($searchSql !== '') {
                $sql .= ' WHERE ' . $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }
        $sql .= ' ORDER BY s.`code`';
        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $state = (string) ($rowData['state'] ?? '');
        $stateStyle = $this->enumStyle(self::STATES, $state);

        $t2 = [['text' => (string) $rowData['code'], 'class' => 'muted']];
        $t2[] = ['text' => $this->enumLabel(self::STATES, $state), 'class' => $this->rowStateClass($stateStyle)];
        if (!$this->connectors()->has((string) $rowData['source_kind'])) {
            $t2[] = ['text' => $this->text('source.noConnector', 'connector missing'), 'class' => 'danger'];
        }

        $snapshot = $this->formatDateTime($rowData['active_snapshot_at'] ?? null);
        $t3 = [$snapshot !== null
            ? $this->text('source.snapshotOf', 'Snapshot of {date}', ['date' => $snapshot])
            : $this->text('source.noSnapshot', 'No active snapshot')];
        $t3[] = $this->text('source.mapsCount', 'Maps: {count}', ['count' => (int) ($rowData['maps_count'] ?? 0)]);

        return [
            'id'         => (int) $rowData['id'],
            't1'         => $this->title($rowData),
            't2'         => $t2,
            't3'         => implode(' • ', $t3),
            'stateStyle' => $stateStyle,
        ];
    }

    protected function detailHeader(array $record): DetailHeader
    {
        $title = $this->title($record);
        $code = (string) $record['code'];
        return new DetailHeader($title, $title !== $code ? $code : null);
    }

    protected function detailBadges(array $record): array
    {
        $state = (string) ($record['state'] ?? '');
        return [['label' => $this->enumLabel(self::STATES, $state), 'style' => $this->enumStyle(self::STATES, $state)]];
    }

    protected function detailTabs(array $record): array
    {
        $sourceId = (int) $record['id'];
        $kind = (string) $record['source_kind'];
        $maps = (new MapStore($this->db))->mapsOf($sourceId);
        $convertFrom = self::day($record['convert_from'] ?? null);

        $source = [];
        $this->addItem($source, $this->columnLabel('source_kind', 'Source kind'), $kind);
        $this->addItem($source, $this->columnLabel('source_ext_id', 'Source ID'), (string) ($record['source_ext_id'] ?? ''));
        $this->addItem($source, $this->columnLabel('locked_at', 'Locked at'), $this->formatDateTime($record['locked_at'] ?? null));
        $this->addItem($source, $this->columnLabel('locked_by', 'Locked by'), (string) ($record['locked_by'] ?? ''));

        $conversion = [];
        $this->addItem($conversion, $this->columnLabel('first_fiscal_year', 'First converted year'), (string) ($record['first_fiscal_year'] ?? ''));
        $this->addItem($conversion, $this->columnLabel('convert_from', 'Converted from'), $this->formatDate($convertFrom));

        $overview = $this->propertiesTab([
            ['title' => $this->text('group.source', 'Source'), 'items' => $source],
            ['title' => $this->text('group.conversion', 'Conversion'), 'items' => $conversion],
        ]);

        $notices = [];
        if (!$this->connectors()->has($kind)) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'notice.noConnector',
                'The source kind {kind} has no connector in this data source — maps cannot be refreshed. Enable the module that declares the connector.',
                ['kind' => $kind],
            )];
        }
        if ($convertFrom === null) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'notice.noFirstYear',
                'The first converted year is not chosen — the usage statistics of the maps cover the whole history.',
            )];
        }
        foreach ($maps as $map) {
            if ($map['refreshed_at'] !== null && self::day($map['period_from'] ?? null) !== $convertFrom) {
                $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                    'notice.stalePeriod',
                    'The maps hold statistics of a different period than the first converted year gives — refresh the maps.',
                )];
                break;
            }
        }
        if ($notices !== []) {
            $overview['content'] = ['type' => 'composite', 'blocks' => [...$notices, $overview['content']]];
        }

        return [
            $overview,
            ['id' => 'snapshots', 'label' => $this->text('tab.snapshots', 'Snapshots'), 'content' => $this->snapshotsTable($sourceId)],
            ['id' => 'maps', 'label' => $this->text('tab.maps', 'Maps'), 'content' => $this->mapsTable($kind, $maps)],
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotsTable(int $sourceId): array
    {
        $rows = [];
        foreach ((new RawRegistry($this->db))->snapshotsOf($sourceId) as $snapshot) {
            $rows[] = [
                'snapshot_at' => (string) $this->formatDateTime($snapshot['snapshot_at'] ?? null),
                'state'       => $this->enumLabel(self::SNAPSHOT_STATES, (string) $snapshot['state']),
                'loaded_at'   => (string) $this->formatDateTime($snapshot['loaded_at'] ?? null),
                'tables'      => $snapshot['tables_count'] === null ? '' : $this->count((int) $snapshot['tables_count']),
                'rows'        => $snapshot['rows_total'] === null ? '' : $this->count((int) $snapshot['rows_total']),
                'attachments' => $this->enumLabel(self::ATT_STATES, (string) $snapshot['att_state']),
            ];
        }
        if ($rows === []) {
            return ['type' => 'empty', 'text' => $this->text('empty.snapshots', 'The source has no snapshot yet.')];
        }
        $snapshots = RawRegistry::SNAPSHOTS;
        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'snapshot_at', 'label' => $this->columnLabel('snapshot_at', 'Snapshot time', $snapshots)],
                ['id' => 'state', 'label' => $this->columnLabel('state', 'State', $snapshots)],
                ['id' => 'loaded_at', 'label' => $this->columnLabel('loaded_at', 'Loaded at', $snapshots)],
                ['id' => 'tables', 'label' => $this->columnLabel('tables_count', 'Tables', $snapshots), 'align' => 'right'],
                ['id' => 'rows', 'label' => $this->columnLabel('rows_total', 'Rows', $snapshots), 'align' => 'right'],
                ['id' => 'attachments', 'label' => $this->columnLabel('att_state', 'Attachments state', $snapshots)],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param list<array<string, mixed>> $maps
     * @return array<string, mixed>
     */
    private function mapsTable(string $kind, array $maps): array
    {
        if ($maps === []) {
            return ['type' => 'empty', 'text' => $this->text('empty.maps', 'No maps yet — refresh the maps of the source.')];
        }
        $counts = (new MapStore($this->db))->stateCounts(array_map(static fn (array $map): int => (int) $map['id'], $maps));

        $rows = [];
        foreach ($maps as $map) {
            $mapId = (int) $map['id'];
            $states = $counts[$mapId] ?? [];
            $rows[] = [
                'map'      => $this->mapName($kind, (string) $map['map_id']),
                'target'   => $this->tableName((string) $map['target_table']),
                'policy'   => $this->enumLabel(self::POLICIES, (string) $map['policy']),
                'unmapped' => $this->count($states['unmapped'] ?? 0),
                'proposed' => $this->count($states['proposed'] ?? 0),
                'approved' => $this->count($states['approved'] ?? 0),
                '_action'  => [
                    'id'     => 'openMap',
                    'kind'   => 'open_detail',
                    'target' => ['viewerId' => self::MAPS_VIEWER, 'recordId' => $mapId],
                ],
            ];
        }
        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'map', 'label' => $this->columnLabel('map_id', 'Map', MapStore::MAPS), 'link' => true],
                ['id' => 'target', 'label' => $this->columnLabel('target_table', 'Target table', MapStore::MAPS)],
                ['id' => 'policy', 'label' => $this->columnLabel('policy', 'Policy', MapStore::MAPS)],
                ['id' => 'unmapped', 'label' => $this->text('count.unmapped', 'Unmapped'), 'align' => 'right'],
                ['id' => 'proposed', 'label' => $this->text('count.proposed', 'Proposed'), 'align' => 'right'],
                ['id' => 'approved', 'label' => $this->text('count.approved', 'Approved'), 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /** @param array<string, mixed> $row */
    private function title(array $row): string
    {
        $name = trim((string) ($row['name'] ?? ''));
        return $name !== '' ? $name : (string) $row['code'];
    }
}
