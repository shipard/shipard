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
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Akce **Odemknout** na oblasti převodu (#185 D67, task U7). Stojí-li na
 * oblasti hotové oblasti navazujících kroků, odemkne je **s ní** (#225
 * D14): potvrzení je vyjmenuje a všechny se odemknou v jedné transakci od
 * konce plánu. Bez navazujících je to odemčení jedné oblasti jako dřív.
 * Rozhodnutí ani data akce nemění.
 */
class UnlockAreaAction extends PlanActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return AreaStore::isLocked($record) && $this->plan($context)->area((string) ($record['area'] ?? '')) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $dependents = self::names((new AreaLocks($context->db, $this->plan($context)))->blockers((string) ($record['area'] ?? '')));
        return new RecordActionDescriptor(
            self::text($context, 'unlock.label', 'Unlock'),
            confirm: $dependents === ''
                ? self::text(
                    $context,
                    'unlock.confirm',
                    'The area {area} will be unlocked: its decisions can change again and Convert may rewrite its records. Continue?',
                    ['area' => $this->areaName($record, $context)],
                )
                : self::text(
                    $context,
                    'unlock.confirmDependents',
                    'The area {area} will be unlocked together with the done areas of the following steps: {areas}. Their decisions can change again and Convert may rewrite their records; no decision and no data change by unlocking. Continue?',
                    ['area' => $this->areaName($record, $context), 'areas' => $dependents],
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
            $dependents = (new AreaLocks($context->db, $this->plan($context)))->unlock((string) ($record['area'] ?? ''), $context->userId, withDependents: true);
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::form(AreaRuleTexts::ofException($context->config, $e));
        }
        $area = $this->areaName($record, $context);
        // Co se odemklo, říká výsledek — výčet platí k okamžiku provedení.
        return RecordActionResult::success($dependents === []
            ? self::text($context, 'unlock.done', 'The area {area} is unlocked.', ['area' => $area])
            : self::text(
                $context,
                'unlock.doneDependents',
                'The area {area} is unlocked, and with it the areas of the following steps: {areas}.',
                ['area' => $area, 'areas' => self::names($dependents)],
            ));
    }

    /** @param list<PlanArea> $areas */
    private static function names(array $areas): string
    {
        return implode(', ', array_map(static fn (PlanArea $area): string => $area->name, $areas));
    }
}
