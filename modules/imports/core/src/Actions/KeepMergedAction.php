<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Maps\MergedTargets;

/**
 * Akce **Nechat sloučené** (#225 D13): upozornění na skupinu položek,
 * které míří na jeden cíl, skryje pro všechny — rozhodnutí položek nemění.
 * Přibude-li do skupiny položka, upozornění se ukáže znovu.
 */
class KeepMergedAction extends MergedActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->groupOf($record, $context) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'keepMerged.label', 'Leave them merged'),
            RecordActionDescriptor::SECONDARY,
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $found = $this->groupOf($record, $context);
        if ($found === null) {
            throw RecordActionValidationException::form(self::text($context, 'merged.gone', 'The entries no longer point to one target.'));
        }
        (new MergedTargets($context->db))->keep($found['map'], $found['group']);
        return RecordActionResult::success(self::text(
            $context,
            'keepMerged.done',
            'The entries stay merged into {target}. The notice comes back when another entry joins them.',
            ['target' => $this->targetLabel($found['map'], $found['group'], $context)],
        ));
    }
}
