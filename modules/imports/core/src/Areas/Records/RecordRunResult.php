<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Výsledek jednoho běhu převodu záznamů ({@see RecordConverter::run()}) —
 * počty po stavech a skupinách za záznamy, kterých se běh týkal, první
 * nálezy slovy a čas.
 */
final readonly class RecordRunResult
{
    /** Nejvýš tolik nálezů nese výsledek slovy. */
    public const EXAMPLES_MAX = 5;

    /**
     * @param bool $check běh Zkontrolovat — do cíle se nic nezapsalo
     * @param string|null $refused kód pravidla, proč běh nezačal ({@see \Shipard\Module\Imports\Core\Areas\AreaRuleException})
     * @param int $processed záznamy zdroje, které běh prošel
     * @param int|null $total kolik jich úplný běh čekal; `null` u běhu s filtrem
     * @param array<string, array<string, int>> $counts stav → skupina → počet
     * @param int $created záznamy, které běh v cíli založil
     * @param int $withFindings záznamy s nálezem (stavy-nálezy a převedené s chybou účtování)
     * @param list<array{key: string, label: string, state: string, code: string, message: string}> $examples první nálezy
     * @param float $seconds jak dlouho běh trval
     * @param int $peakMemory nejvyšší obsazená paměť procesu v bajtech
     */
    public function __construct(
        public PlanArea $area,
        public bool $check,
        public ?string $refused = null,
        public int $processed = 0,
        public ?int $total = null,
        public array $counts = [],
        public int $created = 0,
        public int $withFindings = 0,
        public array $examples = [],
        public float $seconds = 0.0,
        public int $peakMemory = 0,
    ) {
    }

    public static function refused(PlanArea $area, string $rule, bool $check): self
    {
        return new self($area, $check, refused: $rule);
    }

    public function of(RecordState $state, ?string $group = null): int
    {
        $groups = $this->counts[$state->value] ?? [];
        return $group === null ? array_sum($groups) : ($groups[$group] ?? 0);
    }

    /** Běh proběhl a žádný záznam nemá nález. */
    public function isClean(): bool
    {
        return $this->refused === null && $this->withFindings === 0;
    }

    /**
     * Věta o běhu pro souhrn úlohy a výpis konzole — anglicky jako ostatní
     * zprávy úloh; běh s nálezem začíná varováním.
     */
    public function summary(): string
    {
        if ($this->refused !== null) {
            return "Warning: the records of the area {$this->area->id} were not " . ($this->check ? 'checked' : 'converted') . ": {$this->refused}.";
        }
        $states = [];
        foreach ($this->counts as $state => $groups) {
            $states[] = $state . ' ' . array_sum($groups);
        }
        return sprintf(
            '%s%s %d %s%s%s%s%s (%s s).',
            $this->withFindings > 0 ? 'Warning: ' : '',
            $this->check ? 'Checked' : 'Converted',
            $this->processed,
            $this->processed === 1 ? 'record' : 'records',
            $this->total === null ? ' (filtered run)' : " of {$this->total}",
            $states === [] ? '' : ' — ' . implode(', ', $states),
            $this->check ? '' : "; created {$this->created}",
            $this->withFindings > 0 ? "; {$this->withFindings} with findings" : '',
            number_format($this->seconds, 1, '.', ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $states = [];
        foreach ($this->counts as $state => $groups) {
            $states[$state] = array_sum($groups);
        }
        return [
            'area' => $this->area->id,
            'check' => $this->check,
            'refused' => $this->refused,
            'processed' => $this->processed,
            'total' => $this->total,
            'created' => $this->created,
            'withFindings' => $this->withFindings,
            'states' => $states,
            'groups' => $this->counts,
            'examples' => $this->examples,
            'seconds' => round($this->seconds, 2),
            'peakMemory' => $this->peakMemory,
        ];
    }
}
