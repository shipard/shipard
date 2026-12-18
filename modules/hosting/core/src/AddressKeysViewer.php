<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core;

use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwners;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedNames;

/**
 * Hosting — adresní klíče (hosting_core_address_keys, #191 D29). Registr je
 * odvozený z tabulek vlastníků a zapisuje do něj jen `AddressKeyRegistry`,
 * proto viewer jen ke čtení: bez Add / Open, bez formuláře, bez stavů.
 * Popisky druhu a vlastníka z cfgItem (`hosting.core.addressKeyKinds`,
 * `hosting.core.addressKeyOwners` — vlastník má jen třídu, popisek je id).
 */
class AddressKeysViewer extends TableViewer
{
    private const string LABELS_CFG_ITEM = 'hosting.core.viewerDetailLabels';
    private const string KINDS_CFG_ITEM = 'hosting.core.addressKeyKinds';

    protected ?string $docStatesCfgItem = null;

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT `id`, `key`, `kind`, `owner`, `owner_id`, `created` FROM `' . $this->table . '`';
        $conditions = [];
        $params = [];

        foreach ($filters as $filter) {
            $value = $filter['value'] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (($filter['id'] ?? null) === 'kind') {
                $conditions[] = '`kind` = %s';
                $params[] = (string) $value;
            } elseif (($filter['id'] ?? null) === 'owner') {
                $conditions[] = '`owner` = %s';
                $params[] = (string) $value;
            }
        }
        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = $this->buildSearchCondition(['key'], $search);
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY `key` ASC, `id` ASC';
        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        return [
            'id' => (int) $rowData['id'],
            't1' => (string) ($rowData['key'] ?? ''),
            't2' => [
                ['text' => $this->kindLabel((string) ($rowData['kind'] ?? '')), 'class' => 'muted'],
                ['text' => $this->ownerText($rowData), 'class' => 'muted'],
            ],
            'stateStyle' => null,
        ];
    }

    /** Klíč je titulek hlavičky — Přehled ho neopakuje (#140 D26). */
    protected function detailTabs(array $record): array
    {
        return [$this->propertiesTab([[
            'title' => $this->text('groupAddressKey', 'Address key'),
            'items' => [
                ['label' => $this->columnLabel('kind', 'Kind'), 'value' => $this->kindLabel((string) ($record['kind'] ?? ''))],
                ['label' => $this->columnLabel('owner', 'Owner'), 'value' => $this->ownerText($record)],
                ['label' => $this->columnLabel('created', 'Created'), 'value' => $this->formatDateTime($record['created'] ?? null) ?? ''],
            ],
        ]])];
    }

    public function getFilters(): array
    {
        $kinds = [];
        $kindDefs = $this->config?->cfgItem(self::KINDS_CFG_ITEM);
        foreach (is_array($kindDefs) ? $kindDefs : [] as $id => $def) {
            $kinds[] = ['value' => (string) $id, 'label' => (string) ($def['name'] ?? $id)];
        }
        $owners = [];
        foreach (AddressKeyOwners::fromConfig($this->config)->ids() as $id) {
            $owners[] = ['value' => $id, 'label' => $id];
        }
        return [
            ['id' => 'kind', 'label' => $this->columnLabel('kind', 'Kind'), 'type' => 'select', 'keyword' => 'kind', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $kinds],
            ['id' => 'owner', 'label' => $this->columnLabel('owner', 'Owner'), 'type' => 'select', 'keyword' => 'owner', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $owners],
        ];
    }

    /** Registr je jen ke čtení — žádné Add / Open. */
    public function getToolbarActions(?array $selectedRow): array
    {
        return [];
    }

    private function kindLabel(string $kind): string
    {
        $defs = $this->config?->cfgItem(self::KINDS_CFG_ITEM);
        if (is_array($defs) && isset($defs[$kind]['name'])) {
            return (string) $defs[$kind]['name'];
        }
        return $kind;
    }

    /** @param array<string, mixed> $row */
    private function ownerText(array $row): string
    {
        $owner = (string) ($row['owner'] ?? '');
        if ($owner === ReservedNames::OWNER) {
            return $owner;
        }
        return $this->text('ownerRow', '{owner}, row {id}', ['owner' => $owner, 'id' => (int) ($row['owner_id'] ?? 0)]);
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText(self::LABELS_CFG_ITEM, $key, $englishFallback, $params);
    }
}
