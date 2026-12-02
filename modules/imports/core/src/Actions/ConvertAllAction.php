<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaConvertRules;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Akce **Převést vše** na zdroji převodu (#185 task U5): oblasti ve způsobu
 * „ze zdroje“ v odemčených krocích, v pořadí plánu. Zamčené oblasti
 * a zamčené kroky přeskočí; každá oblast má vlastní transakci a chyba jedné
 * ostatní nezastaví.
 */
class ConvertAllAction extends ConvertActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->pending($record, $context) !== [];
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $areas = [];
        foreach ($this->pending($record, $context) as $area) {
            $areas[] = $area->area->name . ' (' . ConvertTelling::plan($context->config, $area->diff) . ')';
        }
        return new RecordActionDescriptor(
            self::text($context, 'convertAll.label', 'Convert all'),
            confirm: self::text(
                $context,
                'convertAll.confirm',
                'The data source will be changed — {areas}. Continue?',
                ['areas' => implode('; ', $areas)],
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $this->refuseWhenBusy($record, $context);
        $results = $this->converter($context)->convertAll($record);
        if ($results === []) {
            throw RecordActionValidationException::form(self::text($context, 'convertAll.nothing', 'No area can be converted now.'));
        }
        $message = implode(' ', array_map(
            static fn (AreaConvertResult $result): string => ConvertTelling::result($context->config, $result),
            $results,
        ));
        foreach ($results as $result) {
            if (!$result->isClean() || !$result->written) {
                return RecordActionResult::warning($message);
            }
        }
        return RecordActionResult::success($message);
    }

    /**
     * Oblasti, které jde převést a mají co zapsat.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @return list<AreaStatus>
     */
    private function pending(array $source, RecordActionContext $context): array
    {
        if ((string) ($source['state'] ?? '') !== SourceState::Open->value || $this->busy($source, $context)) {
            return [];
        }
        $pending = [];
        foreach ($this->planStatus($source, $context)->steps as $step) {
            foreach ($step->areas as $area) {
                if (AreaConvertRules::violation($area, $step) === null && ($area->diff?->operations() ?? 0) > 0) {
                    $pending[] = $area;
                }
            }
        }
        return $pending;
    }
}
