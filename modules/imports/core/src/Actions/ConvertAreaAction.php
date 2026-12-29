<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaConvertRules;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Ui\ConversionPage;
use Shipard\Module\Imports\Core\Ui\Page\AreaChanges;

/**
 * Akce **Převést** / **Převést znovu** na oblasti převodu (#185 D68, D72,
 * task U5): srovná cílovou tabulku oblasti s rozhodnutími položek mapy.
 * Nabízí se, jen když je co zapsat; potvrzení ukáže plán převodu.
 *
 * **Oblast záznamů** (D113, task import-records U7) se v požadavku
 * nepřevádí: akce založí úlohu na pozadí a spustí ji. Nabízí se, dokud
 * oblast není vyrovnaná — i když zbývají jen nálezy, protože ty přepíše až
 * další běh.
 */
class ConvertAreaAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        $area = $this->convertible($record, $context);
        if ($area === null) {
            return false;
        }
        return $area->area->isRecords() ? $area->recordsPending() : $area->operations() > 0;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $area = $this->convertible($record, $context);
        // Oblast, která už převedená byla: tlačítko i potvrzení říkají, co se změní (#225 D16).
        $changes = $area !== null && AreaChanges::applies($area)
            ? new AreaChanges(new FeedTexts($context->config, ConversionPage::TEXTS_ITEM, $context->language), $this->targets($context)->tables())
            : null;
        return new RecordActionDescriptor(
            match (true) {
                $changes !== null => self::text($context, 'convert.labelChanges', 'Convert the changes ({count})', ['count' => $changes->count($area)]),
                $area?->convertedAt() === null => self::text($context, 'convert.label', 'Convert'),
                default => self::text($context, 'convert.labelAgain', 'Convert again'),
            },
            RecordActionDescriptor::PRIMARY,
            confirm: match (true) {
                $area === null => null,
                $changes !== null => self::text(
                    $context,
                    'convert.confirmChanges',
                    'The data source will be changed. {changes} Continue?',
                    ['changes' => (string) $changes->sentence($area)],
                ),
                $area->area->isRecords() => self::text(
                    $context,
                    'records.convert.confirm',
                    'The records will be created in the data source: {plan}. The conversion runs in the background. Continue?',
                    ['plan' => ConvertTelling::planOfArea($context->config, $area, $context->language)],
                ),
                default => self::text(
                    $context,
                    'convert.confirm',
                    'The data source will be changed: {plan}. Continue?',
                    ['plan' => ConvertTelling::planOfArea($context->config, $area, $context->language)],
                ),
            },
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
        $found = $this->areaOf($record, $context);
        if ($found !== null && $found['area']->area->isRecords()) {
            $rule = AreaConvertRules::violation($found['area'], $found['step']);
            if ($rule !== null) {
                throw RecordActionValidationException::form(AreaRuleTexts::of($context->config, $rule, $found['area']->area->name));
            }
            $this->startRecordsJob($source, $found['area']->area, false, $context);
            return RecordActionResult::success(self::text(
                $context,
                'records.convert.started',
                'The conversion of the area {area} runs in the background. The progress is in the status bar and on the page Data conversion.',
                ['area' => $found['area']->area->name],
            ));
        }
        try {
            $result = $this->converter($context)->convert($source, $areaId);
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::form(AreaRuleTexts::of($context->config, $e->rule, $areaId));
        }

        $message = ConvertTelling::result($context->config, $result);
        if ($result->refused !== null || !$result->written) {
            throw RecordActionValidationException::form($message);
        }
        return $result->isClean() ? RecordActionResult::success($message) : RecordActionResult::warning($message);
    }

    /**
     * Stav oblasti, kterou jde převést; null = nejde (pravidla, chybí zdroj).
     *
     * @param array<string, mixed> $record řádek evidence oblasti
     */
    private function convertible(array $record, RecordActionContext $context): ?AreaStatus
    {
        $found = $this->areaOf($record, $context);
        if ($found === null || $this->busy($found['source'], $context)) {
            return null;
        }
        return AreaConvertRules::violation($found['area'], $found['step']) === null ? $found['area'] : null;
    }
}
