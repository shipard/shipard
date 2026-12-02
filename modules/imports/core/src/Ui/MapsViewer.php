<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Mapy převodu (sekce Import dat, #185 D33, task U9): oblasti hodnot zdroje
 * s cílovou tabulkou, politikou a počty položek podle stavu. Barva řádku
 * říká, co mapě chybí: nezmapované položky, návrhy ke schválení, nebo nic.
 */
class MapsViewer extends ImportsViewerBase
{
    public const string ENTRIES_VIEWER = 'imports.core.mapEntries';

    private const string SELECT = 'SELECT m.*, s.`code` AS `source_code`, s.`name` AS `source_name`,'
        . ' s.`source_kind`, s.`convert_from`,'
        . ' (SELECT COUNT(*) FROM `' . MapStore::ENTRIES . '` e WHERE e.`map` = m.`id`) AS `cnt_total`,'
        . ' (SELECT COUNT(*) FROM `' . MapStore::ENTRIES . '` e WHERE e.`map` = m.`id` AND e.`state` = \'unmapped\') AS `cnt_unmapped`,'
        . ' (SELECT COUNT(*) FROM `' . MapStore::ENTRIES . '` e WHERE e.`map` = m.`id` AND e.`state` = \'proposed\') AS `cnt_proposed`,'
        . ' (SELECT COUNT(*) FROM `' . MapStore::ENTRIES . '` e WHERE e.`map` = m.`id` AND e.`state` = \'approved\') AS `cnt_approved`,'
        . ' (SELECT COUNT(*) FROM `' . MapStore::ENTRIES . '` e WHERE e.`map` = m.`id` AND e.`present` = 0) AS `cnt_absent`'
        . ' FROM `' . MapStore::MAPS . '` m'
        . ' JOIN `' . RawRegistry::SOURCES . '` s ON s.`id` = m.`source`';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $conditions = [];
        $params = [];
        $source = self::filterValues($filters)['source'] ?? null;
        if ($source !== null) {
            $conditions[] = 'm.`source` = %i';
            $params[] = (int) $source;
        }
        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains(['m.`map_id`', 'm.`target_table`', 's.`code`'], $search);
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }

        $sql = self::SELECT . ($conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '') . ' ORDER BY s.`code`, m.`id`';
        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $unmapped = (int) ($rowData['cnt_unmapped'] ?? 0);
        $proposed = (int) ($rowData['cnt_proposed'] ?? 0);

        $t2 = [['text' => $this->policyLabel((string) $rowData['source_kind'], $rowData), 'class' => 'muted']];
        if ($unmapped > 0) {
            $t2[] = ['text' => $this->text('map.unmapped', 'Unmapped: {count}', ['count' => $unmapped]), 'class' => 'danger'];
        }
        if ($proposed > 0) {
            $t2[] = ['text' => $this->text('map.proposed', 'Proposed: {count}', ['count' => $proposed]), 'class' => 'warning'];
        }
        $t2[] = ['text' => $this->text('map.approved', 'Approved: {count}', ['count' => (int) ($rowData['cnt_approved'] ?? 0)]), 'class' => 'muted'];

        return [
            'id'         => (int) $rowData['id'],
            't1'         => $this->mapName((string) $rowData['source_kind'], (string) $rowData['map_id']),
            'i1'         => $this->formatDateTime($rowData['refreshed_at'] ?? null),
            't2'         => $t2,
            't3'         => (string) $rowData['source_code'] . ' → ' . $this->tableName((string) $rowData['target_table']),
            'stateStyle' => $this->enumStyle('imports.core.entryStates', self::worstState($rowData)),
        ];
    }

    public function getFilters(): array
    {
        $sources = $this->db->fetchAll('SELECT `id`, `code`, `name` FROM `' . RawRegistry::SOURCES . '` ORDER BY `code`');
        if (count($sources) < 2) {
            return [];
        }
        return [[
            'id'      => 'source',
            'label'   => $this->columnLabel('source', 'Import source'),
            'type'    => 'select',
            'options' => array_map(
                static fn (array $row): array => ['value' => (int) $row['id'], 'label' => trim((string) ($row['name'] ?? '')) ?: (string) $row['code']],
                $sources,
            ),
        ]];
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->db->fetchRow(self::SELECT . ' WHERE m.`id` = %i', $recordId);
    }

    protected function detailHeader(array $record): DetailHeader
    {
        return new DetailHeader(
            $this->mapName((string) $record['source_kind'], (string) $record['map_id']),
            (string) $record['source_code'],
        );
    }

    protected function detailBadges(array $record): array
    {
        if ((int) ($record['cnt_total'] ?? 0) === 0) {
            return [];
        }
        $state = self::worstState($record);
        return [['label' => $this->enumLabel('imports.core.entryStates', $state), 'style' => $this->enumStyle('imports.core.entryStates', $state)]];
    }

    protected function detailTabs(array $record): array
    {
        $table = (string) $record['target_table'];
        $defaultTarget = trim((string) ($record['default_target'] ?? ''));

        $areaId = trim((string) ($record['area'] ?? ''));
        $locked = $this->mapLocked((int) $record['id']);

        $map = [];
        if ($areaId !== '') {
            $this->addItem($map, $this->columnLabel('area', 'Area'), $this->areaName($areaId));
        }
        $this->addItem($map, $this->columnLabel('target_table', 'Target table'), $this->tableName($table));
        $this->addItem($map, $this->columnLabel('policy', 'Policy'), $this->policyLabel((string) $record['source_kind'], $record));
        if ($defaultTarget !== '') {
            $label = $this->targets()->labels($table, [$defaultTarget], $this->language ?? 'en')[$defaultTarget] ?? null;
            $this->addItem($map, $this->columnLabel('default_target', 'Default target'), $label ?? $defaultTarget);
        }

        $entries = [];
        $this->addItem($entries, $this->text('count.total', 'Entries'), $this->count((int) $record['cnt_total']));
        $this->addItem($entries, $this->text('count.unmapped', 'Unmapped'), $this->count((int) $record['cnt_unmapped']));
        $this->addItem($entries, $this->text('count.proposed', 'Proposed'), $this->count((int) $record['cnt_proposed']));
        $this->addItem($entries, $this->text('count.approved', 'Approved'), $this->count((int) $record['cnt_approved']));
        if ((int) $record['cnt_absent'] > 0) {
            $this->addItem($entries, $this->text('count.absent', 'Missing in the snapshot'), $this->count((int) $record['cnt_absent']));
        }

        $periodFrom = self::day($record['period_from'] ?? null);
        $refresh = [];
        $this->addItem($refresh, $this->columnLabel('refreshed_at', 'Refreshed at'), $this->formatDateTime($record['refreshed_at'] ?? null));
        if ($record['refreshed_at'] !== null) {
            $this->addItem(
                $refresh,
                $this->columnLabel('period_from', 'Statistics from'),
                $periodFrom !== null ? $this->formatDate($periodFrom) : $this->text('period.wholeHistory', 'the whole history'),
            );
        }

        $overview = $this->propertiesTab([
            ['title' => $this->text('group.map', 'Map'), 'items' => $map],
            ['title' => $this->text('group.entries', 'Entries'), 'items' => $entries],
            ['title' => $this->text('group.refresh', 'Refresh'), 'items' => $refresh],
        ]);

        $notices = [];
        if ($locked) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'notice.areaLocked',
                'The area {area} is marked as done — the entries of its map are read-only. Unlock the area to change them.',
                ['area' => $this->areaName($areaId)],
            )];
        }
        if ($this->connectors()->map((string) $record['source_kind'], (string) $record['map_id']) === null) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'notice.mapWithoutConnector',
                'The connector of the source does not define this map any more — it cannot be refreshed.',
            )];
        }
        if ($record['refreshed_at'] !== null && $periodFrom !== self::day($record['convert_from'] ?? null)) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'notice.stalePeriod',
                'The maps hold statistics of a different period than the first converted year gives — refresh the maps.',
            )];
        }
        if ($notices !== []) {
            $overview['content'] = ['type' => 'composite', 'blocks' => [...$notices, $overview['content']]];
        }
        return [$overview];
    }

    protected function detailActions(array $record): array
    {
        return [[
            'id'      => 'openEntries',
            'label'   => $this->text('action.openEntries', 'Open entries'),
            'kind'    => 'open_viewer',
            'variant' => 'secondary',
            'target'  => ['viewerId' => self::ENTRIES_VIEWER, 'filters' => ['map' => (string) (int) $record['id']]],
        ]];
    }

    /**
     * Nejhorší stav položek mapy — podle něj má řádek barvu a detail štítek.
     *
     * @param array<string, mixed> $row
     */
    private static function worstState(array $row): string
    {
        if ((int) ($row['cnt_unmapped'] ?? 0) > 0) {
            return EntryState::Unmapped->value;
        }
        return (int) ($row['cnt_proposed'] ?? 0) > 0 ? EntryState::Proposed->value : EntryState::Approved->value;
    }
}
