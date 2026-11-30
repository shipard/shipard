<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Module\Imports\Core\Maps\EntryProposer;

/**
 * Akce **Schválit návrhy „stejný kód“** na mapě i na zdroji převodu (#185 task U7).
 */
class ApproveSameCodeAction extends ApproveProposalsAction
{
    protected function proposer(): EntryProposer
    {
        return EntryProposer::SameCode;
    }

    protected function label(): array
    {
        return ['bulkSameCode.label', 'Approve same code proposals'];
    }

    protected function confirmation(): array
    {
        return ['bulkSameCode.confirm', 'Entries with the same code in the target: {count}. They will be approved as proposed. Continue?'];
    }

    protected function sourceConfirmation(): array
    {
        return ['bulkAllSameCode.confirm', 'Entries with the same code in the target: {count} ({maps}). They will be approved as proposed. Continue?'];
    }
}
