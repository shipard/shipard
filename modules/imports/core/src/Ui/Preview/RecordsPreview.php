<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaStatus;

/**
 * Náhled oblasti záznamů (#185 D118, task import-records U9): tabulka
 * skupin záznamů zdroje — v období, převedeno, nálezy — a pod ní skupiny,
 * které se nepřevádějí, s důvodem a počtem ({@see \Shipard\Module\Imports\Core\Ui\AreaTelling::recordsBlocks()},
 * stejné jako v detailu oblasti). Pod tabulkou časy poslední kontroly
 * a posledního převedeného záznamu.
 *
 * Pokyny se nestaví: skupiny dává konektor agregací, výsledky stav oblasti.
 * Z cíle se čte jen počet živých řádků tabulky oblasti a z nich těch
 * s původem převodu — jeden dotaz.
 */
final class RecordsPreview implements AreaPreview
{
    public function read(PreviewContext $context, AreaStatus $status): PreviewResult
    {
        [$rows, $lineage] = $this->targetRows($context, (string) $status->area->table);
        $records = $status->records;
        if ($records === null || $records->problem !== null) {
            // Bez podkladu (způsob není zvolený, mapy nejsou aktuální, snímek chybí) skupiny nejsou.
            return new PreviewResult([], $rows, $lineage);
        }
        $blocks = $context->telling->recordsBlocks($records);
        $times = array_values(array_filter([
            $records->checkedAt === null ? null : $context->texts->t('preview.recordsChecked', 'last check {when}', [
                'when' => (string) $context->telling->dateTime($records->checkedAt),
            ]),
            $records->convertedAt === null ? null : $context->texts->t('preview.recordsConverted', 'last converted record {when}', [
                'when' => (string) $context->telling->dateTime($records->convertedAt),
            ]),
        ]));
        if ($times !== []) {
            $blocks[] = ['type' => 'hint', 'text' => implode(' · ', $times)];
        }
        return new PreviewResult($blocks, $rows, $lineage);
    }

    /**
     * Živé řádky tabulky oblasti a z nich ty, které založil převod z tohoto
     * zdroje.
     *
     * @return array{0: int|null, 1: int|null} `null` = tabulka ve zdroji dat není / původ nenese
     */
    private function targetRows(PreviewContext $context, string $table): array
    {
        if (!isset($context->tables[$table])) {
            return [null, null];
        }
        if (!$context->hasLineage($table)) {
            $row = $context->db->fetchRow('SELECT COUNT(*) AS [total] FROM %n WHERE ' . $context->live($table), $table);
            return [(int) ($row['total'] ?? 0), null];
        }
        $row = $context->db->fetchRow(
            'SELECT COUNT(*) AS [total], COALESCE(SUM(%n = %s), 0) AS [lineage] FROM %n WHERE ' . $context->live($table),
            RecordLineage::KIND_COLUMN,
            $context->lineageKind(),
            $table,
        );
        return [(int) ($row['total'] ?? 0), (int) ($row['lineage'] ?? 0)];
    }
}
