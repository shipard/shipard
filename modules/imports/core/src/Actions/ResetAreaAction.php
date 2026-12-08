<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaModes;
use Shipard\Module\Imports\Core\Areas\AreaReset;
use Shipard\Module\Imports\Core\Areas\AreaResetRules;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Akce **Reset oblasti** (#185 D88): vrátí oblast na „nerozhodnuto“
 * a odemkne ji — spolu se zamčenými oblastmi kroků, které na kroku oblasti
 * závisí. Potvrzení je vyjmenuje. Rozhodnutí map ani data se nemění;
 * změna způsobu oblasti, která už má převedené záznamy, se do dat promítne
 * až akcí Přestavět z rozhodnutí.
 *
 * Nabízí se u oblasti se zvoleným způsobem nebo zamčené, dokud na zdroji
 * neběží úloha.
 */
class ResetAreaAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        if ($context->dsConfig === null
            || $this->plan($context)->area((string) ($record['area'] ?? '')) === null
            || !AreaResetRules::available(AreaStore::modeOf($record), AreaStore::isLocked($record))) {
            return false;
        }
        $source = $this->openSource($context);
        return $source === null || !$this->busy($source, $context);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $params = ['area' => $this->areaName($record, $context)];
        $dependent = $this->dependent($record, $context);
        return new RecordActionDescriptor(
            self::text($context, 'reset.label', 'Reset the area'),
            confirm: $dependent === ''
                ? self::text(
                    $context,
                    'reset.confirm',
                    'The area {area} returns to undecided and is unlocked. The decisions of the maps and the data do not change. Continue?',
                    $params,
                )
                : self::text(
                    $context,
                    'reset.confirmDependent',
                    'The area {area} and the areas of the following steps marked as done ({areas}) return to undecided and are unlocked. The decisions of the maps and the data do not change. Continue?',
                    $params + ['areas' => $dependent],
                ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $source = $this->openSource($context);
        if ($source !== null) {
            $this->refuseWhenBusy($source, $context);
        }
        try {
            $reset = $this->areaReset($context)->reset((string) ($record['area'] ?? ''), $context->userId);
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::form(AreaRuleTexts::ofException($context->config, $e));
        }
        return RecordActionResult::success(self::text(
            $context,
            'reset.done',
            'Undecided again: {areas}.',
            ['areas' => self::names($reset)],
        ));
    }

    /**
     * Zamčené oblasti navazujících kroků, které se vrátí s oblastí — jména
     * oddělená čárkou, prázdné = žádné.
     *
     * @param array<string, mixed> $record
     */
    private function dependent(array $record, RecordActionContext $context): string
    {
        return self::names(array_slice($this->areaReset($context)->scope((string) ($record['area'] ?? '')), 1));
    }

    private function areaReset(RecordActionContext $context): AreaReset
    {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        $plan = $this->plan($context);
        return new AreaReset(
            $context->db,
            $plan,
            new AreaModes($context->db, $dsConfig, $this->connectors($context), $this->targets($context), $plan, $this->standardFills($context)),
        );
    }

    /** @param list<PlanArea> $areas */
    private static function names(array $areas): string
    {
        return implode(', ', array_map(static fn (PlanArea $area): string => $area->name, $areas));
    }
}
