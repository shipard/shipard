<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Počítadlo jednoho běhu převodu záznamů — z něj vznikne
 * {@see RecordRunResult}. Počítá každý záznam, kterého se běh týkal, i ten,
 * jehož výsledek se nezapisuje (převedený beze změny).
 */
final class RecordTally
{
    /** @var array<string, array<string, int>> stav → skupina → počet */
    private array $counts = [];
    private int $processed = 0;
    private int $created = 0;
    private int $withFindings = 0;
    /** @var list<array{key: string, label: string, state: string, code: string, message: string}> */
    private array $examples = [];

    /** Výsledek záznamu; `$created` = běh záznam v cíli právě založil. */
    public function add(RecordResult $result, bool $created = false): void
    {
        $finding = $result->state->isFinding() || $result->findings !== [];
        $this->count($result->state, $result->group, $finding);
        if ($created) {
            $this->created++;
        }
        if ($finding && count($this->examples) < RecordRunResult::EXAMPLES_MAX) {
            $first = $result->findings[0] ?? ['code' => $result->state->value, 'message' => ''];
            $this->examples[] = [
                'key' => $result->key,
                'label' => $result->label,
                'state' => $result->state->value,
                'code' => $first['code'],
                'message' => $first['message'],
            ];
        }
    }

    /** Záznam, jehož uložený výsledek běh nemění. */
    public function count(RecordState $state, string $group, bool $finding = false): void
    {
        // Zmizelý záznam zdroj nedodal — do prošlých záznamů zdroje se nepočítá.
        if ($state !== RecordState::Gone) {
            $this->processed++;
        }
        $this->counts[$state->value][$group] = ($this->counts[$state->value][$group] ?? 0) + 1;
        if ($finding) {
            $this->withFindings++;
        }
    }

    /** To, co konektor dodal a záznamem není — nejde ani uložit; běh není čistý. */
    public function lost(): void
    {
        $this->processed++;
        $this->withFindings++;
    }

    public function result(PlanArea $area, bool $check, ?int $total, float $seconds): RecordRunResult
    {
        ksort($this->counts);
        return new RecordRunResult(
            area: $area,
            check: $check,
            processed: $this->processed,
            total: $total,
            counts: $this->counts,
            created: $this->created,
            withFindings: $this->withFindings,
            examples: $this->examples,
            seconds: $seconds,
            peakMemory: memory_get_peak_usage(true),
        );
    }
}
