<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Module\Imports\Core\Maps\EntryProposer;

/**
 * Akce **Schválit návrhy „nepoužito“** na mapě i na zdroji převodu (#185 D34, task U7): hodnoty
 * nepoužité v převáděném období se schválí jako „nepřevádět“.
 */
class ApproveUnusedAction extends ApproveProposalsAction
{
    protected function proposer(): EntryProposer
    {
        return EntryProposer::Unused;
    }

    protected function label(): array
    {
        return ['bulkUnused.label', 'Approve unused proposals'];
    }

    protected function confirmation(): array
    {
        return ['bulkUnused.confirm', 'Entries unused in the converted period: {count}. They will be approved as not converted. Continue?'];
    }

    protected function sourceConfirmation(): array
    {
        return ['bulkAllUnused.confirm', 'Entries unused in the converted period: {count} ({maps}). They will be approved as not converted. Continue?'];
    }
}
