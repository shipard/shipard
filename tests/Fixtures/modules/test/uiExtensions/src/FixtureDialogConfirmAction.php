<?php

declare(strict_types=1);

namespace Shipard\Module\Test\UiExtensions;

use Shipard\Core\RecordAction\LiveRecordAction;
use Shipard\Core\RecordAction\RecordActionConfirm;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;

/**
 * Fixture (#225 D23): živá akce s potvrzením před odesláním. Zaškrtnuté
 * `drop` něco zahodí — dialog pak nese potvrzení, jehož jméno má otisk
 * stavu ({@see $fingerprint}), a provedení bez něj končí chybou dialogu.
 */
class FixtureDialogConfirmAction implements LiveRecordAction
{
    public static ?RecordActionInput $lastInput = null;

    /** Otisk toho, co potvrzení kryje — test jím simuluje změnu stavu. */
    public static string $fingerprint = 'aaaa';

    public static function confirmName(): string
    {
        return 'confirm_' . self::$fingerprint;
    }

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return true;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return $this->describeFor($table, $record, [], $context);
    }

    public function describeFor(
        string $table,
        array $record,
        array $values,
        RecordActionContext $context,
    ): RecordActionDescriptor {
        $drop = ($values['drop'] ?? false) === true;

        return new RecordActionDescriptor('Fixture confirm', dialog: new RecordActionDialog(
            'Confirmed dialog',
            [RecordActionField::checkbox('drop', 'Drop the decisions', $drop)],
            submitLabel: 'Save',
            confirm: $drop
                ? new RecordActionConfirm(self::confirmName(), 'The change discards something', items: ['Decisions are dropped.'], submitLabel: 'Save')
                : null,
        ));
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        if ($input->bool('drop') && !$input->confirmed(self::confirmName())) {
            throw RecordActionValidationException::form('Confirm the change.');
        }
        self::$lastInput = $input;
        return RecordActionResult::success('Confirmed action done');
    }
}
