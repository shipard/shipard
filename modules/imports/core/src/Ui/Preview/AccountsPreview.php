<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Viewer\Detail\TreeContent;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapStore;

/**
 * Náhled oblasti Účty jako strom (#185 D101): všechny živé účty cílové
 * osnovy zavěšené podle úrovně ({@see AccountTree}), třídy rozbalené.
 * Sloupce: účet, druh, původ a staré účty — klíče zdroje, které na účet
 * vedou.
 *
 * Čte třemi dotazy: počty, účty a položky mapy účtů zmapované na cíl.
 * Strom se neořezává — nad strop {@see TreeContent::MAX_ROWS} místo něj
 * vyjde hláška s počtem a účty se nečtou.
 */
final class AccountsPreview implements AreaPreview
{
    /** Nejvýš tolik starých účtů se u účtu vypíše, pak „+N“. */
    public const OLD_SHOWN = 3;

    private const COLUMNS = ['id', 'number', 'name', 'account_level', 'g1', 'g2', 'g3', 'account_kind', 'is_system'];

    public function read(PreviewContext $context, AreaStatus $status): PreviewResult
    {
        $table = (string) $status->area->table;
        if (!isset($context->tables[$table])) {
            return new PreviewResult();
        }
        $live = $context->live($table);
        $counts = $context->db->fetchRow(
            'SELECT COUNT(*) AS [total], COALESCE(SUM([' . RecordLineage::KIND_COLUMN . '] = %s), 0) AS [lineage]'
            . ' FROM %n WHERE ' . $live,
            $context->lineageKind(),
            $table,
        );
        $total = (int) ($counts['total'] ?? 0);
        $lineage = (int) ($counts['lineage'] ?? 0);
        if ($total === 0) {
            return new PreviewResult([], 0, $lineage);
        }

        $columns = [
            ['id' => 'account', 'label' => $context->texts->t('preview.account', 'Account'), 'tree' => true],
            ['id' => 'kind', 'label' => $context->label($table, 'account_kind'), 'width' => '9rem'],
            ['id' => 'origin', 'label' => $context->texts->t('preview.origin', 'Origin'), 'width' => '11rem'],
            ['id' => 'old', 'label' => $context->texts->t('preview.oldAccounts', 'Old accounts'), 'width' => '14rem'],
        ];
        if ($total > TreeContent::MAX_ROWS) {
            // Nad stropem pomocník vrátí hlášku s počtem; řádky se kvůli ní nečtou.
            return new PreviewResult(
                [TreeContent::block(array_fill(0, $total, []), AccountTree::PARENT, $columns, static fn (): array => [], config: $context->config)],
                $total,
                $lineage,
            );
        }

        $rows = AccountTree::withParents($context->db->fetchAll(
            'SELECT %n FROM %n WHERE ' . $live . ' ORDER BY [number], [id]',
            [...self::COLUMNS, RecordLineage::KIND_COLUMN, RecordLineage::REF_COLUMN],
            $table,
        ));
        $old = AccountTree::oldAccounts($rows, $this->mapped($context, $status), $context->lineageKind());
        $kind = $context->column($table, 'account_kind');
        $fromSource = $context->texts->t('preview.fromSource', 'from the source');
        $system = $context->texts->t('preview.systemAccount', 'system');

        $block = TreeContent::block(
            $rows,
            AccountTree::PARENT,
            $columns,
            static function (array $row) use ($context, $kind, $old, $fromSource, $system): array {
                $origin = [];
                if ($context->fromSource($row)) {
                    $origin[] = ['text' => $fromSource, 'badge' => 'primary'];
                }
                if (!empty($row['is_system'])) {
                    $origin[] = ['text' => $system, 'badge' => 'neutral'];
                }
                $keys = $old[(int) $row['id']] ?? [];
                return [
                    'account' => [
                        ['text' => (string) $row['number'], 'class' => 'bold'],
                        ['text' => (string) ($row['name'] ?? '')],
                    ],
                    'kind'   => $context->value($kind, $row['account_kind'] ?? null) ?: null,
                    'origin' => $origin === [] ? null : $origin,
                    'old'    => $keys === [] ? null : TablePreview::shortList($keys, self::OLD_SHOWN),
                ];
            },
            AccountTree::compare(...),
            1,
            $context->config,
        );

        return new PreviewResult([$block], $total, $lineage);
    }

    /**
     * Klíče zdroje se schváleným „zmapovat“ na číslo účtu — jeden dotaz
     * nad položkami mapy účtů. Oblast bez mapy u zdroje staré účty nemá.
     *
     * @return array<string, list<string>> číslo účtu → klíče zdroje
     */
    private function mapped(PreviewContext $context, AreaStatus $status): array
    {
        $mapId = (int) ($status->map['id'] ?? 0);
        if ($mapId === 0) {
            return [];
        }
        $mapped = [];
        foreach ($context->db->fetchAll(
            'SELECT [target_ref], [source_key] FROM %n'
            . ' WHERE [map] = %i AND [state] = %s AND [action] = %s AND [present] = 1 AND [target_ref] LIKE %s'
            . ' ORDER BY [source_key]',
            MapStore::ENTRIES,
            $mapId,
            EntryState::Approved->value,
            EntryAction::Map->value,
            '@%',
        ) as $entry) {
            $mapped[substr((string) $entry['target_ref'], 1)][] = (string) $entry['source_key'];
        }
        return $mapped;
    }
}
