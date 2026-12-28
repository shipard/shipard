<?php

declare(strict_types=1);

namespace Shipard\Module\Test\UiExtensions;

use Shipard\Core\RecordAction\LiveRecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;

/**
 * Fixture (#225 D1): akce s živým dialogem. Zapnuté `documents` vynutí
 * `persons` (zakázané pole s hodnotou serveru) a přidá povinný `year`;
 * obsah vedle polí říká, co je zapnuté.
 */
class FixtureLiveAction implements LiveRecordAction
{
    public static ?RecordActionInput $lastInput = null;

    /** @var list<array<string, mixed>> hodnoty, se kterými byl popis volán */
    public static array $described = [];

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
        self::$described[] = $values;

        $documents = ($values['documents'] ?? false) === true;
        $persons = RecordActionField::checkbox('persons', 'Persons', ($values['persons'] ?? false) === true)
            ->inGroup('What to convert')
            ->withMeta('12');

        $fields = [
            $documents ? $persons->disabledWith(true, 'Needed by documents') : $persons,
            RecordActionField::checkbox('documents', 'Documents', $documents)->inGroup('What to convert'),
        ];
        if ($documents) {
            $fields[] = RecordActionField::select(
                'year',
                'From the year',
                [['value' => '2025', 'label' => '2025'], ['value' => '2026', 'label' => '2026']],
                required: true,
            )->inGroup('Period')->segmented();
        }

        return new RecordActionDescriptor('Fixture live', dialog: new RecordActionDialog(
            'Live dialog',
            $fields,
            size: RecordActionDialog::SIZE_WIDE,
            side: [['type' => 'text', 'text' => $documents ? 'Documents are converted.' : 'Nothing is converted.']],
        ));
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        self::$lastInput = $input;
        return RecordActionResult::success('Live action done');
    }
}
