<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;

/**
 * Počty položek jedné mapy podle stavu a druhu návrhu (#185 D40, task U4).
 * Vedle všech položek drží zvlášť ty, které **čekají na rozhodnutí**:
 * položka, která v aktivním snímku chybí (`present = 0`), se nepřevádí
 * a rozhodnutí nepotřebuje.
 */
final readonly class MapCounts
{
    /**
     * @param int $approved schválené položky s cílem
     * @param int $skipped schválené položky „nepřevádět“
     * @param int $absent položky, které v aktivním snímku chybí
     * @param array<string, int> $proposed druh návrhu → počet navržených položek
     * @param array<string, int> $pendingProposed totéž jen z položek ve snímku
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
    ) {
    }

    /**
     * Z řádků agregace `state`, `action`, `proposed_by`, `present`, `cnt`.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function fromRows(array $rows): self
    {
        $total = $unmapped = $approved = $skipped = $absent = $pendingUnmapped = 0;
        $proposed = [];
        $pendingProposed = [];
        foreach ($rows as $row) {
            $count = (int) $row['cnt'];
            $present = (int) $row['present'] === 1;
            $total += $count;
            if (!$present) {
                $absent += $count;
            }
            switch ((string) $row['state']) {
                case EntryState::Approved->value:
                    if ((string) ($row['action'] ?? '') === EntryAction::Skip->value) {
                        $skipped += $count;
                    } else {
                        $approved += $count;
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
        return new self($total, $unmapped, $approved, $skipped, $absent, $proposed, $pendingUnmapped, $pendingProposed);
    }

    public function proposedTotal(): int
    {
        return array_sum($this->proposed);
    }
}
