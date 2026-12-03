<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapStore;

/**
 * Čtení podkladů plánu převodu oblasti (#185 task U4): **jeden dotaz na
 * položky mapy a jeden na cílovou tabulku** — řádky s původem druhu zdroje,
 * jejichž klíč ve zdroji je položkou mapy oblasti (D79), a řádky, které
 * drží klíč některého schváleného „založit“. Oblast se
 * závislými tabulkami (etapa 3b) přidá **jeden dotaz na každou z nich**:
 * řádky s původem druhu zdroje pod řádky oblasti, které převodníku patří.
 * Výpočet dělá {@see AreaDiff}.
 */
final class AreaDiffReader
{
    /** Stavy sady `core.system.docStatesArchive` mimo živé — záloha bez konfigurace. */
    private const DEFAULT_ARCHIVED = [70, 90];

    /** @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly array $tables,
        private readonly ?ConfigRuntime $config = null,
    ) {
    }

    /**
     * @param array<string, mixed> $map řádek mapy oblasti
     * @param string $sourceKind druh zdroje převodu (id konektoru)
     * @param PlanArea|null $area oblast mapy — kvůli závislým tabulkám;
     *        `null` = plán jen nad tabulkou oblasti
     * @throws \LogicException cílová nebo závislá tabulka není aktivní, nemá klíč nebo původ
     */
    public function read(array $map, string $sourceKind, ?PlanArea $area = null): AreaDiff
    {
        $children = $area?->children ?? [];
        $table = (string) $map['target_table'];
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($definition === null || $keyColumn === null || $keyColumn === '' || !RecordLineage::has($table, $definition)) {
            throw new \LogicException("Target table '{$table}' cannot be converted: it needs an exchangeKey and the record lineage.");
        }
        $kind = RecordLineage::importKind($sourceKind);

        $entries = [];
        $keys = [];
        $columns = ['id' => true, $keyColumn => true, RecordLineage::KIND_COLUMN => true, RecordLineage::REF_COLUMN => true];
        $known = [];
        foreach ($definition->columns as $column) {
            $known[$column->id] = true;
        }
        $childColumns = [];
        foreach ($this->db->fetchAll(
            'SELECT [id], [source_key], [source_label], [action], [state], [present], [create_values],'
            . ' [create_children], [create_blocked]'
            . ' FROM [' . MapStore::ENTRIES . '] WHERE [map] = %i ORDER BY [source_key]',
            (int) $map['id'],
        ) as $row) {
            foreach (['create_values', 'create_children'] as $json) {
                $values = is_string($row[$json] ?? null) ? json_decode($row[$json], true) : null;
                $row[$json] = is_array($values) ? $values : null;
            }
            $entries[] = $row;

            $create = (string) $row['state'] === EntryState::Approved->value
                && (string) ($row['action'] ?? '') === EntryAction::Create->value;
            if (!$create || $row['create_values'] === null) {
                continue;
            }
            // Porovnávají se sloupce, které konektor u závislých řádků dává.
            foreach ($children as $child) {
                foreach (is_array($row['create_children'][$child->table] ?? null) ? $row['create_children'][$child->table] : [] as $childRow) {
                    foreach (array_keys(is_array($childRow['values'] ?? null) ? $childRow['values'] : []) as $column) {
                        $childColumns[$child->table][(string) $column] = true;
                    }
                }
            }
            foreach (array_keys($row['create_values']) as $column) {
                if (isset($known[$column])) {
                    $columns[(string) $column] = true;
                }
            }
            $key = trim((string) ($row['create_values'][$keyColumn] ?? ''));
            if ($key !== '') {
                $keys[$key] = true;
            }
        }

        $stateColumn = $definition->docStates?->stateColumn;
        if ($stateColumn !== null) {
            $columns[$stateColumn] = true;
        }
        // Řádky oblasti = původ druhu zdroje s klíčem některé položky mapy
        // (D79) — i položky mimo snímek, mapa položky nemaže. Mapa bez
        // položek žádné řádky s původem nemá.
        $refs = array_map(static fn (array $entry): string => (string) $entry['source_key'], $entries);
        $where = [];
        $args = [];
        if ($refs !== []) {
            $where[] = '([' . RecordLineage::KIND_COLUMN . '] = %s AND [' . RecordLineage::REF_COLUMN . '] IN %in)';
            array_push($args, $kind, $refs);
        }
        if ($keys !== []) {
            $where[] = '%n IN %in';
            array_push($args, $keyColumn, array_map('strval', array_keys($keys)));
        }
        $targetRows = $where === [] ? [] : $this->db->fetchAll(
            'SELECT %n FROM %n WHERE ' . implode(' OR ', $where) . ' ORDER BY [id]',
            array_keys($columns),
            $table,
            ...$args,
        );

        return AreaDiff::compute(
            $entries,
            $targetRows,
            $kind,
            $keyColumn,
            $stateColumn,
            $this->archivedStates($definition),
            $children,
            $this->childRows($children, $childColumns, $targetRows, $kind, array_fill_keys($refs, true)),
        );
    }

    /**
     * Kolik řádků cílové tabulky má původ z položek mapy (pravidlo párování
     * D79, v jakémkoli stavu řádku) — v oblasti, která se ze zdroje neplní,
     * jsou to data z jiného způsobu (D89). Dva dotazy; klíče se porovnávají
     * přesně, collation sloupce původu dává jen kandidáty. Tabulka, která
     * není aktivní nebo původ nenese, žádné takové řádky nemá.
     *
     * Ve způsobu „výchozí Shipardu“ (D91) do oblasti patří řádky položek
     * se **schváleným „založit“** — vlastní záznamy navíc k výchozím
     * datům; o ně se stará plán převodu, ne tohle pravidlo.
     *
     * @param array<string, mixed> $map řádek mapy oblasti
     * @param string $sourceKind druh zdroje převodu (id konektoru)
     * @param bool $exceptApprovedCreates nepočítat řádky položek se
     *        schváleným „založit“
     */
    public function lineageRows(array $map, string $sourceKind, bool $exceptApprovedCreates = false): int
    {
        $table = (string) $map['target_table'];
        $definition = $this->tables[$table] ?? null;
        if ($definition === null || !RecordLineage::has($table, $definition)) {
            return 0;
        }
        $refs = [];
        foreach ($this->db->fetchAll(
            'SELECT [source_key], [state], [action] FROM [' . MapStore::ENTRIES . '] WHERE [map] = %i',
            (int) $map['id'],
        ) as $row) {
            $create = (string) $row['state'] === EntryState::Approved->value
                && (string) ($row['action'] ?? '') === EntryAction::Create->value;
            if (!$exceptApprovedCreates || !$create) {
                $refs[(string) $row['source_key']] = true;
            }
        }
        if ($refs === []) {
            return 0;
        }
        $count = 0;
        foreach ($this->db->fetchAll(
            'SELECT %n FROM %n WHERE %n = %s',
            RecordLineage::REF_COLUMN,
            $table,
            RecordLineage::KIND_COLUMN,
            RecordLineage::importKind($sourceKind),
        ) as $row) {
            $count += isset($refs[(string) ($row[RecordLineage::REF_COLUMN] ?? '')]) ? 1 : 0;
        }
        return $count;
    }

    /**
     * Řádky závislých tabulek s původem druhu zdroje pod řádky oblasti,
     * které převodníku patří — jeden dotaz na tabulku.
     *
     * @param list<PlanChild> $children
     * @param array<string, array<string, true>> $childColumns tabulka → sloupce hodnot konektoru
     * @param list<array<string, mixed>> $targetRows řádky tabulky oblasti
     * @param array<string, true> $refs klíče položek mapy — jen jejich řádky oblasti patří
     * @return array<string, list<array<string, mixed>>>
     * @throws \LogicException závislá tabulka není aktivní nebo nemá původ
     */
    private function childRows(array $children, array $childColumns, array $targetRows, string $kind, array $refs): array
    {
        if ($children === []) {
            return [];
        }
        $parents = [];
        foreach ($targetRows as $row) {
            if ((string) ($row[RecordLineage::KIND_COLUMN] ?? '') === $kind
                && isset($refs[(string) ($row[RecordLineage::REF_COLUMN] ?? '')])) {
                $parents[] = (int) $row['id'];
            }
        }

        $rows = [];
        foreach ($children as $child) {
            $definition = $this->tables[$child->table] ?? null;
            if ($definition === null || !RecordLineage::has($child->table, $definition)) {
                throw new \LogicException("Child table '{$child->table}' cannot be converted: it needs the record lineage.");
            }
            if ($parents === []) {
                continue;
            }
            $columns = ['id' => true, $child->foreignKey => true, RecordLineage::KIND_COLUMN => true, RecordLineage::REF_COLUMN => true];
            foreach ($definition->columns as $column) {
                if (isset($childColumns[$child->table][$column->id])) {
                    $columns[$column->id] = true;
                }
            }
            $rows[$child->table] = $this->db->fetchAll(
                'SELECT %n FROM %n WHERE [' . RecordLineage::KIND_COLUMN . '] = %s AND %n IN %in ORDER BY [id]',
                array_keys($columns),
                $child->table,
                $kind,
                $child->foreignKey,
                $parents,
            );
        }
        return $rows;
    }

    /**
     * Stavy, ve kterých řádek není živý — archiv a koš sady stavů tabulky.
     *
     * @return list<int>
     */
    public function archivedStates(TableDefinition $definition): array
    {
        if ($definition->docStates === null) {
            return [];
        }
        $cfg = $this->config?->cfgItem($definition->docStates->cfgItem);
        if (!is_array($cfg)) {
            return self::DEFAULT_ARCHIVED;
        }
        $states = DocStateConfig::fromCfgItem($cfg);
        return array_values(array_merge($states->getViewGroupStates('archive'), $states->getViewGroupStates('trash')));
    }
}
