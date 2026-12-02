<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;

/**
 * Akce **Schválit** na navržené položce mapy (#185 task U7, U8). Schválení
 * jen rozhoduje — u návrhu „založit v cíli“ záznam vznikne až akcí Převést
 * (D68).
 */
class ApproveEntryAction extends ImportActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return (string) ($record['state'] ?? '') === EntryState::Proposed->value
            && EntryAction::tryFrom((string) ($record['action'] ?? '')) !== null
            && !$this->mapLocked((int) ($record['map'] ?? 0), $context);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'approve.label', 'Approve'),
            RecordActionDescriptor::PRIMARY,
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $store = $this->store($context);
        $entry = $store->entry((int) ($record['id'] ?? 0));
        $map = $entry === null ? null : $store->map((int) $entry['map']);
        if ($entry === null || $map === null) {
            throw RecordActionValidationException::form(self::text($context, 'entry.gone', 'The map entry no longer exists.'));
        }
        try {
            $outcome = $this->decisions($context)->approve($entry, $map, $context->userId);
        } catch (DecisionRefused $e) {
            throw RecordActionValidationException::form($e->getMessage());
        }

        return $outcome['action'] === EntryAction::Create->value
            ? RecordActionResult::success(self::text(
                $context,
                'approve.doneCreate',
                'The entry has been approved. The record will be created by Convert.',
            ))
            : RecordActionResult::success(self::text($context, 'approve.done', 'The entry has been approved.'));
    }
}
