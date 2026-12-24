<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Form\Lookup\LookupItem;
use Shipard\Core\Form\Lookup\TableLookup;

/**
 * Lookup daňových skupin (#223): hledá v názvu a kódu mezi živými
 * skupinami, základní první. Vybraná skupina se dohledá v jakémkoli stavu —
 * položka smí nést i archivovanou.
 */
class VatGroupsLookup extends TableLookup
{
    public function search(string $q, array $filter, int $limit): array
    {
        if ($this->db === null) {
            return [];
        }
        $q = trim($q);

        $sql = 'SELECT `id`, `code`, `name` FROM `' . VatGroupDocument::TABLE . '`'
            . ' WHERE `docState` IN %in';
        $args = [VatGroupDocument::LIVE_STATES];
        if ($q !== '') {
            [$searchSql, $searchArgs] = SearchCondition::anyContains(['`name`', '`code`'], $q);
            $sql .= ' AND ' . $searchSql;
            $args = [...$args, ...$searchArgs];
        }
        $rows = $this->db->fetchAll(
            $sql . ' ORDER BY `sort_order` ASC, `name` ASC, `id` ASC LIMIT %i',
            ...[...$args, $limit],
        );
        return array_map(fn($r) => $this->buildItem($r), $rows);
    }

    public function resolve(array $ids): array
    {
        if ($this->db === null || $ids === []) {
            return [];
        }
        $intIds = array_filter(array_map('intval', $ids), fn($v) => $v > 0);
        if ($intIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT `id`, `code`, `name` FROM `' . VatGroupDocument::TABLE . '` WHERE `id` IN %in',
            array_values($intIds),
        );
        return array_map(fn($r) => $this->buildItem($r), $rows);
    }

    /** @param array<string, mixed> $row */
    private function buildItem(array $row): LookupItem
    {
        $name = trim((string) ($row['name'] ?? ''));
        $code = trim((string) ($row['code'] ?? ''));

        return new LookupItem(
            id: (int) $row['id'],
            primary: $name !== '' ? $name : ($code !== '' ? $code : '#' . $row['id']),
            secondary: $code !== '' && $name !== '' ? $code : null,
        );
    }
}
