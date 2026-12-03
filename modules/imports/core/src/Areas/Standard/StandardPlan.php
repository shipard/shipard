<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\SettingsDiffRow;

/**
 * Co oblasti převodu chybí **mimo mapu** (#185 D84, task U3) — čistá data
 * ze {@see StandardReader}:
 *
 * - řádky výchozích dat, které by doplnily plniče oblasti (vlastní plnič ve
 *   způsobu „výchozí Shipardu“, plniče `ensure` i ve způsobu „ze zdroje“),
 * - parametry vrstvy C, které způsob oblasti nastavuje (`modeParameters`) —
 *   stejné skupiny jako oblast `settings`: nastavit / beze změny / konflikt
 *   (rozhodnutý parametr s jinou hodnotou se nepřepisuje, D71).
 *
 * Plnič, který doplnit nemůže (chybí druh osnovy), a konflikt parametru
 * jsou nálezy: Převést je nevyřeší a oblast s nimi není vyrovnaná.
 */
final readonly class StandardPlan
{
    /**
     * @param array<string, StandardMissing> $fills `id` plniče → co mu chybí,
     *        v pořadí, v jakém je Převést spustí
     * @param SettingsDiff|null $parameters plán parametrů způsobu; `null` =
     *        způsob žádné nenastavuje
     */
    public function __construct(
        public array $fills = [],
        public ?SettingsDiff $parameters = null,
    ) {
    }

    /**
     * Kolik řádků by plniče doplnily. Řádek, který chtějí dva plniče (účet
     * výchozí osnovy, který je i systémový), se počítá jednou.
     */
    public function missingRows(): int
    {
        $withoutKey = 0;
        foreach ($this->fills as $missing) {
            $withoutKey += max(0, $missing->count - count($missing->keys));
        }
        return count($this->missingKeys()) + $withoutKey;
    }

    /** @return list<string> klíče chybějících řádků (čísla účtů, kódy saldokont), každý jednou */
    public function missingKeys(): array
    {
        $keys = [];
        foreach ($this->fills as $missing) {
            foreach ($missing->keys as $key) {
                $keys[$key] = true;
            }
        }
        return array_map(strval(...), array_keys($keys));
    }

    /** @return array<string, string> `id` plniče → kód důvodu, proč doplnit nemůže */
    public function blocked(): array
    {
        $blocked = [];
        foreach ($this->fills as $id => $missing) {
            if ($missing->blocked !== null) {
                $blocked[$id] = $missing->blocked;
            }
        }
        return $blocked;
    }

    /** @return list<SettingsDiffRow> parametry, které Převést nastaví */
    public function parametersToSet(): array
    {
        return $this->parameters?->rows(AreaDiffGroup::Create) ?? [];
    }

    /** @return list<SettingsDiffRow> parametry rozhodnuté jinak, než způsob oblasti potřebuje */
    public function parameterConflicts(): array
    {
        return [
            ...($this->parameters?->rows(AreaDiffGroup::Conflict) ?? []),
            ...($this->parameters?->rows(AreaDiffGroup::Blocked) ?? []),
        ];
    }

    /** Kolik zápisů by Převést udělal: doplněné řádky a nastavené parametry. */
    public function operations(): int
    {
        return $this->missingRows() + count($this->parametersToSet());
    }

    /** Kolik nálezů Převést nevyřeší. */
    public function findings(): int
    {
        return count($this->blocked()) + count($this->parameterConflicts());
    }

    /** Nic nechybí a nic nebrání. */
    public function isSettled(): bool
    {
        return $this->operations() === 0 && $this->findings() === 0;
    }
}
