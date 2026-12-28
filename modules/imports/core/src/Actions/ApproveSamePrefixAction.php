<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Module\Imports\Core\Maps\EntryProposer;

/**
 * Akce **Schválit návrhy „jediný účet pod syntetikou“** na mapě i na zdroji
 * převodu (#225 D5).
 */
class ApproveSamePrefixAction extends ApproveProposalsAction
{
    protected function proposer(): EntryProposer
    {
        return EntryProposer::SamePrefix;
    }

    protected function label(): array
    {
        return ['bulkSamePrefix.label', 'Approve “the only account under the synthetic account” proposals'];
    }

    protected function confirmation(): array
    {
        return ['bulkSamePrefix.confirm', 'Entries with the only account under their synthetic account in the target: {count}. They will be approved as proposed. Continue?'];
    }

    protected function sourceConfirmation(): array
    {
        return ['bulkAllSamePrefix.confirm', 'Entries with the only account under their synthetic account in the target: {count} ({maps}). They will be approved as proposed. Continue?'];
    }
}
