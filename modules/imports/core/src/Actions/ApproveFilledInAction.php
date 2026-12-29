<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Module\Imports\Core\Maps\EntryProposer;

/**
 * Akce **Schválit návrhy „doplněno u položek“** na mapě i na zdroji
 * převodu (#225 D15) — starý účet se zmapuje na účet, který mají jeho
 * položky ve zdroji dat vyplněný.
 */
class ApproveFilledInAction extends ApproveProposalsAction
{
    protected function proposer(): EntryProposer
    {
        return EntryProposer::FilledIn;
    }

    protected function label(): array
    {
        return ['bulkFilledIn.label', 'Approve “filled in at the items” proposals'];
    }

    protected function confirmation(): array
    {
        return ['bulkFilledIn.confirm', 'Entries with the target filled in at the items that refer to them: {count}. They will be approved as proposed. Continue?'];
    }

    protected function sourceConfirmation(): array
    {
        return ['bulkAllFilledIn.confirm', 'Entries with the target filled in at the items that refer to them: {count} ({maps}). They will be approved as proposed. Continue?'];
    }
}
