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
 *   oblast se vrátila; počty říkají, co se zapsat mělo,
 * - `locked` — oblast je zamčená (Hotovo): konflikt nevyřeší Převést, ale
 *   odemčení a změna rozhodnutí,
 * - `standardRows`, `parametersSet` — výchozí data Shipardu a parametry
 *   způsobu oblasti (D84): doplněné řádky a nastavené parametry, nanečisto
 *   kolik by jich bylo.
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
        public bool $locked = false,
        public int $standardRows = 0,
        public int $parametersSet = 0,
        public int $skippedChildren = 0,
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

    /** Kolik zápisů do cíle převod žádal — podle mapy, z výchozích dat i parametrů způsobu. */
    public function operations(): int
    {
        $total = $this->standardRows + $this->parametersSet;
        foreach (AreaDiffGroup::operations() as $group) {
            $total += $this->count($group);
        }
        return $total;
    }

    /**
     * Zamčená oblast s konfliktem — rozhodnutí změní jen odemčení. Konflikt
     * parametru (oblast `settings`) rozhodnutí nemá: řeší se v Nastavení.
     */
    public function hasLockedConflict(): bool
    {
        if (!$this->locked || $this->area->isSettings()) {
            return false;
        }
        foreach ($this->findings as $finding) {
            if ($finding->kind === AreaConvertFinding::CONFLICT) {
                return true;
            }
        }
        return false;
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
            'locked' => $this->locked,
            'counts' => $this->counts,
            'standardRows' => $this->standardRows,
            'parametersSet' => $this->parametersSet,
            'skippedChildren' => $this->skippedChildren,
            'findings' => array_map(static fn (AreaConvertFinding $finding): array => $finding->toArray(), $this->findings),
        ];
    }
}
