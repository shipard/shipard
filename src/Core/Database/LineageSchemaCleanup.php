<?php

declare(strict_types=1);

namespace Shipard\Core\Database;

/**
 * Jednorázový úklid schématu před srovnáním v `ds-upgrade` (#185 D70, D77):
 * srovnání schématu sloupce ani indexy nemaže a nepřejmenovává, takže to,
 * co sjednocení původu záznamu zrušilo nebo přejmenovalo, srovná tento krok.
 *
 *   - Odchozí pošta: `source_module` → `origin_module`, `source_ref` →
 *     `origin_ref`, index `idx_source_ref` → `idx_origin_ref`
 *   - Odeslaná pošta: pryč `import_ref` a `unq_import_ref`
 *   - osoby a položky: pryč `source_imported_at`
 *   - doklady: index `idx_source_ref` → `idx_source`
 *
 * Data se nepřevádějí (D77 — zdroje dat se po nasazení resetují). Krok je
 * idempotentní: plán vychází ze skutečných sloupců a indexů, na čistém
 * zdroji dat je prázdný.
 *
 * SMAZAT PO RESETU VŠECH ZDROJŮ DAT (D77) — i s voláním v `DsUpgradeCommand`
 * a testem.
 */
final class LineageSchemaCleanup
{
    /** Sloupce k přejmenování: tabulka → starý → nový. */
    private const RENAMED_COLUMNS = [
        'core_mail_outbox' => [
            'source_module' => 'origin_module',
            'source_ref'    => 'origin_ref',
        ],
    ];

    /** Indexy k přejmenování: tabulka → starý → nový. */
    private const RENAMED_INDEXES = [
        'core_mail_outbox' => ['idx_source_ref' => 'idx_origin_ref'],
        'docs_core_heads'  => ['idx_source_ref' => 'idx_source'],
    ];

    /** Zrušené indexy: tabulka → seznam. */
    private const DROPPED_INDEXES = [
        'core_mail_sent_messages' => ['unq_import_ref'],
    ];

    /** Zrušené sloupce: tabulka → seznam. */
    private const DROPPED_COLUMNS = [
        'core_mail_sent_messages' => ['import_ref'],
        'base_persons_persons'    => ['source_imported_at'],
        'economy_items'           => ['source_imported_at'],
    ];

    /** @return list<string> tabulky, kterých se úklid týká */
    public static function tables(): array
    {
        return array_values(array_unique([
            ...array_keys(self::RENAMED_COLUMNS),
            ...array_keys(self::RENAMED_INDEXES),
            ...array_keys(self::DROPPED_INDEXES),
            ...array_keys(self::DROPPED_COLUMNS),
        ]));
    }

    /**
     * Příkazy, které schéma srovnají — čistá funkce nad stavem databáze.
     * Indexy jdou před sloupci: index nad rušeným sloupcem by s ním zmizel
     * sám a jeho `DROP INDEX` by pak selhal.
     *
     * @param array<string, list<string>> $columns tabulka → existující sloupce (chybějící tabulka = bez klíče)
     * @param array<string, list<string>> $indexes tabulka → existující indexy
     * @return list<string> SQL v pořadí provedení, prázdné = není co dělat
     */
    public static function plan(array $columns, array $indexes): array
    {
        $sql = [];
        foreach (self::tables() as $table) {
            $hasColumn = array_fill_keys($columns[$table] ?? [], true);
            $hasIndex = array_fill_keys($indexes[$table] ?? [], true);
            if ($hasColumn === []) {
                continue;
            }

            // Starý i nový sloupec zároveň: mezistav po `ds-upgrade` bez
            // tohoto kroku — nový sloupec už existuje, starý se jen zahodí.
            $obsoleteColumns = self::DROPPED_COLUMNS[$table] ?? [];
            $renames = [];
            foreach (self::RENAMED_COLUMNS[$table] ?? [] as $old => $new) {
                if (!isset($hasColumn[$old])) {
                    continue;
                }
                if (isset($hasColumn[$new])) {
                    $obsoleteColumns[] = $old;
                } else {
                    $renames[$old] = $new;
                }
            }

            foreach (self::RENAMED_INDEXES[$table] ?? [] as $old => $new) {
                if (!isset($hasIndex[$old])) {
                    continue;
                }
                $sql[] = isset($hasIndex[$new])
                    ? "ALTER TABLE `{$table}` DROP INDEX `{$old}`"
                    : "ALTER TABLE `{$table}` RENAME INDEX `{$old}` TO `{$new}`";
            }
            foreach (self::DROPPED_INDEXES[$table] ?? [] as $index) {
                if (isset($hasIndex[$index])) {
                    $sql[] = "ALTER TABLE `{$table}` DROP INDEX `{$index}`";
                }
            }
            foreach ($renames as $old => $new) {
                $sql[] = "ALTER TABLE `{$table}` RENAME COLUMN `{$old}` TO `{$new}`";
            }
            foreach ($obsoleteColumns as $column) {
                if (isset($hasColumn[$column])) {
                    $sql[] = "ALTER TABLE `{$table}` DROP COLUMN `{$column}`";
                }
            }
        }
        return $sql;
    }

    /**
     * Přečte stav dotčených tabulek a plán provede.
     *
     * @return list<string> provedené příkazy (pro výpis `ds-upgrade`)
     */
    public static function run(DataSourceConnection $db): array
    {
        $columns = [];
        $indexes = [];
        foreach (self::tables() as $table) {
            $existing = array_keys($db->getTableColumns($table));
            if ($existing === []) {
                continue;
            }
            $columns[$table] = $existing;
            $indexes[$table] = $db->getTableIndexes($table);
        }

        $sql = self::plan($columns, $indexes);
        foreach ($sql as $statement) {
            $db->executeSQL($statement);
        }
        return $sql;
    }
}
