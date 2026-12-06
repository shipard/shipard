<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Texts;

/**
 * Položky, které hromadné schválení přeskočilo, protože jim chybí povinný
 * vstup založení (#185 D127) — počty podle toho, co chybí, a jedna věta do
 * souhrnu: „Přeskočeno 12 — chybí Typ smlouvy.“
 */
final class SkippedInputs
{
    /** @var array<string, int> co chybí (názvy sloupců) → počet položek */
    private array $counts = [];

    /**
     * @param array<string, mixed> $map řádek mapy přeskočené položky
     */
    public function add(EntryDecisions $decisions, array $map, InputsMissing $refused): void
    {
        $definition = $decisions->definitionOf($map);
        $names = $definition === null ? implode(', ', $refused->columns) : $decisions->columnNames($definition, $refused->columns);
        $this->counts[$names] = ($this->counts[$names] ?? 0) + 1;
    }

    public function count(): int
    {
        return array_sum($this->counts);
    }

    /** Věta souhrnu; prázdná, když se nic nepřeskočilo. */
    public function sentence(?ConfigRuntime $config): string
    {
        $sentences = [];
        foreach ($this->counts as $columns => $count) {
            $sentences[] = Texts::t(
                $config,
                'bulk.skippedInputs',
                'Skipped {count} — missing {columns}.',
                ['count' => $count, 'columns' => $columns],
            );
        }
        return implode(' ', $sentences);
    }
}
