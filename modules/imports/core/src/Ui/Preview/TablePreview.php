<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewColumn;

/**
 * Náhled oblasti jako tabulka (#185 D99): živé řádky cílové tabulky ve
 * sloupcích z deklarace `preview.columns`. Nejvýš
 * {@see PreviewContext::ROWS_SHOWN} řádků, pak „a dalších N“; řádek
 * s původem převodu je odkaz na detail záznamu, má-li náhled viewer.
 *
 * Čte hromadně: počty, řádky a pro každý sloupec `count`, `list` a odkaz
 * na záznam jeden dotaz nad zobrazenými řádky.
 */
final class TablePreview implements AreaPreview
{
    /** Nejvýš tolik hodnot sloupce `list` se vypíše, pak „+N“. */
    private const LIST_SHOWN = 3;

    public function read(PreviewContext $context, AreaStatus $status): PreviewResult
    {
        $preview = $status->area->preview;
        $table = (string) $status->area->table;
        $definition = $context->tables[$table] ?? null;
        if ($preview === null || $definition === null) {
            return new PreviewResult();
        }
        $lineage = $context->hasLineage($table);
        $live = $context->live($table);

        $counts = $lineage
            ? $context->db->fetchRow(
                'SELECT COUNT(*) AS [total], COALESCE(SUM([' . RecordLineage::KIND_COLUMN . '] = %s), 0) AS [lineage]'
                . ' FROM %n WHERE ' . $live,
                $context->lineageKind(),
                $table,
            )
            : $context->db->fetchRow('SELECT COUNT(*) AS [total] FROM %n WHERE ' . $live, $table);
        $total = (int) ($counts['total'] ?? 0);

        // Sloupec z rozšíření modulu, který ve zdroji dat není, se vynechá.
        $columns = array_values(array_filter(
            $preview->columns,
            static fn (PreviewColumn $column): bool => $column->kind !== PreviewColumn::KIND_COLUMN
                || $context->column($table, (string) $column->column) !== null,
        ));

        $select = ['id' => true];
        foreach ($columns as $column) {
            if ($column->kind === PreviewColumn::KIND_COLUMN) {
                $select[(string) $column->column] = true;
                if ($column->fallback !== null && $context->column($table, $column->fallback) !== null) {
                    $select[$column->fallback] = true;
                }
            }
        }
        if ($lineage) {
            $select[RecordLineage::KIND_COLUMN] = true;
        }
        $rows = $total === 0 ? [] : $context->db->fetchAll(
            'SELECT %n FROM %n WHERE ' . $live . ' ORDER BY %n, [id] LIMIT %i',
            array_keys($select),
            $table,
            $definition->exchangeKey ?? 'id',
            PreviewContext::ROWS_SHOWN,
        );
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);

        $cells = [];
        foreach ($columns as $column) {
            $cells[$column->id()] = match ($column->kind) {
                PreviewColumn::KIND_COLUMN => $this->columnCells($context, $table, $column, $rows),
                PreviewColumn::KIND_COUNT => $this->countCells($context, $column, $ids),
                PreviewColumn::KIND_LIST => $this->listCells($context, $column, $ids),
                default => array_combine($ids, array_map($context->origin(...), $rows)),
            };
        }

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $line = [];
            foreach ($columns as $column) {
                $line[$column->id()] = $cells[$column->id()][$id] ?? '';
            }
            if ($preview->viewer !== null && $context->fromSource($row)) {
                $line['_action'] = [
                    'id'     => 'openRecord',
                    'kind'   => 'open_detail',
                    'target' => ['viewerId' => $preview->viewer, 'recordId' => $id],
                ];
            }
            $out[] = $line;
        }

        $header = [];
        foreach ($columns as $index => $column) {
            $header[] = array_filter([
                'id'    => $column->id(),
                'label' => $this->label($context, $table, $column),
                'link'  => $index === 0 && $preview->viewer !== null,
                'align' => $column->kind === PreviewColumn::KIND_COUNT ? 'right' : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== false);
        }

        return new PreviewResult(
            $total === 0 ? [] : array_values(array_filter([
                ['type' => 'table', 'columns' => $header, 'rows' => $out],
                $context->more($total),
            ])),
            $total,
            $lineage ? (int) ($counts['lineage'] ?? 0) : null,
        );
    }

    private function label(PreviewContext $context, string $table, PreviewColumn $column): string
    {
        return $column->label ?? match ($column->kind) {
            PreviewColumn::KIND_COLUMN => $context->label($table, (string) $column->column),
            PreviewColumn::KIND_LIST => $context->label((string) $column->table, (string) $column->column),
            PreviewColumn::KIND_ORIGIN => $context->texts->t('preview.origin', 'Origin'),
            default => (string) $column->table,
        };
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, string> id řádku → buňka
     */
    private function columnCells(PreviewContext $context, string $table, PreviewColumn $column, array $rows): array
    {
        $name = (string) $column->column;
        $definition = $context->column($table, $name);
        $fallback = $column->fallback !== null ? $context->column($table, $column->fallback) : null;
        $references = $definition?->reference !== null
            ? $context->references($definition->reference, array_map(static fn (array $row): int => (int) ($row[$name] ?? 0), $rows))
            : [];

        $cells = [];
        foreach ($rows as $row) {
            $value = $context->value($definition, $row[$name] ?? null, $references);
            if ($value === '' && $fallback !== null) {
                $value = $context->value($fallback, $row[$fallback->id] ?? null);
            }
            $cells[(int) $row['id']] = $value;
        }
        return $cells;
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> id řádku → počet živých závislých řádků
     */
    private function countCells(PreviewContext $context, PreviewColumn $column, array $ids): array
    {
        $table = (string) $column->table;
        if ($ids === [] || !isset($context->tables[$table])) {
            return [];
        }
        $cells = array_fill_keys($ids, $context->telling->count(0));
        foreach ($context->db->fetchAll(
            'SELECT %n AS [parent], COUNT(*) AS [n] FROM %n WHERE %n IN %in AND ' . $context->live($table) . ' GROUP BY %n',
            (string) $column->foreignKey,
            $table,
            (string) $column->foreignKey,
            $ids,
            (string) $column->foreignKey,
        ) as $row) {
            $cells[(int) $row['parent']] = $context->telling->count((int) $row['n']);
        }
        return $cells;
    }

    /**
     * Hodnoty sloupce závislých řádků; sloupec s referencí (účet pravidla
     * účtování) ukazuje odkazovaný záznam podle jeho `displayPattern`, ne id.
     *
     * @param list<int> $ids
     * @return array<int, string> id řádku → hodnoty závislých řádků, nejvýš tři a „+N“
     */
    private function listCells(PreviewContext $context, PreviewColumn $column, array $ids): array
    {
        $table = (string) $column->table;
        if ($ids === [] || !isset($context->tables[$table])) {
            return [];
        }
        $definition = $context->column($table, (string) $column->column);
        $rows = $context->db->fetchAll(
            'SELECT %n AS [parent], %n AS [value] FROM %n WHERE %n IN %in AND ' . $context->live($table) . ' ORDER BY %n, %n',
            (string) $column->foreignKey,
            (string) $column->column,
            $table,
            (string) $column->foreignKey,
            $ids,
            (string) $column->foreignKey,
            (string) $column->column,
        );
        $references = $definition?->reference !== null
            ? $context->references($definition->reference, array_map(static fn (array $row): int => (int) ($row['value'] ?? 0), $rows))
            : [];
        $values = [];
        foreach ($rows as $row) {
            $value = $definition?->reference !== null
                ? $context->value($definition, $row['value'], $references)
                : (string) $row['value'];
            if ($value !== '') {
                $values[(int) $row['parent']][$value] = true;
            }
        }
        $cells = [];
        foreach ($values as $id => $set) {
            $cells[$id] = self::shortList(array_map(strval(...), array_keys($set)), self::LIST_SHOWN);
        }
        return $cells;
    }

    /**
     * Krátký výčet: nejvýš `$shown` hodnot, zbytek jako „+N“.
     *
     * @param list<string> $values
     */
    public static function shortList(array $values, int $shown): string
    {
        $more = count($values) - $shown;
        return implode(', ', array_slice($values, 0, $shown)) . ($more > 0 ? ' +' . $more : '');
    }
}
