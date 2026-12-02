<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaLockRules;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;

/**
 * Akce **Hotovo** na oblasti převodu (#185 D67, task U7): zamkne připravenou
 * oblast — způsob se už nemění a položky její mapy jdou jen číst; převést
 * ji jde dál (D72). Hotové oblasti odemykají další krok plánu.
 */
class LockAreaAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        $found = $this->areaOf($record, $context);
        return $found !== null
            && !$this->busy($found['source'], $context)
            && AreaLockRules::lockViolation($found['area'], $found['step']) === null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'lock.label', 'Done'),
            RecordActionDescriptor::PRIMARY,
            confirm: self::text(
                $context,
                'lock.confirm',
                'The area {area} will be marked as done: its mode and the decisions of its map get locked. Continue?',
                ['area' => $this->areaName($record, $context)],
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $areaId = (string) ($record['area'] ?? '');
        $source = $this->openSource($context);
        if ($source === null) {
            throw RecordActionValidationException::form(self::text($context, 'area.noSource', 'The data source has no single open import source to convert from.'));
        }
        $this->refuseWhenBusy($source, $context);
        try {
            (new AreaLocks($context->db, $this->plan($context)))->lock($this->planStatus($source, $context), $areaId, $context->userId);
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::form(AreaRuleTexts::ofException($context->config, $e));
        }
        return RecordActionResult::success(self::text($context, 'lock.done', 'The area {area} is done.', ['area' => $this->areaName($record, $context)]));
    }
}
