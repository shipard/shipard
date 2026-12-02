<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Stav jedné oblasti převodu u zdroje převodu ({@see PlanStatus}).
 */
final readonly class AreaStatus
{
    /**
     * @param array<string, mixed>|null $row řádek evidence oblasti
     * @param array<string, mixed>|null $map řádek mapy oblasti u zdroje převodu
     * @param bool $hasDefinition konektor zdroje má pro oblast mapu
     * @param bool $stale mapa oblasti není aktuální
     * @param AreaDiff|null $diff plán převodu — jen ve způsobu `source` s mapou
     */
    public function __construct(
        public PlanArea $area,
        public ?array $row,
        public AreaMode $mode,
        public bool $locked,
        public ?array $map,
        public bool $hasDefinition,
        public bool $stale,
        public ?AreaDiff $diff,
        public AreaState $state,
    ) {
    }

    /** Čas posledního potvrzeného Převést. */
    public function convertedAt(): mixed
    {
        return $this->row['converted_at'] ?? null;
    }

    /** Položky ve snímku, o kterých ještě není rozhodnuto. */
    public function toDecide(): int
    {
        return $this->diff?->count(AreaDiffGroup::ToDecide) ?? 0;
    }

    /**
     * Zamčená oblast, které nový snímek přinesl hodnoty k rozhodnutí —
     * zůstává hotová, přehled na ně jen upozorní (U7).
     */
    public function hasNewValues(): bool
    {
        return $this->locked && $this->toDecide() > 0;
    }
}
