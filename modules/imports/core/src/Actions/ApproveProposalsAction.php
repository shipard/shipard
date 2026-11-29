<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryProposer;

/**
 * Hromadné schválení návrhů jednoho druhu na mapě (#185 task U7). Potvrzení
 * ukáže počet. Položky se schvalují jedna po druhé — chyba jedné ostatní
 * nezastaví a souhrn chyb je ve výsledku.
 */
abstract class ApproveProposalsAction extends ImportActionBase
{
    private const ERRORS_SHOWN = 5;

    /** Druh návrhu, který akce schvaluje. */
    abstract protected function proposer(): EntryProposer;

    /** @return array{string, string} klíč a anglický text popisku akce */
    abstract protected function label(): array;

    /** @return array{string, string} klíč a anglický text potvrzení s `{count}` */
    abstract protected function confirmation(): array;

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->pending($record, $context) > 0;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        [$labelKey, $label] = $this->label();
        [$confirmKey, $confirm] = $this->confirmation();
        return new RecordActionDescriptor(
            self::text($context, $labelKey, $label),
            confirm: self::text($context, $confirmKey, $confirm, ['count' => $this->pending($record, $context)]),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $decisions = $this->decisions($context);
        $approved = 0;
        $errors = [];
        foreach ($this->store($context)->proposedBy((int) ($record['id'] ?? 0), $this->proposer()) as $entry) {
            try {
                $decisions->approve($entry, $record, $context->userId);
                $approved++;
            } catch (DecisionRefused $e) {
                $errors[] = $entry['source_key'] . ': ' . $e->getMessage();
            }
        }

        if ($errors === []) {
            return RecordActionResult::success(self::text($context, 'bulk.done', 'Approved entries: {count}.', ['count' => $approved]));
        }
        $shown = array_slice($errors, 0, self::ERRORS_SHOWN);
        if (count($errors) > self::ERRORS_SHOWN) {
            $shown[] = '…';
        }
        return RecordActionResult::warning(self::text(
            $context,
            'bulk.partial',
            'Approved entries: {count}, failed: {failed}. {errors}',
            ['count' => $approved, 'failed' => count($errors), 'errors' => implode(' | ', $shown)],
        ));
    }

    /** @param array<string, mixed> $record řádek mapy */
    private function pending(array $record, RecordActionContext $context): int
    {
        return $this->store($context)->proposedCounts((int) ($record['id'] ?? 0))[$this->proposer()->value] ?? 0;
    }
}
