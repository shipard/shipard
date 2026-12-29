<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\NeededEntries;
use Shipard\Module\Imports\Core\Maps\PendingEntries;

/**
 * Počty položek jedné mapy podle stavu a druhu návrhu (#185 D40, task U4).
 * Vedle všech položek drží zvlášť ty, které **čekají na rozhodnutí**:
 * položka, která v aktivním snímku chybí (`present = 0`), se nepřevádí
 * a rozhodnutí nepotřebuje — stejně jako položka, kterou převod
 * nepotřebuje (`need`, #225 D4). Položky bez rozhodnutí, na které převod
 * nečeká, počítá zvlášť: nabízené (`need = 1`) a nepotřebné (`need = 0`).
 *
 * Počty jsou agregace bez vstupů založení (D127): schválené „založit“,
 * kterému chybí povinný vstup, tu mezi čekajícími není. Čte je jen oblast,
 * kde se z mapy nezakládá (tam čeká každé schválené „založit“); kde se
 * zakládá, počítá stav oblasti plán převodu (`Areas\AreaDiff`) a agenda
 * podmínku {@see PendingEntries::condition()} s povinnými vstupy.
 */
final readonly class MapCounts
{
    /**
     * @param int $approved schválené položky s cílem
     * @param int $skipped schválené položky „nepřevádět“
     * @param int $absent položky, které v aktivním snímku chybí
     * @param array<string, int> $proposed druh návrhu → počet navržených položek
     * @param array<string, int> $pendingProposed totéž jen z potřebných položek ve snímku
     * @param int $pendingCreate schválená „založit“ u potřebných položek ve snímku
     * @param int $pending potřebné položky ve snímku bez schváleného rozhodnutí
     * @param array<string, int> $offeredProposed druh návrhu → navržené položky
     *        ve snímku, které se nabízejí k hromadnému schválení (`need > 0`)
     * @param int $offeredUnmapped položky ve snímku bez návrhu, které se
     *        nabízejí k výběru cíle (`need > 0`, #225 D9) — počet tlačítka
     *        a filtru „K výběru“
     * @param int $optional položky ve snímku bez schváleného rozhodnutí, na
     *        které převod nečeká, ale nabízejí se (`need = 1`)
     * @param int $unneeded položky ve snímku bez schváleného rozhodnutí,
     *        které výběr nepotřebuje (`need = 0`)
     */
    public function __construct(
        public int $total = 0,
        public int $unmapped = 0,
        public int $approved = 0,
        public int $skipped = 0,
        public int $absent = 0,
        public array $proposed = [],
        public int $pendingUnmapped = 0,
        public array $pendingProposed = [],
        public int $pendingCreate = 0,
        public int $pending = 0,
        public array $offeredProposed = [],
        public int $optional = 0,
        public int $unneeded = 0,
        public int $offeredUnmapped = 0,
    ) {
    }

    /**
     * Z řádků agregace `state`, `action`, `proposed_by`, `present`, `need`, `cnt`.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function fromRows(array $rows): self
    {
        $total = $unmapped = $approved = $skipped = $absent = $pendingUnmapped = $pendingCreate = $pending = $optional = $unneeded = $offeredUnmapped = 0;
        $proposed = [];
        $pendingProposed = [];
        $offeredProposed = [];
        foreach ($rows as $row) {
            $count = (int) $row['cnt'];
            $present = (int) $row['present'] === 1;
            $need = NeededEntries::of($row);
            $needed = $present && $need === NeededEntries::NEEDED;
            $total += $count;
            if (!$present) {
                $absent += $count;
            }
            if (PendingEntries::isPending($row, true)) {
                $pending += $count;
            } elseif (PendingEntries::isOpen($row, true)) {
                $need === NeededEntries::OPTIONAL ? $optional += $count : $unneeded += $count;
            }
            switch ((string) $row['state']) {
                case EntryState::Approved->value:
                    if ((string) ($row['action'] ?? '') === EntryAction::Skip->value) {
                        $skipped += $count;
                    } else {
                        $approved += $count;
                        if (PendingEntries::isPending($row, false)) {
                            $pendingCreate += $count;
                        }
                    }
                    break;
                case EntryState::Proposed->value:
                    $proposer = (string) ($row['proposed_by'] ?? '');
                    $proposed[$proposer] = ($proposed[$proposer] ?? 0) + $count;
                    if ($needed) {
                        $pendingProposed[$proposer] = ($pendingProposed[$proposer] ?? 0) + $count;
                    }
                    if ($present && $need > NeededEntries::NONE) {
                        $offeredProposed[$proposer] = ($offeredProposed[$proposer] ?? 0) + $count;
                    }
                    break;
                default:
                    $unmapped += $count;
                    if ($needed) {
                        $pendingUnmapped += $count;
                    }
                    if ($present && $need > NeededEntries::NONE) {
                        $offeredUnmapped += $count;
                    }
            }
        }
        return new self(
            $total,
            $unmapped,
            $approved,
            $skipped,
            $absent,
            $proposed,
            $pendingUnmapped,
            $pendingProposed,
            $pendingCreate,
            $pending,
            $offeredProposed,
            $optional,
            $unneeded,
            $offeredUnmapped,
        );
    }

    /**
     * Kolik položek ve snímku čeká na rozhodnutí ({@see PendingEntries},
     * #185 D86, D91): nerozhodnuté a — v oblasti, kde se z mapy nezakládá —
     * i ty se schváleným „založit“, které tam neplatí.
     *
     * @param bool $allowsCreate smí mít položka v oblasti mapy schválené „založit“
     */
    public function toDecide(bool $allowsCreate): int
    {
        return $this->pending + ($allowsCreate ? 0 : $this->pendingCreate);
    }

    public function proposedTotal(): int
    {
        return array_sum($this->proposed);
    }
}
