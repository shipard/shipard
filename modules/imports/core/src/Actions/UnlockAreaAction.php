<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaStore;

/**
 * Akce **Odemknout** na oblasti převodu (#185 D67, task U7). Jde jen tehdy,
 * když v krocích, které na kroku oblasti závisí, není žádná oblast zamčená
 * — jinak akce skončí chybou s jejich výčtem.
 */
class UnlockAreaAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return AreaStore::isLocked($record) && $this->plan($context)->area((string) ($record['area'] ?? '')) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'unlock.label', 'Unlock'),
            confirm: self::text(
                $context,
                'unlock.confirm',
                'The area {area} will be unlocked: its decisions can change again and Convert may rewrite its records. Continue?',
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
        try {
            (new AreaLocks($context->db, $this->plan($context)))->unlock((string) ($record['area'] ?? ''), $context->userId);
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::form(AreaRuleTexts::ofException($context->config, $e));
        }
        return RecordActionResult::success(self::text($context, 'unlock.done', 'The area {area} is unlocked.', ['area' => $this->areaName($record, $context)]));
    }
}
