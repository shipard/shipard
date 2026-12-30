<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Overview;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaFocus;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Overview\ConversionState;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Overview\NextStep;

/**
 * Další krok převodu (#185 D40, task U2): první nesplněná podmínka v pořadí
 * snímek → konektor → vymazání tajemství → první rok → obnova map → oblast
 * plánu kroků, na které převod stojí (D67). Před nimi stojí úlohy na pozadí
 * (D61, D72, #196 D146) — běžící úloha, nedokončené Přestavět z rozhodnutí
 * nebo Začít od začátku a selhané nebo přerušené poslední načtení — a zamčený
 * zdroj, který převod ukončil.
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

    /** Oblast, na které převod stojí, v daném stavu. */
    private static function focus(AreaState $state, int $toDecide = 0, int $lockedToConvert = 0, int $takeSetup = 0, int $targetMissing = 0): AreaFocus
    {
        return new AreaFocus('Chart of accounts', 'accounts', 'Accounts', $state, 7, $toDecide, $lockedToConvert, $takeSetup, targetMissing: $targetMissing);
    }

    /** @return iterable<string, array{array<string, mixed>, NextStep}> */
    public static function singleConditions(): iterable
    {
        yield 'běží úloha' => [['jobRunning' => true], NextStep::JobRunning];
        yield 'nedokončené Přestavět z rozhodnutí' => [['rebuildFailed' => true], NextStep::RebuildFailed];
        yield 'nedokončené Začít od začátku' => [['startOverFailed' => true], NextStep::StartOverFailed];
        yield 'poslední načtení selhalo' => [['fetchFailed' => true], NextStep::FetchFailed];
        yield 'bez snímku' => [['hasSnapshot' => false], NextStep::LoadSnapshot];
        yield 'bez konektoru' => [['hasConnector' => false], NextStep::EnableConnector];
        yield 'snímek bez vymazání tajemství' => [['redacted' => false], NextStep::ReloadSnapshot];
        yield 'bez prvního roku' => [['yearChosen' => false], NextStep::Setup];
        yield 'neobnovené mapy' => [['mapsCurrent' => false], NextStep::RefreshMaps];
        yield 'zamčený zdroj' => [['sourceLocked' => true], NextStep::SourceLocked];
        yield 'oblast bez způsobu' => [['focus' => self::focus(AreaState::Undecided)], NextStep::ChooseMode];
        // Návrh způsobu od zdroje (D82) radu nemění — jen ji doplní o to, co zdroj navrhuje.
        yield 'oblast bez způsobu s návrhem zdroje' => [
            ['focus' => new AreaFocus('Codebooks', 'costCenters', 'Cost centers', AreaState::Undecided, 7, proposedMode: AreaMode::Skip, proposedReason: 'No documents.')],
            NextStep::ChooseMode,
        ];
        // Úvodní nastavení, které zdroj umí dodat (D73): převzít ho jednou akcí.
        yield 'nerozhodnuté úvodní nastavení ze zdroje' => [['focus' => self::focus(AreaState::Undecided, takeSetup: 2)], NextStep::TakeSetup];
        // Rozhodnutá oblast má přednost — rada se týká oblasti, na které převod stojí.
        yield 'oblast k převedení vedle nerozhodnutých' => [['focus' => self::focus(AreaState::ToConvert, takeSetup: 1)], NextStep::ConvertArea];
        yield 'oblast s neaktuální mapou' => [['focus' => self::focus(AreaState::Stale)], NextStep::RefreshMaps];
        // Data z jiného způsobu (D89): změnu způsobu promítne do dat jen Přestavět z rozhodnutí.
        yield 'oblast s daty z jiného způsobu' => [['focus' => self::focus(AreaState::Mismatch, 3)], NextStep::RebuildForMode];
        yield 'oblast s položkami k rozhodnutí' => [['focus' => self::focus(AreaState::ToDecide, 3)], NextStep::DecideArea];
        yield 'oblast k převedení' => [['focus' => self::focus(AreaState::ToConvert)], NextStep::ConvertArea];
        // Hotová oblast, kterou je třeba znovu převést (D72): jedna = Převést u ní, víc = Převést vše.
        yield 'jedna hotová oblast k převedení' => [['focus' => self::focus(AreaState::LockedToConvert, 0, 1)], NextStep::ConvertArea];
        yield 'víc hotových oblastí k převedení' => [['focus' => self::focus(AreaState::LockedToConvert, 0, 3)], NextStep::ConvertAll];
        // Nezamčená oblast k převedení radí Převést u ní, i když jinde čekají hotové oblasti.
        yield 'oblast k převedení vedle hotových k převedení' => [['focus' => self::focus(AreaState::ToConvert, 0, 2)], NextStep::ConvertArea];
        yield 'připravená oblast' => [['focus' => self::focus(AreaState::Ready)], NextStep::LockArea];
        // Položky bez cíle (#195 D152): rozhodnout znovu, u hotové oblasti nejdřív odemknout; Převést vše má přednost.
        yield 'oblast s položkami bez cíle' => [['focus' => self::focus(AreaState::ToDecide, 3, targetMissing: 3)], NextStep::TargetMissing];
        yield 'hotová oblast s položkami bez cíle' => [['focus' => self::focus(AreaState::LockedToConvert, 0, 1, targetMissing: 3)], NextStep::TargetMissingLocked];
        yield 'víc hotových k převedení vedle položek bez cíle' => [['focus' => self::focus(AreaState::LockedToConvert, 0, 3, targetMissing: 2)], NextStep::ConvertAll];
        // Položky map samy další krok neurčují — říká ho oblast plánu.
        yield 'nezmapované položky bez oblasti' => [['unmapped' => 2], NextStep::Done];
        yield 'plán je hotový' => [[], NextStep::Done];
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
        $later = ['hasConnector' => false, 'redacted' => false, 'yearChosen' => false, 'mapsCurrent' => false, 'focus' => self::focus(AreaState::ToDecide, 5)];
        $order = [
            'hasSnapshot' => NextStep::LoadSnapshot,
            'hasConnector' => NextStep::EnableConnector,
            'redacted' => NextStep::ReloadSnapshot,
            'yearChosen' => NextStep::Setup,
            'mapsCurrent' => NextStep::RefreshMaps,
        ];
        // Před podmínkami převodu stojí čtyři kroky úloh na pozadí a zamčený zdroj.
        $this->assertSame(
            [NextStep::JobRunning, NextStep::RebuildFailed, NextStep::StartOverFailed, NextStep::FetchFailed, NextStep::SourceLocked],
            array_slice(NextStep::cases(), 0, 5),
        );
        $this->assertSame(['info', 'warning', 'warning', 'warning', 'info'], array_map(static fn (NextStep $step): string => $step->tone(), array_slice(NextStep::cases(), 0, 5)));
        $this->assertSame(array_values($order), array_slice(NextStep::cases(), 5, count($order)));

        $state = ['hasSnapshot' => false] + $later;
        foreach ($order as $condition => $expected) {
            $this->assertSame($expected, self::state($state)->nextStep(), $condition);
            $state[$condition] = true;
        }
        $this->assertSame(NextStep::DecideArea, self::state($state)->nextStep());
    }

    public function testConvertAllIsAnOrdinaryStepOfThePlan(): void
    {
        $this->assertSame('info', NextStep::ConvertAll->tone());
        // Podmínky před oblastí platí dál — nejdřív mapy, pak Převést vše.
        $focus = self::focus(AreaState::LockedToConvert, 0, 2);
        $this->assertSame(NextStep::RefreshMaps, self::state(['mapsCurrent' => false, 'focus' => $focus])->nextStep());
        $this->assertSame(NextStep::SourceLocked, self::state(['sourceLocked' => true, 'focus' => $focus])->nextStep());
    }

    public function testLockedSourceEndsTheConversion(): void
    {
        // Zamčený zdroj nic dalšího nechce — ani snímek, ani oblast plánu;
        // jen úlohy na pozadí mají přednost.
        $nothingElse = ['hasSnapshot' => false, 'hasConnector' => false, 'mapsCurrent' => false, 'focus' => self::focus(AreaState::Undecided)];

        $this->assertSame(NextStep::SourceLocked, self::state(['sourceLocked' => true] + $nothingElse)->nextStep());
        $this->assertSame(NextStep::FetchFailed, self::state(['sourceLocked' => true, 'fetchFailed' => true])->nextStep());
        $this->assertSame('info', NextStep::SourceLocked->tone());
    }

    public function testFocusIsAddedToTheStateWithoutChangingTheRest(): void
    {
        $state = self::state(['unmapped' => 2, 'fetchFailed' => true]);
        $focused = $state->withFocus(self::focus(AreaState::ToConvert));

        $this->assertNull($state->focus);
        $this->assertSame(AreaState::ToConvert, $focused->focus?->state);
        $this->assertSame(2, $focused->unmapped);
        // Podmínky před oblastí platí dál.
        $this->assertSame(NextStep::FetchFailed, $focused->nextStep());
        $this->assertNull($focused->withFocus(null)->focus);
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

        $this->assertSame(NextStep::RebuildFailed, self::state(['rebuildFailed' => true] + $nothingElse)->nextStep());
        $this->assertSame(NextStep::RebuildFailed, self::state(['rebuildFailed' => true, 'fetchFailed' => true])->nextStep());
        // Nová přestavba už běží: čeká se na ni.
        $this->assertSame(NextStep::JobRunning, self::state(['jobRunning' => true, 'rebuildFailed' => true])->nextStep());
        $this->assertSame('warning', NextStep::RebuildFailed->tone());

        // Nedokončené Začít od začátku (#196 D146) je totéž — stav nese jen to z obou, které běželo naposled.
        $this->assertSame(NextStep::StartOverFailed, self::state(['startOverFailed' => true] + $nothingElse)->nextStep());
        $this->assertSame(NextStep::StartOverFailed, self::state(['startOverFailed' => true, 'fetchFailed' => true])->nextStep());
        $this->assertSame(NextStep::JobRunning, self::state(['jobRunning' => true, 'startOverFailed' => true])->nextStep());
        $this->assertSame('warning', NextStep::StartOverFailed->tone());
    }

    public function testBlockingStepsWarnAndTheLastOneIsASuccess(): void
    {
        $this->assertSame(
            [
                'info', 'warning', 'warning', 'warning', 'info', 'warning', 'warning', 'warning', 'info', 'info', 'info', 'info', 'warning',
                // Schválit návrhy a položky bez návrhu (#225 D11).
                'info', 'info',
                'info',
                // Položky bez cíle (#195 D152): Převést je nevyřeší.
                'warning', 'warning',
                // Konflikty položek mapy (#225 D12): Převést je nevyřeší.
                'warning', 'warning',
                // Nálezy, které nejdou převést (#225 D19): Převést je nevyřeší.
                'warning', 'warning',
                'info', 'info', 'info',
                // Oblast záznamů: kontrola a převod informují, nálezy, které Převést nevyřeší, varují.
                'info', 'info', 'warning',
                'success',
            ],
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
