<?php

declare(strict_types=1);

namespace Shipard\Module\Test\UiExtensions;

use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Viewer\ChoiceCell;

/**
 * Fixture (#225 D9): akce s polem `lookup`, kterou spouští výběr v buňce.
 * Záznam 13 odmítne chybou pole; jinak si zapamatuje vstup a vrátí novou
 * podobu buňky.
 */
class FixtureChoiceAction implements RecordAction
{
    public const string LOOKUP_TABLE = 'test_ui_extensions_targets';

    public static ?RecordActionInput $lastInput = null;

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return true;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            'Choose target',
            RecordActionDescriptor::PRIMARY,
            dialog: new RecordActionDialog('Choose target', [
                RecordActionField::lookup('target', 'Target', self::LOOKUP_TABLE, ['level' => 4], required: true),
            ]),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $target = $input->int('target');
        if ($target === 13) {
            throw RecordActionValidationException::field('target', 'This target cannot be chosen.');
        }
        self::$lastInput = $input;

        return RecordActionResult::success('Target chosen')->withChoice(ChoiceCell::cell(
            'test.uiExtensions.run',
            $table,
            (int) $record['id'],
            'target',
            ['table' => self::LOOKUP_TABLE, 'filter' => ['level' => 4]],
            $target,
            ['primary' => 'Target ' . $target],
        ));
    }
}
