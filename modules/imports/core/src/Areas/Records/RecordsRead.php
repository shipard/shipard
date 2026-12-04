<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Imports\Core\Connector\RecordGroup;

/**
 * Podklad stavu oblasti záznamů (#185 D119, task import-records U8) —
 * skupiny záznamů zdroje s počty, výsledky po záznamech a časy běhů; nebo
 * důvod, proč ho přečíst nejde ({@see RecordsReader}).
 *
 * Oblast je **vyrovnaná**, když jsou všechny převoditelné záznamy převedené
 * nebo „nepřevádí se“, žádný nemá nález a výsledky jsou z úplného běhu
 * Převést nad aktivním snímkem.
 */
final readonly class RecordsRead
{
    /** Konektor zdroje záznamy oblasti nedodává (nemá `RecordSource`), nebo zdroj konektor nemá. */
    public const NOT_SUPPORTED = 'recordsNotSupported';
    /** Podklad nejde přečíst: zdroj nemá aktivní snímek, konektor selhal. */
    public const UNAVAILABLE = 'recordsUnavailable';

    /**
     * @param list<RecordGroup> $groups skupiny záznamů zdroje v převáděném období
     * @param RecordCounts $counts výsledky po stavu a skupině
     * @param \DateTimeImmutable|null $checkedAt čas poslední kontroly některého záznamu
     * @param \DateTimeImmutable|null $convertedAt čas posledního převedení některého záznamu
     * @param bool $outdated výsledky nejsou z úplného běhu Převést nad
     *        aktivním snímkem (běh jen s filtrem, snímek načtený až po něm)
     * @param string|null $problem kód důvodu (`NOT_SUPPORTED`, `UNAVAILABLE`); `null` = podklad je k dispozici
     * @param string|null $detail anglická věta k důvodu `UNAVAILABLE`
     */
    public function __construct(
        public array $groups = [],
        public RecordCounts $counts = new RecordCounts(),
        public ?\DateTimeImmutable $checkedAt = null,
        public ?\DateTimeImmutable $convertedAt = null,
        public bool $outdated = false,
        public ?string $problem = null,
        public ?string $detail = null,
    ) {
    }

    public static function failed(string $problem, ?string $detail = null): self
    {
        return new self(problem: $problem, detail: $detail);
    }

    /** Záznamy zdroje, které se převádějí. */
    public function convertible(): int
    {
        return array_sum(array_map(static fn (RecordGroup $group): int => $group->convertible ? $group->count : 0, $this->groups));
    }

    /** Záznamy zdroje ve skupinách, které se nepřevádějí — nejsou nález. */
    public function notConvertible(): int
    {
        return array_sum(array_map(static fn (RecordGroup $group): int => $group->convertible ? 0 : $group->count, $this->groups));
    }

    /** Kolik záznamů na Převést ještě čeká — bez těch s nálezem, ty Převést nevyřeší. */
    public function toConvert(): int
    {
        return max(0, $this->convertible() - $this->counts->settled() - $this->counts->findings());
    }

    public function findings(): int
    {
        return $this->counts->findings();
    }

    public function isSettled(): bool
    {
        return $this->problem === null
            && $this->findings() === 0
            && $this->counts->settled() >= $this->convertible()
            // Bez výsledků není co mít zastaralé — zdroj nemá co převádět.
            && (!$this->outdated || $this->counts->total() === 0);
    }
}
