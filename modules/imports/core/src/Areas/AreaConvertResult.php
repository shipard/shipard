<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Výsledek akce Převést u jedné oblasti (#185 task U5): počty po skupinách
 * plánu převodu a nálezy.
 *
 * - `refused` — oblast převést nejde (kód pravidla), nic se nedělo,
 * - `dryRun` — počty jsou plán, nic se nezapsalo,
 * - `written = false` bez `dryRun` — zápis některého řádku selhal a celá
 *   oblast se vrátila; počty říkají, co se zapsat mělo.
 */
final readonly class AreaConvertResult
{
    /**
     * @param array<string, int> $counts skupina plánu převodu ({@see AreaDiffGroup}) → počet
     * @param list<AreaConvertFinding> $findings
     */
    public function __construct(
        public PlanArea $area,
        public bool $dryRun = false,
        public bool $written = false,
        public ?string $refused = null,
        public array $counts = [],
        public array $findings = [],
    ) {
    }

    public static function refused(PlanArea $area, string $rule, bool $dryRun = false): self
    {
        return new self($area, $dryRun, refused: $rule);
    }

    public function count(AreaDiffGroup $group): int
    {
        return $this->counts[$group->value] ?? 0;
    }

    /** Kolik zápisů do cíle plán převodu žádal. */
    public function operations(): int
    {
        $total = 0;
        foreach (AreaDiffGroup::operations() as $group) {
            $total += $this->count($group);
        }
        return $total;
    }

    /** Převod proběhl (nebo by proběhl) bez nálezů. */
    public function isClean(): bool
    {
        return $this->refused === null && $this->findings === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'area' => $this->area->id,
            'dryRun' => $this->dryRun,
            'written' => $this->written,
            'refused' => $this->refused,
            'counts' => $this->counts,
            'findings' => array_map(static fn (AreaConvertFinding $finding): array => $finding->toArray(), $this->findings),
        ];
    }
}
