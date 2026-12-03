<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaStatus;

/**
 * Náhled oblasti Vlastní firma (#185 D99): vlastnosti osoby s příznakem
 * vlastní firmy — název, kód, IČO, DIČ, sídlo, počet adres a bankovních
 * účtů, původ. Adresy a účty čte jedním dotazem na tabulku.
 */
final class OwnPersonPreview implements AreaPreview
{
    private const PERSONS = 'base_persons_persons';
    private const ADDRESSES = 'base_persons_addresses';
    private const BANK_ACCOUNTS = 'base_persons_bank_accounts';

    /** Typ adresy Sídlo (`base.persons.addressTypes`). */
    private const REGISTERED_OFFICE = 1;

    /** Vlastní firma je jedna; víc osob s příznakem se ukáže, ale jen prvních pár. */
    private const PERSONS_SHOWN = 5;

    private const COLUMNS = ['full_name', 'person_id', 'company_id', 'tax_id', 'vat_id'];

    public function read(PreviewContext $context, AreaStatus $status): PreviewResult
    {
        if (!isset($context->tables[self::PERSONS])) {
            return new PreviewResult();
        }
        $persons = $context->db->fetchAll(
            'SELECT %n FROM %n WHERE [is_own] = 1 AND ' . $context->live(self::PERSONS) . ' ORDER BY [id]',
            ['id', ...self::COLUMNS, RecordLineage::KIND_COLUMN],
            self::PERSONS,
        );
        $lineage = count(array_filter($persons, $context->fromSource(...)));
        $shown = array_slice($persons, 0, self::PERSONS_SHOWN);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $shown);
        if ($ids === []) {
            return new PreviewResult([], 0, 0);
        }

        $addresses = [];
        $offices = [];
        if (isset($context->tables[self::ADDRESSES])) {
            foreach ($context->db->fetchAll(
                'SELECT [person], [address_type], [display_line] FROM %n WHERE [person] IN %in AND '
                . $context->live(self::ADDRESSES) . ' ORDER BY [person], [order_pos], [id]',
                self::ADDRESSES,
                $ids,
            ) as $address) {
                $person = (int) $address['person'];
                $addresses[$person] = ($addresses[$person] ?? 0) + 1;
                // Sídlo; bez něj první adresa osoby.
                if (!isset($offices[$person]) || ((int) $address['address_type'] === self::REGISTERED_OFFICE && !$offices[$person][0])) {
                    $offices[$person] = [(int) $address['address_type'] === self::REGISTERED_OFFICE, (string) $address['display_line']];
                }
            }
        }
        $accounts = [];
        if (isset($context->tables[self::BANK_ACCOUNTS])) {
            foreach ($context->db->fetchAll(
                'SELECT [person], COUNT(*) AS [n] FROM %n WHERE [person] IN %in AND '
                . $context->live(self::BANK_ACCOUNTS) . ' GROUP BY [person]',
                self::BANK_ACCOUNTS,
                $ids,
            ) as $row) {
                $accounts[(int) $row['person']] = (int) $row['n'];
            }
        }

        $groups = [];
        foreach ($shown as $person) {
            $id = (int) $person['id'];
            $items = [];
            foreach (self::COLUMNS as $column) {
                $items[] = ['label' => $context->label(self::PERSONS, $column), 'value' => (string) ($person[$column] ?? '')];
            }
            $items[] = [
                'label' => $context->texts->t('preview.registeredOffice', 'Registered office'),
                'value' => $offices[$id][1] ?? '',
            ];
            $items[] = [
                'label' => $context->texts->t('preview.addresses', 'Addresses'),
                'value' => $context->telling->count($addresses[$id] ?? 0),
            ];
            $items[] = [
                'label' => $context->texts->t('preview.bankAccounts', 'Bank accounts'),
                'value' => $context->telling->count($accounts[$id] ?? 0),
            ];
            $items[] = ['label' => $context->texts->t('preview.origin', 'Origin'), 'value' => $context->origin($person)];
            $groups[] = ['items' => array_values(array_filter($items, static fn (array $item): bool => $item['value'] !== ''))];
        }

        return new PreviewResult(
            array_values(array_filter([
                ['type' => 'properties', 'groups' => $groups],
                count($persons) > self::PERSONS_SHOWN
                    ? ['type' => 'hint', 'text' => $context->texts->t('preview.more', 'and {count, number} more', ['count' => count($persons) - self::PERSONS_SHOWN])]
                    : null,
            ])),
            count($persons),
            $lineage,
        );
    }
}
