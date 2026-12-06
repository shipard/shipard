<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\PendingEntries;

/**
 * Počty položek jedné mapy podle stavu a druhu návrhu (#185 D40, task U4).
 * Vedle všech položek drží zvlášť ty, které **čekají na rozhodnutí**:
 * položka, která v aktivním snímku chybí (`present = 0`), se nepřevádí
 * a rozhodnutí nepotřebuje.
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
     * @param array<string, int> $pendingProposed totéž jen z položek ve snímku
     * @param int $pendingCreate schválená „založit“ u položek ve snímku
     * @param int $pending položky ve snímku bez schváleného rozhodnutí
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
    ) {
    }

    /**
     * Z řádků agregace `state`, `action`, `proposed_by`, `present`, `cnt`.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function fromRows(array $rows): self
    {
        $total = $unmapped = $approved = $skipped = $absent = $pendingUnmapped = $pendingCreate = $pending = 0;
        $proposed = [];
        $pendingProposed = [];
        foreach ($rows as $row) {
            $count = (int) $row['cnt'];
            $present = (int) $row['present'] === 1;
            $total += $count;
            if (!$present) {
                $absent += $count;
            }
            if (PendingEntries::isPending($row, true)) {
                $pending += $count;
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
                    if ($present) {
                        $pendingProposed[$proposer] = ($pendingProposed[$proposer] ?? 0) + $count;
                    }
                    break;
                default:
                    $unmapped += $count;
                    if ($present) {
                        $pendingUnmapped += $count;
                    }
            }
        }
        return new self($total, $unmapped, $approved, $skipped, $absent, $proposed, $pendingUnmapped, $pendingProposed, $pendingCreate, $pending);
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
