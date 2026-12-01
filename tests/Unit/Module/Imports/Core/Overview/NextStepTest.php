<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Overview;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Overview\ConversionState;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Overview\NextStep;

/**
 * Další krok převodu (#185 D40, task U2): první nesplněná podmínka v pořadí
 * snímek → konektor → vymazání tajemství → první rok → obnova map →
 * rozhodnutí položek. Před nimi stojí úlohy na pozadí (D61, D72): běžící
 * úloha, nedokončené Začít znovu a selhané nebo přerušené poslední načtení.
 */
class NextStepTest extends TestCase
{
    /** Stav, ve kterém je všechno splněné; test z něj vždy jednu věc pokazí. */
    private static function state(array $override = []): ConversionState
    {
        return new ConversionState(...$override + [
            'hasSnapshot' => true,
            'hasConnector' => true,
            'redacted' => true,
            'yearChosen' => true,
            'mapsCurrent' => true,
            'unmapped' => 0,
            'proposed' => [],
        ]);
    }

    /** @return iterable<string, array{array<string, mixed>, NextStep}> */
    public static function singleConditions(): iterable
    {
        yield 'běží úloha' => [['jobRunning' => true], NextStep::JobRunning];
        yield 'nedokončené Začít znovu' => [['restartFailed' => true], NextStep::RestartFailed];
        yield 'poslední načtení selhalo' => [['fetchFailed' => true], NextStep::FetchFailed];
        yield 'bez snímku' => [['hasSnapshot' => false], NextStep::LoadSnapshot];
        yield 'bez konektoru' => [['hasConnector' => false], NextStep::EnableConnector];
        yield 'snímek bez vymazání tajemství' => [['redacted' => false], NextStep::ReloadSnapshot];
        yield 'bez prvního roku' => [['yearChosen' => false], NextStep::Setup];
        yield 'neobnovené mapy' => [['mapsCurrent' => false], NextStep::RefreshMaps];
        yield 'nezmapované položky' => [['unmapped' => 2], NextStep::Decide];
        yield 'návrhy ke schválení' => [['proposed' => ['sameCode' => 1]], NextStep::Decide];
        yield 'nic nechybí' => [[], NextStep::Done];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('singleConditions')]
    public function testEachConditionGivesItsStep(array $override, NextStep $expected): void
    {
        $this->assertSame($expected, self::state($override)->nextStep());
    }

    public function testTheFirstUnmetConditionWins(): void
    {
        // Každý krok platí, i když nejsou splněné všechny pozdější podmínky.
        $later = ['hasConnector' => false, 'redacted' => false, 'yearChosen' => false, 'mapsCurrent' => false, 'unmapped' => 5];
        $order = [
            'hasSnapshot' => NextStep::LoadSnapshot,
            'hasConnector' => NextStep::EnableConnector,
            'redacted' => NextStep::ReloadSnapshot,
            'yearChosen' => NextStep::Setup,
            'mapsCurrent' => NextStep::RefreshMaps,
        ];
        // Před podmínkami převodu stojí tři kroky úloh na pozadí.
        $this->assertSame([NextStep::JobRunning, NextStep::RestartFailed, NextStep::FetchFailed], array_slice(NextStep::cases(), 0, 3));
        $this->assertSame(array_values($order), array_slice(NextStep::cases(), 3, count($order)));

        $state = ['hasSnapshot' => false] + $later;
        foreach ($order as $condition => $expected) {
            $this->assertSame($expected, self::state($state)->nextStep(), $condition);
            $state[$condition] = true;
        }
        $this->assertSame(NextStep::Decide, self::state($state)->nextStep());
    }

    public function testFetchJobComesBeforeEveryOtherStep(): void
    {
        // Běžící úloha i selhané načtení mají přednost před čímkoli dalším —
        // i u zdroje bez snímku a i tehdy, když jinak nic nechybí.
        $nothingElse = ['hasSnapshot' => false, 'hasConnector' => false, 'redacted' => false, 'yearChosen' => false, 'mapsCurrent' => false];

        $this->assertSame(NextStep::JobRunning, self::state(['jobRunning' => true] + $nothingElse)->nextStep());
        $this->assertSame(NextStep::FetchFailed, self::state(['fetchFailed' => true] + $nothingElse)->nextStep());
        $this->assertSame(NextStep::FetchFailed, self::state(['fetchFailed' => true])->nextStep());
        // Nová úloha po selhané: běží, takže se čeká na ni.
        $this->assertSame(NextStep::JobRunning, self::state(['jobRunning' => true, 'fetchFailed' => true])->nextStep());
    }

    public function testUnfinishedRestartComesBeforeEverythingButARunningJob(): void
    {
        // #185 D72: zdroj dat může být napůl smazaný — to je naléhavější než
        // cokoli z převodu i než selhané načtení snímku.
        $nothingElse = ['hasSnapshot' => false, 'hasConnector' => false, 'redacted' => false, 'yearChosen' => false, 'mapsCurrent' => false];

        $this->assertSame(NextStep::RestartFailed, self::state(['restartFailed' => true] + $nothingElse)->nextStep());
        $this->assertSame(NextStep::RestartFailed, self::state(['restartFailed' => true, 'fetchFailed' => true])->nextStep());
        // Nové Začít znovu už běží: čeká se na něj.
        $this->assertSame(NextStep::JobRunning, self::state(['jobRunning' => true, 'restartFailed' => true])->nextStep());
        $this->assertSame('warning', NextStep::RestartFailed->tone());
    }

    public function testBlockingStepsWarnAndTheLastOneIsASuccess(): void
    {
        $this->assertSame(
            ['info', 'warning', 'warning', 'warning', 'warning', 'warning', 'info', 'info', 'info', 'success'],
            array_map(static fn (NextStep $step): string => $step->tone(), NextStep::cases()),
        );
    }

    public function testPendingCountsUnmappedAndProposedEntries(): void
    {
        $this->assertSame(6, self::state(['unmapped' => 2, 'proposed' => ['sameCode' => 3, 'create' => 1]])->pending());
    }

    public function testMapCountsSplitEntriesByStateProposalAndPresence(): void
    {
        $counts = MapCounts::fromRows([
            ['state' => 'unmapped', 'action' => null, 'proposed_by' => null, 'present' => 1, 'cnt' => 3],
            ['state' => 'unmapped', 'action' => null, 'proposed_by' => null, 'present' => 0, 'cnt' => 1],
            ['state' => 'proposed', 'action' => 'map', 'proposed_by' => 'sameCode', 'present' => 1, 'cnt' => 5],
            ['state' => 'proposed', 'action' => 'skip', 'proposed_by' => 'unused', 'present' => 1, 'cnt' => 2],
            ['state' => 'proposed', 'action' => 'skip', 'proposed_by' => 'unused', 'present' => 0, 'cnt' => 4],
            ['state' => 'approved', 'action' => 'map', 'proposed_by' => 'sameCode', 'present' => 1, 'cnt' => 7],
            ['state' => 'approved', 'action' => 'skip', 'proposed_by' => 'user', 'present' => 1, 'cnt' => 6],
        ]);

        $this->assertSame(28, $counts->total);
        $this->assertSame(4, $counts->unmapped);
        $this->assertSame(['sameCode' => 5, 'unused' => 6], $counts->proposed);
        $this->assertSame(11, $counts->proposedTotal());
        $this->assertSame(7, $counts->approved);
        $this->assertSame(6, $counts->skipped);
        $this->assertSame(5, $counts->absent);
        // K rozhodnutí jsou jen položky, které ve snímku jsou.
        $this->assertSame(3, $counts->pendingUnmapped);
        $this->assertSame(['sameCode' => 5, 'unused' => 2], $counts->pendingProposed);
    }
}
