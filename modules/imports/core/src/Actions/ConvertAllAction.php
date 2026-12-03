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
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Akce **Převést vše** na zdroji převodu (#185 task U5, D72): oblasti ve
 * způsobu „ze zdroje“ a „výchozí Shipardu“ v odemčených krocích, zamčené i nezamčené, krok za
 * krokem v pořadí plánu. Převedený zamčený krok odemkne navazující, takže
 * jedno provedení postaví celý plán. Každá oblast má vlastní transakci
 * a chyba jedné ostatní oblasti kroku nezastaví.
 */
class ConvertAllAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->pending($record, $context) !== [];
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $areas = [];
        foreach ($this->pending($record, $context) as $area) {
            $areas[] = $area->area->name . ' (' . ConvertTelling::planOfArea($context->config, $area) . ')';
        }
        $following = array_map(static fn (AreaStatus $area): string => $area->area->name, $this->following($record, $context));
        return new RecordActionDescriptor(
            self::text($context, 'convertAll.label', 'Convert all'),
            confirm: $following === []
                ? self::text(
                    $context,
                    'convertAll.confirm',
                    'The data source will be changed — {areas}. Continue?',
                    ['areas' => implode('; ', $areas)],
                )
                : self::text(
                    $context,
                    'convertAll.confirmFollowing',
                    'The data source will be changed — {areas}. The areas of the following steps are converted as soon as their steps open: {following}. Continue?',
                    ['areas' => implode('; ', $areas), 'following' => implode(', ', $following)],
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
                if (AreaConvertRules::violation($area, $step) === null && $area->operations() > 0) {
                    $pending[] = $area;
                }
            }
        }
        return $pending;
    }

    /**
     * Oblasti kroků, které čekají na předchozí kroky, ale Převést vše na ně
     * dojde, až se jejich krok otevře — mají co zapsat a jinak jim nic nebrání.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @return list<AreaStatus>
     */
    private function following(array $source, RecordActionContext $context): array
    {
        $following = [];
        foreach ($this->planStatus($source, $context)->steps as $step) {
            if ($step->state !== StepState::Locked) {
                continue;
            }
            foreach ($step->areas as $area) {
                $convertible = $area->mode === AreaMode::Standard || ($area->mode === AreaMode::Source && !$area->stale);
                if ($convertible && $area->operations() > 0) {
                    $following[] = $area;
                }
            }
        }
        return $following;
    }
}
