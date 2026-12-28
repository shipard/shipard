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
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Areas\SetupFromSource;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Akce **Převzít úvodní nastavení ze zdroje** na zdroji převodu (#185 D73,
 * D81): nerozhodnutým oblastem kroku Úvodní nastavení, které zdroj umí
 * dodat, dá způsob „ze zdroje“, schválí návrhy jejich map a krok převede
 * ({@see SetupFromSource}). Potvrzení říká, kolik návrhů se schválí.
 *
 * Nabízí se, dokud taková oblast existuje. Dokud není vybráno, co se
 * převádí, odkáže na průvodce Co chci převést — fiskální roky by se bez
 * prvního převáděného roku nerozhodly.
 */
class TakeSetupFromSourceAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->candidates($record, $context) !== [];
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $candidates = $this->candidates($record, $context);
        $areas = array_map(static fn (AreaStatus $area): string => $area->area->name, $candidates);
        $params = ['step' => $this->stepName($context), 'areas' => implode(', ', $areas)];
        $proposals = $this->proposals($record, $candidates, $context);
        return new RecordActionDescriptor(
            self::text($context, 'takeSetup.label', 'Take the initial setup from the source'),
            // Hlavní tlačítko, jakmile je zvolený první rok — do té doby vede Úvodní nastavení.
            self::yearChosen($record) ? RecordActionDescriptor::PRIMARY : RecordActionDescriptor::SECONDARY,
            confirm: $proposals > 0
                ? self::text(
                    $context,
                    'takeSetup.confirmProposals',
                    'The areas of the step {step} that nobody has decided yet will be filled from the source and converted: {areas}. The proposals of their maps will be approved: {count}. Continue?',
                    $params + ['count' => $proposals],
                )
                : self::text(
                    $context,
                    'takeSetup.confirm',
                    'The areas of the step {step} that nobody has decided yet will be filled from the source and converted: {areas}. Continue?',
                    $params,
                ),
        );
    }

    /**
     * Kolik návrhů map akce schválí — položky ve snímku s návrhem v mapách
     * oblastí, které přebírá.
     *
     * @param array<string, mixed> $source
     * @param list<AreaStatus> $candidates
     */
    private function proposals(array $source, array $candidates, RecordActionContext $context): int
    {
        $store = new MapStore($context->db);
        $maps = SetupFromSource::mapsToApprove(
            $store,
            $this->plan($context),
            $source,
            array_map(static fn (AreaStatus $area): string => $area->area->id, $candidates),
        );
        if ($maps === []) {
            return 0;
        }
        $counts = $store->entryCounts((int) $source['id']);
        $total = 0;
        foreach ($maps as $map) {
            $total += array_sum(($counts[(int) $map['id']] ?? null)?->offeredProposed ?? []);
        }
        return $total;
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
                'The conversion scope is not chosen — run the action What to convert first.',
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

        $modes = new AreaModes($context->db, $dsConfig, $this->connectors($context), $this->targets($context), $this->plan($context), $this->standardFills($context));
        try {
            $result = (new SetupFromSource(
                $modes,
                $this->converter($context),
                new MapStore($context->db),
                $this->decisions($context),
                $this->plan($context),
                $context->config,
            ))->apply($record, $context->userId);
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::form(AreaRuleTexts::ofException($context->config, $e));
        }

        $message = self::text($context, 'takeSetup.done', 'Filled from the source: {areas}.', [
            'areas' => implode(', ', array_map(static fn (PlanArea $area): string => $area->name, $result->taken)),
        ]);
        if ($result->approved > 0) {
            $message .= ' ' . self::text($context, 'takeSetup.approved', 'Proposals approved: {count}.', ['count' => $result->approved]);
        }
        if ($result->warnings !== []) {
            $message .= ' ' . self::text($context, 'takeSetup.refused', 'Not approved — {problems}', ['problems' => implode(' ', $result->warnings)]);
        }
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
        // Rozsah vybraný a s doklady i první rok (#225 D6); bez vybraného rozsahu první rok.
        return SourceScope::ofSource($source)->isSet();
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
