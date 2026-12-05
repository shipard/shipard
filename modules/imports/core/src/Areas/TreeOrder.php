<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Pořadí zápisu oblasti se stromem (#185 D123) — čistá funkce nad plánem
 * převodu. Dokument cílové tabulky hlídá strom při každém uložení
 * (nadřazený záznam musí být živý, archivovat nejde záznam se živým
 * podřízeným), takže na pořadí záleží:
 *
 * - **zápis** ({@see write()}): obnova → založení → aktualizace,
 *   **nadřazený řádek vždy dřív než podřízený**. Položka, jejíž nadřazený
 *   řádek se zapisuje v pozdější fázi (obnovovaná pod právě zakládanou),
 *   jde až za něj. Mezi položkami, které jsou na řadě současně, rozhoduje
 *   fáze a pak přirozené pořadí klíče (`9` před `10`) — nově založené
 *   řádky tak přijdou mezi sourozence v pořadí kódů,
 * - **archivace** ({@see archive()}): od listů.
 *
 * Kdo je nadřazený řádek položky, říká {@see AreaDiffItem::$treeParent}:
 * čekající odkaz jmenuje položku, která se v tomto běhu zakládá, id řádek,
 * který v cíli je. Vazba mimo zapisované položky pořadí neovlivní.
 */
final class TreeOrder
{
    /** Fáze zápisu v pořadí. */
    private const PHASES = [AreaDiffGroup::Restore, AreaDiffGroup::Create, AreaDiffGroup::Update];

    /**
     * Řádky oblasti, které Převést obnovuje, zakládá a aktualizuje —
     * v pořadí zápisu.
     *
     * @return list<AreaDiffItem>
     */
    public static function write(AreaDiff $diff): array
    {
        /** @var list<AreaDiffItem> $items */
        $items = [];
        $phases = [];
        $bySource = [];
        $byTarget = [];
        foreach (self::PHASES as $phase => $group) {
            foreach ($diff->items($group) as $item) {
                $index = count($items);
                $items[] = $item;
                $phases[] = $phase;
                $bySource[$item->sourceKey] = $index;
                if ($item->targetId !== null) {
                    $byTarget[$item->targetId] = $index;
                }
            }
        }

        // Kdo čeká na koho: podřízený na zápis nadřazeného řádku.
        $waits = array_fill(0, count($items), false);
        $dependants = [];
        foreach ($items as $index => $item) {
            $parent = $item->treeParent;
            $on = match (true) {
                $parent instanceof PendingReference => $bySource[$parent->key] ?? null,
                $parent === null => null,
                default => $byTarget[$parent] ?? null,
            };
            if ($on !== null && $on !== $index) {
                $waits[$index] = true;
                $dependants[$on][] = $index;
            }
        }

        $before = static fn (int $a, int $b): int => $phases[$a] <=> $phases[$b]
            ?: strnatcasecmp((string) $items[$a]->key, (string) $items[$b]->key)
            ?: $a <=> $b;
        $ready = new class ($before) extends \SplHeap {
            /** @param \Closure(int, int): int $before */
            public function __construct(private readonly \Closure $before)
            {
            }

            protected function compare(mixed $value1, mixed $value2): int
            {
                // Halda dává největší prvek — první na řadě je „největší“.
                return ($this->before)($value2, $value1);
            }
        };
        foreach ($waits as $index => $waiting) {
            if (!$waiting) {
                $ready->insert($index);
            }
        }

        $order = [];
        $written = [];
        while (!$ready->isEmpty()) {
            $index = $ready->extract();
            $written[$index] = true;
            $order[] = $items[$index];
            foreach ($dependants[$index] ?? [] as $dependant) {
                $ready->insert($dependant);
            }
        }
        // Co zbylo, čeká samo na sebe (cyklus mezi řádky, které v cíli už
        // jsou) — zapíše se nakonec a dokument cíle ho odmítne.
        $rest = array_values(array_diff(array_keys($items), array_keys($written)));
        usort($rest, $before);
        foreach ($rest as $index) {
            $order[] = $items[$index];
        }
        return $order;
    }

    /**
     * Řádky oblasti, které Převést archivuje — od listů: podřízený dřív
     * než jeho nadřazený řádek, na stejné úrovni podle klíče.
     *
     * @return list<AreaDiffItem>
     */
    public static function archive(AreaDiff $diff): array
    {
        $items = $diff->items(AreaDiffGroup::Archive);
        $byTarget = [];
        foreach ($items as $index => $item) {
            if ($item->targetId !== null) {
                $byTarget[$item->targetId] = $index;
            }
        }
        // Hloubka mezi archivovanými: kolik nadřazených řádků se archivuje s ním.
        $depths = [];
        foreach ($items as $index => $item) {
            $depth = 0;
            $seen = [$index => true];
            $at = $item;
            while (is_int($at->treeParent) && isset($byTarget[$at->treeParent]) && !isset($seen[$byTarget[$at->treeParent]])) {
                $next = $byTarget[$at->treeParent];
                $seen[$next] = true;
                $at = $items[$next];
                $depth++;
            }
            $depths[$index] = $depth;
        }
        $order = array_keys($items);
        usort(
            $order,
            static fn (int $a, int $b): int => $depths[$b] <=> $depths[$a]
                ?: strnatcasecmp((string) $items[$a]->key, (string) $items[$b]->key)
                ?: $a <=> $b,
        );
        return array_map(static fn (int $index): AreaDiffItem => $items[$index], $order);
    }
}
