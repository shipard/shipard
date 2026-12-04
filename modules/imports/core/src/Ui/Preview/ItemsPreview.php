<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaStatus;

/**
 * Náhled oblasti Položky (#185 D99, D105): souhrn místo řádků — katalog
 * může mít statisíce položek. Počty položek podle typu, z toho s původem
 * převodu, a kolik účetních položek nemá účet v účetnictví (jen když
 * nějaké jsou; sloupec účtu přidává rozšíření účetnictví — bez něj řádek
 * chybí). Jeden agregační dotaz.
 */
final class ItemsPreview implements AreaPreview
{
    private const ITEMS = 'economy_items';
    /** Účet položky — sloupec z rozšíření modulu účetnictví. */
    private const ACCOUNT_COLUMN = 'accounting_account';
    /** Typ „účetní položka“ (`economy.items.itemTypes`). */
    private const TYPE_ACCOUNTING = 2;

    public function read(PreviewContext $context, AreaStatus $status): PreviewResult
    {
        if (!isset($context->tables[self::ITEMS])) {
            return new PreviewResult();
        }
        $withAccount = $context->column(self::ITEMS, self::ACCOUNT_COLUMN) !== null;
        $types = $context->db->fetchAll(
            'SELECT i.[item_type], COUNT(*) AS [total],'
            . ' COALESCE(SUM(i.[' . RecordLineage::KIND_COLUMN . '] = %s), 0) AS [lineage],'
            . ($withAccount
                ? ' COALESCE(SUM(COALESCE(i.[' . self::ACCOUNT_COLUMN . '], 0) = 0), 0)'
                : ' 0')
            . ' AS [without_account]'
            . ' FROM %n i WHERE ' . $context->live(self::ITEMS, 'i.')
            . ' GROUP BY i.[item_type] ORDER BY i.[item_type]',
            $context->lineageKind(),
            self::ITEMS,
        );

        $total = 0;
        $lineage = 0;
        $withoutAccount = 0;
        $rows = [];
        $type = $context->column(self::ITEMS, 'item_type');
        $viewer = $status->area->preview?->viewer;
        foreach ($types as $row) {
            $total += (int) $row['total'];
            $lineage += (int) $row['lineage'];
            if ((int) $row['item_type'] === self::TYPE_ACCOUNTING) {
                $withoutAccount = (int) $row['without_account'];
            }
            $rows[] = array_filter([
                'type'    => $context->value($type, $row['item_type']),
                'total'   => $context->telling->count((int) $row['total']),
                'lineage' => $context->telling->count((int) $row['lineage']),
                '_action' => $viewer === null ? null : [
                    'id'     => 'openItems',
                    'kind'   => 'open_viewer',
                    'target' => ['viewerId' => $viewer],
                ],
            ], static fn (mixed $value): bool => $value !== null);
        }
        if ($total === 0) {
            return new PreviewResult([], 0, 0);
        }

        $blocks = [[
            'type'    => 'table',
            'columns' => [
                array_filter(['id' => 'type', 'label' => $context->label(self::ITEMS, 'item_type'), 'link' => $viewer !== null]),
                ['id' => 'total', 'label' => $context->texts->t('preview.count', 'Count'), 'align' => 'right'],
                ['id' => 'lineage', 'label' => $context->texts->t('preview.fromSourceCount', 'From the source'), 'align' => 'right'],
            ],
            'rows'    => $rows,
        ]];
        if ($withoutAccount > 0) {
            $blocks[] = ['type' => 'properties', 'groups' => [['items' => [[
                'label' => $context->texts->t('preview.accountingWithoutAccount', 'Accounting items without an account in accounting'),
                'value' => $context->telling->count($withoutAccount),
            ]]]]];
        }
        return new PreviewResult($blocks, $total, $lineage);
    }
}
