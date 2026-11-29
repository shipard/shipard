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
 * Akce **Schválit** na navržené položce mapy (#185 task U7, U8). U návrhu
 * „založit v cíli“ nejdřív vznikne cílový záznam cestou formuláře a položka
 * se na něj namapuje; existuje-li už záznam se stejným klíčem, jen se
 * namapuje.
 */
class ApproveEntryAction extends ImportActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return (string) ($record['state'] ?? '') === EntryState::Proposed->value
            && EntryAction::tryFrom((string) ($record['action'] ?? '')) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $creates = (string) ($record['action'] ?? '') === EntryAction::Create->value;
        return new RecordActionDescriptor(
            self::text($context, 'approve.label', 'Approve'),
            RecordActionDescriptor::PRIMARY,
            confirm: $creates
                ? self::text(
                    $context,
                    'approve.confirmCreate',
                    'A new record will be created in the data source for "{label}". Continue?',
                    ['label' => (string) ($record['source_label'] ?? $record['source_key'] ?? '')],
                )
                : null,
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

        if ($outcome['action'] !== EntryAction::Create->value) {
            return RecordActionResult::success(self::text($context, 'approve.done', 'The entry has been approved.'));
        }
        return $outcome['created']
            ? RecordActionResult::success(self::text(
                $context,
                'approve.created',
                'The record {target} has been created and the entry points to it.',
                ['target' => (string) $outcome['target']],
            ))
            : RecordActionResult::info(self::text(
                $context,
                'approve.existed',
                'The record {target} already exists, nothing was created — the entry points to it.',
                ['target' => (string) $outcome['target']],
            ));
    }
}
