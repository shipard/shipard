<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings;

use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableFinding;

/**
 * Kontrola před vypnutím doplňku Budovy (`disableChecks`, #178 D10, U5):
 * smlouvy V pořádku s nastavenou fakturací = **varování** — jejich faktury
 * přestanou vznikat, protože zdroj periodické fakturace doplňku zmizí.
 * Podmínka je táž, podle které zdroj smlouvy fakturuje
 * ({@see ContractInvoicingSource::INVOICED_WHERE}).
 */
final class ContractsDisableCheck implements ModuleDisableCheck
{
    public function check(ModuleDisableCheckContext $context): array
    {
        $count = (int) $context->db->fetchSingle(
            'SELECT COUNT(*) FROM [' . ContractDocument::TABLE . '] WHERE ' . ContractInvoicingSource::INVOICED_WHERE,
            ContractDocument::STATE_CONFIRMED,
        );
        if ($count === 0) {
            return [];
        }

        return [ModuleDisableFinding::warning(
            CatalogText::resolve(
                $context->config?->cfgItem(BuildingsViewerBase::LABELS_CFG_ITEM),
                'disableCheck.invoicedContracts',
                'Contracts with periodic invoicing set up: {count}. Their invoices will no longer be issued.',
                ['count' => $count],
            ),
            $count,
        )];
    }
}
