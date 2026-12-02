<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaModes;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\SetupFromSource;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Akce **Převzít úvodní nastavení ze zdroje** na zdroji převodu (#185 D73,
 * task U7): nerozhodnutým oblastem kroku Úvodní nastavení, které zdroj umí
 * dodat, dá způsob „ze zdroje“ a krok převede ({@see SetupFromSource}).
 *
 * Nabízí se, dokud taková oblast existuje. Bez zvoleného prvního
 * převáděného roku odkáže na akci Úvodní nastavení — fiskální roky by se
 * bez něj nerozhodly.
 */
class TakeSetupFromSourceAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->candidates($record, $context) !== [];
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $areas = array_map(static fn (AreaStatus $area): string => $area->area->name, $this->candidates($record, $context));
        return new RecordActionDescriptor(
            self::text($context, 'takeSetup.label', 'Take the initial setup from the source'),
            // Hlavní tlačítko, jakmile je zvolený první rok — do té doby vede Úvodní nastavení.
            self::yearChosen($record) ? RecordActionDescriptor::PRIMARY : RecordActionDescriptor::SECONDARY,
            confirm: self::text(
                $context,
                'takeSetup.confirm',
                'The areas of the step {step} that nobody has decided yet will be filled from the source and converted: {areas}. Continue?',
                ['step' => $this->stepName($context), 'areas' => implode(', ', $areas)],
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        $this->refuseWhenBusy($record, $context);
        if (!self::yearChosen($record)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'takeSetup.noYear',
                'The first converted year is not chosen — run the action Initial setup first.',
            ));
        }
        if ($this->candidates($record, $context) === []) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'takeSetup.nothing',
                'The step {step} has no undecided area the source can fill.',
                ['step' => $this->stepName($context)],
            ));
        }

        $modes = new AreaModes($context->db, $dsConfig, $this->connectors($context), $this->targets($context), $this->plan($context));
        try {
            $result = (new SetupFromSource($modes, $this->converter($context)))->apply($record, $context->userId);
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::form(AreaRuleTexts::ofException($context->config, $e));
        }

        $message = self::text($context, 'takeSetup.done', 'Filled from the source: {areas}.', [
            'areas' => implode(', ', array_map(static fn (PlanArea $area): string => $area->name, $result->taken)),
        ]);
        foreach ($result->results as $converted) {
            $message .= ' ' . ConvertTelling::result($context->config, $converted);
        }
        return $result->isClean() ? RecordActionResult::success($message) : RecordActionResult::warning($message);
    }

    /**
     * Oblasti, které akce převezme; žádné u zamčeného zdroje a při běžící úloze.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @return list<AreaStatus>
     */
    private function candidates(array $source, RecordActionContext $context): array
    {
        if ((string) ($source['state'] ?? '') !== SourceState::Open->value || $this->busy($source, $context)) {
            return [];
        }
        return SetupFromSource::candidates($this->planStatus($source, $context));
    }

    /** @param array<string, mixed> $source */
    private static function yearChosen(array $source): bool
    {
        return ($source['convert_from'] ?? null) !== null;
    }

    private function stepName(RecordActionContext $context): string
    {
        foreach ($this->plan($context)->steps() as $step) {
            if ($step->id === ConversionPlan::STEP_SETUP) {
                return $step->name;
            }
        }
        return ConversionPlan::STEP_SETUP;
    }
}
