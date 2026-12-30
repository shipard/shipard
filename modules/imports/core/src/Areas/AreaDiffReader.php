<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Maps\CreateInputs;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\PendingEntries;
use Shipard\Module\Imports\Core\Maps\TargetTables;

/**
 * Čtení podkladů plánu převodu oblasti (#185 task U4): **jeden dotaz na
 * položky mapy a jeden na cílovou tabulku** — řádky s původem druhu zdroje,
 * jejichž klíč ve zdroji je položkou mapy oblasti (D79), a řádky, které
 * drží klíč některého schváleného „založit“. Oblast se
 * závislými tabulkami (etapa 3b) přidá **jeden dotaz na každou z nich**:
 * řádky s původem druhu zdroje pod řádky oblasti, které převodníku patří.
 * Výpočet dělá {@see AreaDiff}.
 *
 * **Cíl se s mapou páruje poddotazem nad tabulkou položek mapy**
 * ({@see self::ENTRY_KEYS}), ne seznamem klíčů v dotazu — mapa osob má
 * tisíce položek. Klíč položky má binární collation, takže se `source_ref`
 * s ním porovnává přesně (`A1` není `a1`).
 */
final class AreaDiffReader
{
    /** Stavy sady `core.system.docStatesArchive` mimo živé — záloha bez konfigurace. */
    private const DEFAULT_ARCHIVED = [70, 90];

    /** Stav koše téže sady — záloha bez konfigurace. */
    private const DEFAULT_TRASH = [90];

    /** Klíče položek mapy — i položek mimo snímek, mapa položky nemaže. Parametr: id mapy. */
    private const ENTRY_KEYS = '(SELECT [source_key] FROM [' . MapStore::ENTRIES . '] WHERE [map] = %i)';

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
     * @param MapDefinition|null $mapDefinition definice mapy od konektoru —
     *        kvůli vstupům založení (D127): hodnoty, které k „založit“
     *        doplnil člověk, se přidají k hodnotám konektoru a chybějící
     *        povinný vstup položku označí ({@see PendingEntries::INPUT_MISSING})
     * @param ConversionPlan|null $plan plán převodu — odkaz do volitelné
     *        oblasti, která se nepřevádí, je prázdná hodnota, ne nález
     *        ({@see ValueReferences::emptiesValue()}, D159)
     * @throws \LogicException cílová nebo závislá tabulka není aktivní, nemá klíč nebo původ
     */
    public function read(array $map, string $sourceKind, ?PlanArea $area = null, ?MapDefinition $mapDefinition = null, ?ConversionPlan $plan = null): AreaDiff
    {
        $withInputs = $mapDefinition !== null && $mapDefinition->createInputs !== [];
        $children = $area?->children ?? [];
        $table = (string) $map['target_table'];
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($definition === null || $keyColumn === null || $keyColumn === '' || !RecordLineage::has($table, $definition)) {
            throw new \LogicException("Target table '{$table}' cannot be converted: it needs an exchangeKey and the record lineage.");
        }
        $kind = RecordLineage::importKind($sourceKind);
        $mapId = (int) $map['id'];

        $entries = [];
        $keys = [];
        $columns = ['id' => true, $keyColumn => true, RecordLineage::KIND_COLUMN => true, RecordLineage::REF_COLUMN => true];
        $known = [];
        foreach ($definition->columns as $column) {
            $known[$column->id] = true;
        }
        $childKnown = [];
        foreach ($children as $child) {
            foreach (($this->tables[$child->table] ?? null)?->columns ?? [] as $column) {
                $childKnown[$child->table][$column->id] = true;
            }
        }
        $childColumns = [];
        // Cíl schváleného „zmapovat“ se ověří v témže dotazu (#195 D151) —
        // pravidlo existence je jednou v `TargetTables`, ne po položkách.
        [$missingSql, $missingArgs] = (new TargetTables($this->db, $this->tables))->targetMissingCondition($table, 'e');
        foreach ($this->db->fetchAll(
            'SELECT e.[id], e.[source_key], e.[source_label], e.[action], e.[state], e.[present], e.[need], e.[target_ref], e.[create_values],'
            . ' e.[create_children], e.[create_blocked], e.[create_archived], e.[' . MapStore::CREATE_KEY . ']' . ($withInputs ? ', e.[' . CreateInputs::COLUMN . ']' : '')
            . ', (' . $missingSql . ') AS [target_missing]'
            . ' FROM [' . MapStore::ENTRIES . '] e WHERE e.[map] = %i ORDER BY e.[source_key]',
            ...[...$missingArgs, $mapId],
        ) as $row) {
            foreach (['create_values', 'create_children'] as $json) {
                $values = is_string($row[$json] ?? null) ? json_decode($row[$json], true) : null;
                $row[$json] = is_array($values) ? $values : null;
            }
            if ($withInputs && $row['create_values'] !== null) {
                // Vstupy založení jdou dál jako hodnoty konektoru — odkaz se
                // vyhodnotí s ostatními, změněný vstup je aktualizace řádku.
                $inputs = CreateInputs::stored($row);
                $row['create_values'] = CreateInputs::values($mapDefinition, $this->tables, $inputs) + $row['create_values'];
                $row[PendingEntries::INPUT_MISSING] = CreateInputs::missing($mapDefinition, $inputs);
            }
            unset($row[CreateInputs::COLUMN]);
            // Sloupec, který tabulka ve zdroji dat nemá (rozšíření vypnutého
            // modulu), se vynechá už tady — plán i zápis pak vidí totéž.
            if ($row['create_values'] !== null) {
                $row['create_values'] = array_intersect_key($row['create_values'], $known);
                // Klíč, který položce dal člověk (řešení konfliktu, #225 D12), nahrazuje
                // klíč z hodnot konektoru — **jediné místo**: plán, zápis i další
                // Převést pak vidí týž klíč a přejmenovaný řádek není `keyChanged`.
                $renamed = MapStore::createKeyOf($row);
                if ($renamed !== null) {
                    $row['create_values'][$keyColumn] = $renamed;
                }
            }
            foreach ($children as $child) {
                if (!is_array($row['create_children'][$child->table] ?? null) || !isset($childKnown[$child->table])) {
                    continue;
                }
                foreach ($row['create_children'][$child->table] as $position => $childRow) {
                    if (is_array($childRow['values'] ?? null)) {
                        $row['create_children'][$child->table][$position]['values'] = array_intersect_key($childRow['values'], $childKnown[$child->table]);
                    }
                }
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
                $columns[(string) $column] = true;
            }
            $key = is_scalar($row['create_values'][$keyColumn] ?? null) ? trim((string) $row['create_values'][$keyColumn]) : '';
            if ($key !== '') {
                $keys[$key] = true;
            }
        }

        // Odkazy v hodnotách → id záznamů cíle; co vyřešit nejde, je nález (D102, D103),
        // kromě odkazu do volitelné oblasti, která se nepřevádí — prázdná hodnota (D159).
        // U oblasti se stromem smí odkaz sloupce stromu do vlastní mapy čekat (D123).
        $treeColumn = $area?->treeColumn;
        // Odkaz, který smí teď zůstat prázdný (#225 D7) — způsob oblasti
        // `unless` se čte jen u oblasti, která pravidlo má.
        $soft = $area === null || $area->emptyReferences === null
            ? []
            : $area->softReferences((new AreaStore($this->db))->mode(...));
        [$entries, $unresolved] = (new ValueReferences($this->db, $this->tables, $this->archivedStates(...), $this->trashStates(...)))
            ->resolve(
                $entries,
                $table,
                $children,
                (int) ($map['source'] ?? 0),
                $sourceKind,
                treeColumn: $treeColumn,
                ownMap: $treeColumn === null ? null : (string) ($map['map_id'] ?? ''),
                plan: $plan,
                soft: $soft,
            );
        if ($treeColumn !== null) {
            // Pořadí zápisu potřebuje uložený nadřazený řádek i tam, kde ho konektor nedává.
            $columns[$treeColumn] = true;
        }

        $stateColumn = $definition->docStates?->stateColumn;
        if ($stateColumn !== null) {
            $columns[$stateColumn] = true;
        }
        // Řádky oblasti = původ druhu zdroje s klíčem některé položky mapy
        // (D79) — i položky mimo snímek, mapa položky nemaže. Mapa bez
        // položek žádné řádky s původem nemá.
        $where = [];
        $args = [];
        if ($entries !== []) {
            $where[] = '([' . RecordLineage::KIND_COLUMN . '] = %s AND [' . RecordLineage::REF_COLUMN . '] IN ' . self::ENTRY_KEYS . ')';
            array_push($args, $kind, $mapId);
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
        $refs = [];
        foreach ($entries as $entry) {
            $refs[(string) $entry['source_key']] = true;
        }

        return AreaDiff::compute(
            $entries,
            $targetRows,
            $kind,
            $keyColumn,
            $stateColumn,
            $this->archivedStates($definition),
            $children,
            $this->childRows($children, $childColumns, $targetRows, $table, $mapId, $kind, $refs),
            $unresolved,
            $treeColumn,
            $this->trashStates($definition),
            $this->childTrash($children),
        );
    }

    /**
     * Kolik řádků cílové tabulky má původ z položek mapy (pravidlo párování
     * D79, v jakémkoli stavu řádku) — v oblasti, která se ze zdroje neplní,
     * jsou to data z jiného způsobu (D89). Jeden dotaz, počítá databáze;
     * klíče se porovnávají přesně (binární collation klíče položky).
     * Tabulka, která není aktivní nebo původ nenese, žádné takové řádky
     * nemá.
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
        $entry = 'SELECT 1 FROM [' . MapStore::ENTRIES . '] e WHERE e.[map] = %i'
            . ' AND e.[source_key] = t.[' . RecordLineage::REF_COLUMN . ']';
        $args = [(int) $map['id']];
        if ($exceptApprovedCreates) {
            $entry .= ' AND NOT (e.[state] = %s AND COALESCE(e.[action], %s) = %s)';
            array_push($args, EntryState::Approved->value, '', EntryAction::Create->value);
        }
        return (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM %n t WHERE t.[' . RecordLineage::KIND_COLUMN . '] = %s AND EXISTS (' . $entry . ')',
            $table,
            RecordLineage::importKind($sourceKind),
            ...$args,
        );
    }

    /**
     * Kolik položek mapy ve snímku je schválené „zmapovat“ na cíl, který
     * v cílové tabulce není (#195 D151) — pro oblast bez plánu převodu
     * (způsob „ručně“), kde nález nejde z {@see read()}. Jeden dotaz,
     * pravidlo dává {@see TargetTables::targetMissingCondition()}.
     *
     * @param array<string, mixed> $map řádek mapy oblasti
     */
    public function targetMissingCount(array $map): int
    {
        [$sql, $args] = (new TargetTables($this->db, $this->tables))->targetMissingCondition((string) $map['target_table'], 'e');
        return (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM [' . MapStore::ENTRIES . '] e WHERE e.[map] = %i AND e.[present] = 1 AND ' . $sql,
            ...[(int) $map['id'], ...$args],
        );
    }

    /**
     * Řádky závislých tabulek s původem druhu zdroje pod řádky oblasti,
     * které převodníku patří — jeden dotaz na tabulku. Nadřazené řádky
     * vybírá poddotaz stejným pravidlem jako {@see read()}, ne seznam id.
     *
     * @param list<PlanChild> $children
     * @param array<string, array<string, true>> $childColumns tabulka → sloupce hodnot konektoru
     * @param list<array<string, mixed>> $targetRows řádky tabulky oblasti
     * @param string $table tabulka oblasti
     * @param array<string, true> $refs klíče položek mapy — jen jejich řádky oblasti patří
     * @return array<string, list<array<string, mixed>>>
     * @throws \LogicException závislá tabulka není aktivní nebo nemá původ
     */
    private function childRows(array $children, array $childColumns, array $targetRows, string $table, int $mapId, string $kind, array $refs): array
    {
        if ($children === []) {
            return [];
        }
        // Bez řádku oblasti s původem z mapy není na co se ptát.
        $parents = false;
        foreach ($targetRows as $row) {
            if ((string) ($row[RecordLineage::KIND_COLUMN] ?? '') === $kind
                && isset($refs[(string) ($row[RecordLineage::REF_COLUMN] ?? '')])) {
                $parents = true;
                break;
            }
        }

        $rows = [];
        foreach ($children as $child) {
            $definition = $this->tables[$child->table] ?? null;
            if ($definition === null || !RecordLineage::has($child->table, $definition)) {
                throw new \LogicException("Child table '{$child->table}' cannot be converted: it needs the record lineage.");
            }
            if (!$parents) {
                continue;
            }
            $columns = ['id' => true, $child->foreignKey => true, RecordLineage::KIND_COLUMN => true, RecordLineage::REF_COLUMN => true];
            // Stav řádku: závislý řádek v koši není zmizelý záznam.
            if ($definition->docStates !== null) {
                $columns[$definition->docStates->stateColumn] = true;
            }
            foreach ($definition->columns as $column) {
                if (isset($childColumns[$child->table][$column->id])) {
                    $columns[$column->id] = true;
                }
            }
            $rows[$child->table] = $this->db->fetchAll(
                'SELECT %n FROM %n WHERE [' . RecordLineage::KIND_COLUMN . '] = %s AND %n IN ('
                . 'SELECT [id] FROM %n WHERE [' . RecordLineage::KIND_COLUMN . '] = %s'
                . ' AND [' . RecordLineage::REF_COLUMN . '] IN ' . self::ENTRY_KEYS
                . ') ORDER BY [id]',
                array_keys($columns),
                $child->table,
                $kind,
                $child->foreignKey,
                $table,
                $kind,
                $mapId,
            );
        }
        return $rows;
    }

    /**
     * Koš závislých tabulek oblasti: tabulka → sloupec stavu a stavy koše.
     * Tabulka bez stavů (nebo neaktivní) koš nemá — její řádek se maže.
     *
     * @param list<PlanChild> $children
     * @return array<string, array{column: string, states: list<int>}>
     */
    private function childTrash(array $children): array
    {
        $trash = [];
        foreach ($children as $child) {
            $definition = $this->tables[$child->table] ?? null;
            if ($definition?->docStates === null) {
                continue;
            }
            $trash[$child->table] = [
                'column' => $definition->docStates->stateColumn,
                'states' => $this->trashStates($definition),
            ];
        }
        return $trash;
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

    /**
     * Stavy koše sady stavů tabulky — podmnožina {@see archivedStates()}.
     * Záznam držený v archivu (D142) v koši být nemá: převod ho vrací do
     * archivu a odkaz na něj do té doby vyřešit nejde.
     *
     * @return list<int>
     */
    public function trashStates(TableDefinition $definition): array
    {
        if ($definition->docStates === null) {
            return [];
        }
        $cfg = $this->config?->cfgItem($definition->docStates->cfgItem);
        if (!is_array($cfg)) {
            return self::DEFAULT_TRASH;
        }
        return array_values(DocStateConfig::fromCfgItem($cfg)->getViewGroupStates('trash'));
    }
}
