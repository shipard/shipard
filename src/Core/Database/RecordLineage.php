<?php

declare(strict_types=1);

namespace Shipard\Core\Database;

/**
 * Kontrakt původu záznamu (#185 D70): sloupce `source_kind` + `source_ref`
 * říkají, odkud řádek pochází — druh zdroje a klíč ve zdroji. Tvar je ve
 * všech tabulkách stejný:
 *
 *   - `source_kind` — `enumString(40)`, nullable, `system`, skupina `lineage`
 *   - `source_ref`  — `varchar(60)`, nullable, `system`, skupina `lineage`
 *   - index `idx_source` nad dvojicí (unikátní jen tam, kde dvojice slouží
 *     jako klíč idempotence)
 *
 * Jiný význam pod těmito jmény není dovolený; tabulky, které `source_kind`
 * nesly dřív s jiným významem, jsou vyjmenované v {@see self::OTHER_MEANING}.
 * Nad všemi definicemi to hlídá `RecordLineageContractTest`.
 */
final class RecordLineage
{
    public const KIND_COLUMN = 'source_kind';
    public const REF_COLUMN = 'source_ref';
    public const KIND_LENGTH = 40;
    public const REF_LENGTH = 60;
    public const GROUP = 'lineage';
    public const INDEX = 'idx_source';

    /** Předpona druhu zdroje, který zapisuje import a převodník. */
    public const IMPORT_PREFIX = 'import.';

    /**
     * Tabulky, kde `source_kind` znamená něco jiného než původ záznamu —
     * tabulka → proč. Nová tabulka sem nepatří: pro jiný význam jiné jméno.
     */
    public const OTHER_MEANING = [
        'economy_accounting_journal' => 'polymorfní zdroj zápisu deníku (doklad / bankovní transakce)',
        'economy_accbal_ledger'      => 'polymorfní zdroj saldo pohybu, kopie z deníku',
        'base_registry_documents'    => 'způsob vzniku dokumentu spisovny, povinný s výchozí hodnotou',
        'imports_core_sources'       => 'druh cizího systému zdroje převodu',
    ];

    /** Má tabulka oba sloupce původu v kontraktním tvaru a index nad nimi? */
    public static function has(string $tableName, TableDefinition $definition): bool
    {
        return self::columnsOf($definition) === [self::KIND_COLUMN, self::REF_COLUMN]
            && !isset(self::OTHER_MEANING[$tableName])
            && self::violations($tableName, $definition) === [];
    }

    /**
     * Druh zdroje, pod kterým převodník zapisuje původ řádků z konektoru
     * daného druhu (`import.<druh zdroje>`).
     */
    public static function importKind(string $connectorKind): string
    {
        return self::IMPORT_PREFIX . $connectorKind;
    }

    /**
     * @return list<string> porušení kontraktu, prázdné = v pořádku. Tabulka
     *         bez sloupců původu a tabulka z {@see self::OTHER_MEANING}
     *         kontrakt neporušuje.
     */
    public static function violations(string $tableName, TableDefinition $definition): array
    {
        $present = self::columnsOf($definition);
        if ($present === [] || isset(self::OTHER_MEANING[$tableName])) {
            return [];
        }

        $violations = [];
        foreach ([self::KIND_COLUMN, self::REF_COLUMN] as $column) {
            if (!in_array($column, $present, true)) {
                $violations[] = "{$tableName}: column '{$column}' is missing — record lineage is the pair "
                    . self::KIND_COLUMN . ' + ' . self::REF_COLUMN;
            }
        }

        foreach ($definition->columns as $column) {
            if (!$column instanceof ColumnDefinition) {
                continue;
            }
            if ($column->id === self::KIND_COLUMN) {
                array_push($violations, ...self::shapeViolations($tableName, $column, 'enumString', self::KIND_LENGTH));
            } elseif ($column->id === self::REF_COLUMN) {
                array_push($violations, ...self::shapeViolations($tableName, $column, 'varchar', self::REF_LENGTH));
            }
        }

        if (count($present) === 2 && !self::hasIndex($definition)) {
            $violations[] = "{$tableName}: index '" . self::INDEX . "' over ("
                . self::KIND_COLUMN . ', ' . self::REF_COLUMN . ') is missing';
        }
        return $violations;
    }

    /** @return list<string> sloupce původu, které tabulka má, v pořadí kontraktu */
    private static function columnsOf(TableDefinition $definition): array
    {
        $ids = [];
        foreach ($definition->columns as $column) {
            if ($column instanceof ColumnDefinition) {
                $ids[$column->id] = true;
            }
        }
        return array_values(array_filter(
            [self::KIND_COLUMN, self::REF_COLUMN],
            static fn (string $id): bool => isset($ids[$id]),
        ));
    }

    /** @return list<string> */
    private static function shapeViolations(string $tableName, ColumnDefinition $column, string $type, int $length): array
    {
        $where = "{$tableName}.{$column->id}";
        $violations = [];
        if ($column->type !== $type || $column->length !== $length) {
            $violations[] = "{$where}: must be {$type}({$length}), got {$column->type}("
                . ($column->length ?? '–') . ')';
        }
        if (!$column->nullable) {
            $violations[] = "{$where}: must be nullable — a row without lineage belongs to people";
        }
        if (!$column->system) {
            $violations[] = "{$where}: must be a system column";
        }
        if ($column->group !== self::GROUP) {
            $violations[] = "{$where}: must be in the column group '" . self::GROUP . "'";
        }
        return $violations;
    }

    private static function hasIndex(TableDefinition $definition): bool
    {
        foreach ($definition->indexes as $index) {
            if (!$index instanceof IndexDefinition || $index->id !== self::INDEX) {
                continue;
            }
            return in_array($index->type, ['index', 'unique'], true)
                && array_column($index->columns, 'column') === [self::KIND_COLUMN, self::REF_COLUMN];
        }
        return false;
    }
}
