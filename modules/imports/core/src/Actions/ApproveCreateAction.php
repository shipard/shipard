<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Module\Imports\Core\Maps\EntryProposer;

/**
 * Akce **Schválit návrhy „založit“** na mapě i na zdroji převodu (#185 D35,
 * task U7, U8). Schválení jen rozhoduje — záznamy v cíli vzniknou až akcí
 * Převést (D68).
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
        return ['bulkCreate.confirm', 'Entries missing in the target: {count}. They will be approved to be created — Convert creates the records. Continue?'];
    }

    protected function sourceConfirmation(): array
    {
        return ['bulkAllCreate.confirm', 'Entries missing in the target: {count} ({maps}). They will be approved to be created — Convert creates the records. Continue?'];
    }
}
