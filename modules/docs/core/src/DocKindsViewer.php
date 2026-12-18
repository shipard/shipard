<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerFilter;

/**
 * Číselník druhů dokladů (#197 D7) — Nastavení → Účetnictví. Filtr pravého
 * panelu zužuje seznam na jeden typ dokladu.
 */
class DocKindsViewer extends TableViewer
{
    public const FILTER_DOC_TYPE = 'docType';

    private const LABELS_CFG_ITEM = 'docs.core.viewerLabels';

    protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT `id`, `name`, `code`, `doc_type`, `notice`, `docState`, `docStateMain`'
            . ' FROM `' . $this->table . '`';

        $conditions = [];
        $params = [];

        $viewGroup = 'active';
        $docType = '';
        foreach ($filters as $filter) {
            if ($filter['id'] === 'viewGroup') {
                $viewGroup = (string) $filter['value'];
            } elseif ($filter['id'] === self::FILTER_DOC_TYPE) {
                $docType = trim((string) $filter['value']);
            }
        }

        if ($viewGroup !== 'all') {
            [$vgSql, $vgParams] = $this->buildViewGroupFilter($this->docStatesCfgItem, $viewGroup);
            if ($vgSql !== '') {
                $conditions[] = $vgSql;
                $params = array_merge($params, $vgParams);
            }
        }
        if ($docType !== '') {
            $conditions[] = '`doc_type` = %s';
            $params[] = $docType;
        }
        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = $this->buildSearchCondition(['name', 'code'], $search);
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY `docStateMain` ASC, `doc_type` ASC, `name` ASC, `id` ASC';

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    /**
     * Filtr podle typu dokladu — nabídka z `docs.core.docTypes`; bez
     * konfigurace bez filtru.
     *
     * @return list<array{id: string, label: string, type: string, options: list<array{value: string, label: string}>}>
     */
    public function getFilters(): array
    {
        $docTypes = $this->config?->cfgItem('docs.core.docTypes');
        if (!is_array($docTypes) || $docTypes === []) {
            return [];
        }
        $options = [];
        foreach ($docTypes as $key => $entry) {
            if (is_array($entry)) {
                $options[] = ['value' => (string) $key, 'label' => (string) ($entry['name'] ?? $key)];
            }
        }
        return [[
            'id'        => self::FILTER_DOC_TYPE,
            'label'     => $this->columnLabel('doc_type', 'Document type'),
            'type'      => 'select',
            'keyword'   => 'type',
            'placement' => ViewerFilter::PLACEMENT_BAR,
            'options'   => $options,
        ]];
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);
        $cfg = DocStateConfig::fromCfgItem($this->config?->cfgItem($this->docStatesCfgItem));

        $row = [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['name'] ?? ''),
            // Vpravo kód druhu (přirozený klíč).
            'i1'         => ($rowData['code'] ?? '') !== '' ? (string) $rowData['code'] : null,
            'stateStyle' => $cfg->getState($docState)['stateStyle'] ?? 'concept',
        ];

        $t2 = [];
        $docTypeLabel = $this->docTypeLabel((string) ($rowData['doc_type'] ?? ''));
        if ($docTypeLabel !== '') {
            $t2[] = ['text' => $docTypeLabel];
        }
        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }
        $row['t2'] = $t2 !== [] ? $t2 : null;

        if (!empty($rowData['notice'])) {
            $row['t3'] = (string) $rowData['notice'];
        }

        return $row;
    }

    protected function detailTabs(array $record): array
    {
        $items = [];
        $this->addItem($items, $this->columnLabel('code', 'Code'), $record['code'] ?? null);
        $this->addItem(
            $items,
            $this->columnLabel('doc_type', 'Document type'),
            $this->docTypeLabel((string) ($record['doc_type'] ?? '')),
        );
        $this->addItem($items, $this->columnLabel('notice', 'Notice'), $record['notice'] ?? null);

        return [$this->propertiesTab([
            ['title' => $this->labelText(self::LABELS_CFG_ITEM, 'group.docKind', 'Document kind'), 'items' => $items],
        ])];
    }

    private function docTypeLabel(string $key): string
    {
        if ($key === '') {
            return '';
        }
        $cfg = $this->config?->cfgItem('docs.core.docTypes');
        return is_array($cfg) && isset($cfg[$key]['name']) ? (string) $cfg[$key]['name'] : $key;
    }

    /** @param array<int, array{label: string, value: string}> $items */
    private function addItem(array &$items, string $label, mixed $value): void
    {
        if ($value !== null && $value !== '') {
            $items[] = ['label' => $label, 'value' => (string) $value];
        }
    }
}
