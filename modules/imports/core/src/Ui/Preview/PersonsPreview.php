<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaStatus;

/**
 * Náhled oblasti Osoby (#185 D99): souhrn místo řádků — počty osob podle
 * typu, z toho s původem převodu, a kolik mají adres a bankovních účtů.
 * Vlastní firma do souhrnu nepatří (má svou oblast). Vše agregací.
 */
final class PersonsPreview implements AreaPreview
{
    private const PERSONS = 'base_persons_persons';
    private const ADDRESSES = 'base_persons_addresses';
    private const BANK_ACCOUNTS = 'base_persons_bank_accounts';

    public function read(PreviewContext $context, AreaStatus $status): PreviewResult
    {
        if (!isset($context->tables[self::PERSONS])) {
            return new PreviewResult();
        }
        $partners = 'COALESCE(p.[is_own], 0) = 0 AND ' . $context->live(self::PERSONS, 'p.');
        $types = $context->db->fetchAll(
            'SELECT p.[person_type], COUNT(*) AS [total],'
            . ' COALESCE(SUM(p.[' . RecordLineage::KIND_COLUMN . '] = %s), 0) AS [lineage]'
            . ' FROM %n p WHERE ' . $partners . ' GROUP BY p.[person_type] ORDER BY p.[person_type]',
            $context->lineageKind(),
            self::PERSONS,
        );
        $total = 0;
        $lineage = 0;
        $rows = [];
        $type = $context->column(self::PERSONS, 'person_type');
        $viewer = $status->area->preview?->viewer;
        foreach ($types as $row) {
            $total += (int) $row['total'];
            $lineage += (int) $row['lineage'];
            $rows[] = array_filter([
                'type'    => $context->value($type, $row['person_type']),
                'total'   => $context->telling->count((int) $row['total']),
                'lineage' => $context->telling->count((int) $row['lineage']),
                '_action' => $viewer === null ? null : [
                    'id'     => 'openPersons',
                    'kind'   => 'open_viewer',
                    'target' => ['viewerId' => $viewer],
                ],
            ], static fn (mixed $value): bool => $value !== null);
        }
        if ($total === 0) {
            return new PreviewResult([], 0, 0);
        }

        $dependent = fn (string $table): string => !isset($context->tables[$table]) ? '' : $context->telling->count((int) $context->db->fetchSingle(
            'SELECT COUNT(*) FROM %n d JOIN %n p ON p.[id] = d.[person] WHERE ' . $partners . ' AND ' . $context->live($table, 'd.'),
            $table,
            self::PERSONS,
        ));

        return new PreviewResult([
            [
                'type'    => 'table',
                'columns' => [
                    array_filter(['id' => 'type', 'label' => $context->label(self::PERSONS, 'person_type'), 'link' => $viewer !== null]),
                    ['id' => 'total', 'label' => $context->texts->t('preview.count', 'Count'), 'align' => 'right'],
                    ['id' => 'lineage', 'label' => $context->texts->t('preview.fromSourceCount', 'From the source'), 'align' => 'right'],
                ],
                'rows'    => $rows,
            ],
            ['type' => 'properties', 'groups' => [['items' => array_values(array_filter([
                ['label' => $context->texts->t('preview.addresses', 'Addresses'), 'value' => $dependent(self::ADDRESSES)],
                ['label' => $context->texts->t('preview.bankAccounts', 'Bank accounts'), 'value' => $dependent(self::BANK_ACCOUNTS)],
            ], static fn (array $item): bool => $item['value'] !== ''))]]],
        ], $total, $lineage);
    }
}
