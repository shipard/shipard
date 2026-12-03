<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer\Detail;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\TreeRowsBuilder;

/**
 * Blok obsahu `tree` (#194 D6) — strom jen pro čtení v detailu, ve
 * formuláři (`content`) i na stránce modulu. Tvar řádků je tvar stromu
 * vieweru (docs/viewer-tree.md): plochý seznam v pořadí průchodu do hloubky
 * s `id`, `parent`, `depth`, `childCount` a `cells`; skládá ho
 * {@see TreeRowsBuilder}.
 *
 * ```json
 * {"type": "tree",
 *  "columns": [{"id": "name", "label": "Účet", "tree": true}, {"id": "kind", "label": "Druh", "width": "8rem"}],
 *  "rows": [{"id": 6, "parent": null, "depth": 0, "childCount": 3, "cells": {"name": [{"text": "6"}], "kind": "…"}}],
 *  "expandDepth": 1}
 * ```
 *
 * Pomocník dostává **celý strom** — předky nedotahuje, řádek s rodičem
 * mimo předané řádky je kořen. Strom se nikdy neořezává: nad
 * {@see MAX_ROWS} řádků vrací místo stromu blok `notice` s počtem (jako
 * strop stromu vieweru, #169 D25).
 */
final class TreeContent
{
    public const TYPE = 'tree';

    /** Strop řádků — týž jako strop uzlů stromu vieweru. */
    public const MAX_ROWS = TableViewer::TREE_MAX_NODES;

    /** Katalog sdílených textů (hláška nad stropem). */
    public const TEXTS_ITEM = 'core.system.viewerDetailLabels';

    private function __construct()
    {
    }

    /**
     * @param list<array<string, mixed>> $rows řádky s kladným celým `id` a sloupcem rodiče
     * @param list<array<string, mixed>> $columns `{id, label, tree?, width?, align?}`; stromový je
     *        sloupec s `tree: true`, jinak první. `width` = px jako u sloupců vieweru (celé číslo),
     *        nebo zápis v rem (`"8rem"`); `align` = `left` | `right`
     * @param callable(array<string, mixed>): array<string, mixed> $cells buňky řádku `{<id sloupce>: hodnota}` —
     *        text, číslo, `null`, nebo spany `{text, class?}` / `{text, badge}`
     * @param (callable(array<string, mixed>, array<string, mixed>): int)|null $compare pořadí sourozenců, výchozí podle `id`
     * @param int $expandDepth výchozí rozbalení: uzly s dětmi a `depth < expandDepth` (0 = vše sbalené)
     * @param ?ConfigRuntime $config konfigurace v jazyce požadavku — text hlášky nad stropem
     * @return array<string, mixed> blok `tree`, nad stropem blok `notice`
     */
    public static function block(
        array $rows,
        string $parentColumn,
        array $columns,
        callable $cells,
        ?callable $compare = null,
        int $expandDepth = 1,
        ?ConfigRuntime $config = null,
    ): array {
        $columns = self::checkedColumns($columns);
        if ($expandDepth < 0) {
            throw new \InvalidArgumentException('Tree content: expandDepth must not be negative');
        }

        if (count($rows) > self::MAX_ROWS) {
            return self::tooManyNotice(count($rows), $config);
        }

        $nodes = TreeRowsBuilder::build(
            $rows,
            static fn (array $ids): array => [],
            $parentColumn,
            $compare ?? static fn (array $a, array $b): int => (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0),
        );

        $columnIds = array_column($columns, 'id');
        $out = [];
        foreach ($nodes as $node) {
            $out[] = [
                'id'         => (int) $node['row']['id'],
                'parent'     => $node['parent'],
                'depth'      => $node['depth'],
                'childCount' => $node['childCount'],
                'cells'      => self::checkedCells($cells($node['row']), $columnIds, (int) $node['row']['id']),
            ];
        }

        return [
            'type'        => self::TYPE,
            'columns'     => $columns,
            'rows'        => $out,
            'expandDepth' => $expandDepth,
        ];
    }

    /**
     * Hláška místo stromu nad stropem řádků.
     *
     * @return array{type: string, tone: string, text: string}
     */
    private static function tooManyNotice(int $count, ?ConfigRuntime $config): array
    {
        $catalog = $config?->cfgItem(self::TEXTS_ITEM);
        return [
            'type' => 'notice',
            'tone' => 'warning',
            'text' => CatalogText::resolve(
                is_array($catalog) ? ($catalog['texts'] ?? null) : null,
                'treeTooMany',
                'The tree has {count} rows — too many to display.',
                ['count' => $count],
            ),
        ];
    }

    /**
     * Sloupce v pořadí deklarace se stromovým sloupcem na prvním místě.
     *
     * @param array<mixed> $columns
     * @return list<array<string, mixed>>
     */
    private static function checkedColumns(array $columns): array
    {
        if ($columns === [] || !array_is_list($columns)) {
            throw new \InvalidArgumentException('Tree content: columns must be a non-empty list');
        }

        $checked = [];
        $treeIndex = null;
        foreach ($columns as $idx => $column) {
            $where = "Tree content: columns[{$idx}]";
            if (!is_array($column)) {
                throw new \InvalidArgumentException("{$where} must be an array");
            }
            $id = $column['id'] ?? null;
            if (!is_string($id) || $id === '') {
                throw new \InvalidArgumentException("{$where}.id must be a non-empty string");
            }
            if (isset($checked[$id])) {
                throw new \InvalidArgumentException("{$where}.id '{$id}' is used twice");
            }
            if (!is_string($column['label'] ?? null)) {
                throw new \InvalidArgumentException("{$where}.label must be a string");
            }

            $out = ['id' => $id, 'label' => $column['label']];
            if (array_key_exists('width', $column)) {
                $width = $column['width'];
                $valid = (is_int($width) && $width > 0)
                    || (is_string($width) && preg_match('/^\d+(\.\d+)?rem\z/', $width) === 1);
                if (!$valid) {
                    throw new \InvalidArgumentException("{$where}.width must be a positive integer (px) or a rem value");
                }
                $out['width'] = $width;
            }
            if (array_key_exists('align', $column)) {
                if (!in_array($column['align'], ['left', 'right'], true)) {
                    throw new \InvalidArgumentException("{$where}.align must be 'left' or 'right'");
                }
                $out['align'] = $column['align'];
            }
            if (($column['tree'] ?? false) === true) {
                if ($treeIndex !== null) {
                    throw new \InvalidArgumentException("{$where}: only one column can be the tree column");
                }
                $treeIndex = $id;
            }
            $checked[$id] = $out;
        }

        $treeIndex ??= array_key_first($checked);
        $tree = $checked[$treeIndex] + ['tree' => true];
        unset($checked[$treeIndex]);

        return [$tree, ...array_values($checked)];
    }

    /**
     * Buňky řádku jen pro deklarované sloupce; hodnota mimo tvar buňky
     * stromu je chyba toho, kdo strom skládá.
     *
     * @param list<string> $columnIds
     * @return array<string, mixed>
     */
    private static function checkedCells(mixed $cells, array $columnIds, int $rowId): array
    {
        if (!is_array($cells)) {
            throw new \UnexpectedValueException("Tree content: cells of row {$rowId} must be an array");
        }

        $checked = [];
        foreach ($columnIds as $columnId) {
            $value = $cells[$columnId] ?? null;
            if ($value === null) {
                continue;
            }
            if (is_int($value) || is_float($value)) {
                $value = (string) $value;
            }
            if (!is_string($value) && !self::isSpanList($value)) {
                throw new \UnexpectedValueException(
                    "Tree content: cell '{$columnId}' of row {$rowId} must be a text or a list of spans",
                );
            }
            $checked[$columnId] = $value;
        }
        return $checked;
    }

    private static function isSpanList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $span) {
            if (!is_array($span) || !is_string($span['text'] ?? null)) {
                return false;
            }
        }
        return true;
    }
}
