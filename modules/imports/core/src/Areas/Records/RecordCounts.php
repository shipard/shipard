<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

/**
 * Počty výsledků oblasti záznamů po stavu a skupině (#185 D117, D119) —
 * agregace `imports_core_records` jedním dotazem ({@see RecordStore::counts()}).
 *
 * Nález je stav {@see RecordState::isFinding()} a navíc převedený záznam
 * s uloženými nálezy: jiný nález než chybu účtování převedený záznam nemá.
 */
final readonly class RecordCounts
{
    /**
     * @param list<array{state: RecordState, group: string, count: int, withFindings: int}> $rows
     */
    public function __construct(public array $rows = [])
    {
    }

    public function total(?string $group = null): int
    {
        return $this->sum(static fn (array $row): int => $row['count'], $group);
    }

    public function of(RecordState $state, ?string $group = null): int
    {
        return $this->sum(static fn (array $row): int => $row['state'] === $state ? $row['count'] : 0, $group);
    }

    /** Záznamy s nálezem: stavy-nálezy a převedené s chybou účtování. */
    public function findings(?string $group = null): int
    {
        return $this->sum(
            static fn (array $row): int => match (true) {
                $row['state']->isFinding() => $row['count'],
                $row['state'] === RecordState::Converted => $row['withFindings'],
                default => 0,
            },
            $group,
        );
    }

    /** Převedené záznamy, které nález nedrží — s chybou účtování se nepočítají. */
    public function convertedClean(?string $group = null): int
    {
        return $this->sum(
            static fn (array $row): int => $row['state'] === RecordState::Converted ? $row['count'] - $row['withFindings'] : 0,
            $group,
        );
    }

    /** Vyřízené záznamy: převedené bez nálezu a ty, které se nepřevádějí. */
    public function settled(?string $group = null): int
    {
        return $this->convertedClean($group) + $this->of(RecordState::Skipped, $group);
    }

    /** @return list<string> skupiny, které mají aspoň jeden výsledek */
    public function groups(): array
    {
        $groups = [];
        foreach ($this->rows as $row) {
            $groups[$row['group']] = true;
        }
        return array_map(strval(...), array_keys($groups));
    }

    /** @param \Closure(array{state: RecordState, group: string, count: int, withFindings: int}): int $value */
    private function sum(\Closure $value, ?string $group): int
    {
        $sum = 0;
        foreach ($this->rows as $row) {
            if ($group === null || $row['group'] === $group) {
                $sum += $value($row);
            }
        }
        return $sum;
    }
}
