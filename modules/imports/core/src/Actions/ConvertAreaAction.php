<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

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

/**
 * Akce **Převést** / **Převést znovu** na oblasti převodu (#185 D68, D72,
 * task U5): srovná cílovou tabulku oblasti s rozhodnutími položek mapy.
 * Nabízí se, jen když je co zapsat; potvrzení ukáže plán převodu.
 */
class ConvertAreaAction extends ConvertActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return ($this->convertible($record, $context)?->diff?->operations() ?? 0) > 0;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $area = $this->convertible($record, $context);
        return new RecordActionDescriptor(
            $area?->convertedAt() === null
                ? self::text($context, 'convert.label', 'Convert')
                : self::text($context, 'convert.labelAgain', 'Convert again'),
            RecordActionDescriptor::PRIMARY,
            confirm: $area?->diff === null ? null : self::text(
                $context,
                'convert.confirm',
                'The data source will be changed: {plan}. Continue?',
                ['plan' => ConvertTelling::plan($context->config, $area->diff)],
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
        $areaId = (string) ($record['area'] ?? '');
        $source = $this->openSource($context);
        if ($areaId === '' || $source === null || $this->busy($source, $context)) {
            return null;
        }
        $status = $this->planStatus($source, $context);
        $area = $status->area($areaId);
        $step = $status->stepOf($areaId);
        return $area !== null && $step !== null && AreaConvertRules::violation($area, $step) === null ? $area : null;
    }
}
