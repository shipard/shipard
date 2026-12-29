<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Overview;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Maps\PendingEntries;
use Shipard\Module\Imports\Core\Overview\MapCounts;

/**
 * Počty položek mapy (#225 D9): „čeká na to převod?“ (`need = 2`) a „má se
 * to nabídnout?“ (`need > 0`) jsou dvě otázky — stav oblasti čte první,
 * tlačítka a seznamy druhou.
 */
class MapCountsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function row(string $state, int $need, int $count, ?string $action = null, ?string $proposer = null, int $present = 1): array
    {
        return ['state' => $state, 'action' => $action, 'proposed_by' => $proposer, 'present' => $present, 'need' => $need, 'cnt' => $count];
    }

    public function testOfferedEntriesAreCountedApartFromThePendingOnes(): void
    {
        $counts = MapCounts::fromRows([
            self::row('unmapped', 2, 3),
            self::row('unmapped', 1, 5),
            self::row('unmapped', 0, 7),
            self::row('unmapped', 2, 11, present: 0),
            self::row('proposed', 2, 2, 'map', 'sameCode'),
            self::row('proposed', 1, 4, 'map', 'samePrefix'),
            self::row('proposed', 0, 6, 'map', 'samePrefix'),
            self::row('approved', 1, 9, 'map', 'user'),
            self::row('approved', 2, 1, 'skip', 'user'),
        ]);

        // Převod čeká jen na potřebné…
        $this->assertSame(3, $counts->pendingUnmapped);
        $this->assertSame(['sameCode' => 2], $counts->pendingProposed);
        $this->assertSame(5, $counts->pending);
        // …ale nabízejí se i ty, na které nečeká.
        $this->assertSame(8, $counts->offeredUnmapped);
        $this->assertSame(['sameCode' => 2, 'samePrefix' => 4], $counts->offeredProposed);
        // Co rozsah nepotřebuje nebo ve snímku chybí, se nenabízí.
        $this->assertSame(9, $counts->optional);
        $this->assertSame(13, $counts->unneeded);
        $this->assertSame([26, 11, 9, 1], [$counts->unmapped, $counts->absent, $counts->approved, $counts->skipped]);
    }

    public function testOnlyNeedOneGivesTheButtonACount(): void
    {
        // Převod bez Dokladů: účty mají `need = 1` — nic nečeká, a přesto je co vybírat.
        $counts = MapCounts::fromRows([self::row('unmapped', 1, 12)]);

        $this->assertSame([0, 0], [$counts->pendingUnmapped, $counts->toDecide(true)]);
        $this->assertSame(12, $counts->offeredUnmapped);
        $this->assertSame(0, (new MapCounts())->offeredUnmapped);
    }

    public function testOfferedPredicateFollowsTheNeed(): void
    {
        foreach ([0 => [false, false], 1 => [true, false], 2 => [true, true]] as $need => [$offered, $pending]) {
            $row = ['present' => 1, 'need' => $need, 'state' => 'unmapped', 'action' => null];
            $this->assertSame([$offered, $pending], [PendingEntries::isOffered($row, true), PendingEntries::isPending($row, true)], "need {$need}");
            // Rozhodnutá položka a položka mimo snímek se nenabízí při žádné potřebě.
            $this->assertFalse(PendingEntries::isOffered(['state' => 'approved', 'action' => 'map'] + $row, true));
            $this->assertFalse(PendingEntries::isOffered(['present' => 0] + $row, true));
        }
        // Schválené „založit“ tam, kde se z mapy nezakládá, se nabízí dál.
        $create = ['present' => 1, 'need' => 1, 'state' => 'approved', 'action' => 'create'];
        $this->assertSame([false, true], [PendingEntries::isOffered($create, true), PendingEntries::isOffered($create, false)]);
    }

    public function testOfferedConditionDiffersFromThePendingOneOnlyInTheNeed(): void
    {
        [$pending, $pendingParams] = PendingEntries::condition('e', [7], [4 => ['currency']]);
        [$offered, $offeredParams] = PendingEntries::offeredCondition('e', [7], [4 => ['currency']]);

        $this->assertStringContainsString('e.`need` = 2', $pending);
        $this->assertStringContainsString('e.`need` > 0', $offered);
        $this->assertSame(str_replace('e.`need` = 2', 'e.`need` > 0', $pending), $offered);
        $this->assertSame($pendingParams, $offeredParams);
    }
}
