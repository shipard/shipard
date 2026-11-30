<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Module\Imports\Core\Maps\EntryProposer;

/**
 * Akce **Schválit návrhy „založit“** na mapě i na zdroji převodu (#185 D35, task U7, U8): pro
 * každou položku vznikne záznam v cíli cestou formuláře. Zakládá se jedna
 * po druhé — chyba jedné ostatní nezastaví.
 */
class ApproveCreateAction extends ApproveProposalsAction
{
    protected function proposer(): EntryProposer
    {
        return EntryProposer::Create;
    }

    protected function label(): array
    {
        return ['bulkCreate.label', 'Approve create proposals'];
    }

    protected function confirmation(): array
    {
        return ['bulkCreate.confirm', 'Entries missing in the target: {count}. A record will be created in the data source for each of them. Continue?'];
    }

    protected function sourceConfirmation(): array
    {
        return ['bulkAllCreate.confirm', 'Entries missing in the target: {count} ({maps}). A record will be created in the data source for each of them. Continue?'];
    }
}
