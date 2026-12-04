<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaConvertRules;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;

/**
 * Akce **Zkontrolovat** na oblasti záznamů (#185 D118, task import-records
 * U6, U7): tentýž běh jako Převést, ale bez zápisu do cíle — každý pokyn
 * projde aplikátorem formátu nanečisto a výsledky kontroly se uloží po
 * záznamech. Akce jen založí úlohu na pozadí a spustí ji.
 *
 * Nabízí se za stejných podmínek jako Převést nad oblastí záznamů: pravidla
 * převodu, žádná běžící úloha zdroje a oblast, která není vyrovnaná.
 * Převedených záznamů se kontrola nedotkne.
 */
class CheckRecordsAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        $found = $this->areaOf($record, $context);
        return $found !== null
            && self::recordsRunnable($found['area'], $found['step'])
            && !$this->busy($found['source'], $context);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $found = $this->areaOf($record, $context);
        return new RecordActionDescriptor(
            self::text($context, 'records.check.label', 'Check'),
            confirm: $found === null || $found['area']->records === null ? null : self::text(
                $context,
                'records.check.confirm',
                'The records of the source are checked without writing them to the data source: {plan}. The check runs in the background. Continue?',
                ['plan' => ConvertTelling::planOfArea($context->config, $found['area'], $context->language)],
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $found = $this->areaOf($record, $context);
        if ($found === null) {
            throw RecordActionValidationException::form(self::text($context, 'area.noSource', 'The data source has no single open import source to convert from.'));
        }
        $area = $found['area'];
        if (!$area->area->isRecords()) {
            throw RecordActionValidationException::form(self::text($context, 'records.check.notRecords', 'Only an area of records can be checked.'));
        }
        $this->refuseWhenBusy($found['source'], $context);
        $rule = AreaConvertRules::violation($area, $found['step']);
        if ($rule !== null) {
            throw RecordActionValidationException::form(AreaRuleTexts::of($context->config, $rule, $area->area->name));
        }
        $this->startRecordsJob($found['source'], $area->area, true, $context);
        return RecordActionResult::success(self::text(
            $context,
            'records.check.started',
            'The check of the area {area} runs in the background. The progress is in the status bar and on the page Data conversion.',
            ['area' => $area->area->name],
        ));
    }
}
