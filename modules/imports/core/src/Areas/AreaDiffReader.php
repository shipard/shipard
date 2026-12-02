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
 * položky mapy a jeden na cílovou tabulku** — řádky s původem druhu zdroje
 * a řádky, které drží klíč některého schváleného „založit“. Výpočet dělá
 * {@see AreaDiff}.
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
     * @throws \LogicException cílová tabulka není aktivní, nemá klíč nebo původ
     */
    public function read(array $map, string $sourceKind): AreaDiff
    {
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
        foreach ($this->db->fetchAll(
            'SELECT [id], [source_key], [source_label], [action], [state], [present], [create_values]'
            . ' FROM [' . MapStore::ENTRIES . '] WHERE [map] = %i ORDER BY [source_key]',
            (int) $map['id'],
        ) as $row) {
            $values = is_string($row['create_values'] ?? null) ? json_decode($row['create_values'], true) : null;
            $row['create_values'] = is_array($values) ? $values : null;
            $entries[] = $row;

            $create = (string) $row['state'] === EntryState::Approved->value
                && (string) ($row['action'] ?? '') === EntryAction::Create->value;
            if (!$create || $row['create_values'] === null) {
                continue;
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
        $sql = ['SELECT %n', array_keys($columns), 'FROM %n', $table, 'WHERE ([' . RecordLineage::KIND_COLUMN . '] = %s', $kind];
        if ($keys !== []) {
            $sql[] = 'OR %n IN %in';
            $sql[] = $keyColumn;
            $sql[] = array_map('strval', array_keys($keys));
        }
        $sql[] = ') ORDER BY [id]';

        return AreaDiff::compute(
            $entries,
            $this->db->fetchAll(...$sql),
            $kind,
            $keyColumn,
            $stateColumn,
            $this->archivedStates($definition),
        );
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
