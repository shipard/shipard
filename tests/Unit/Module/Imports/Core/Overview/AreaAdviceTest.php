<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Overview;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\AreaFocus;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Overview\ConversionState;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Tests\Unit\Module\Imports\Core\Ui\Page\PageFixture;

/**
 * Rada pro oblast převodu (#185 D97): každý stav oblasti má jednu radu
 * a jednu akci — tutéž pro „Další krok“ i pro kartu kroku.
 */
class AreaAdviceTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../../../../modules/imports/core';

    /** @return iterable<string, array{AreaState, int, ?AreaAdvice}> */
    public static function states(): iterable
    {
        yield 'bez způsobu' => [AreaState::Undecided, 0, AreaAdvice::ChooseMode];
        // Úvodní nastavení, které zdroj umí dodat (D73).
        yield 'bez způsobu, zdroj umí dodat' => [AreaState::Undecided, 2, AreaAdvice::TakeSetup];
        yield 'neaktuální mapa' => [AreaState::Stale, 0, AreaAdvice::RefreshMaps];
        yield 'data z jiného způsobu' => [AreaState::Mismatch, 0, AreaAdvice::Rebuild];
        yield 'k rozhodnutí' => [AreaState::ToDecide, 0, AreaAdvice::Decide];
        // Nálezy, které Převést nezmění (#225 D19).
        yield 'nejde převést' => [AreaState::Findings, 0, AreaAdvice::ShowFindings];
        yield 'k převedení' => [AreaState::ToConvert, 0, AreaAdvice::Convert];
        yield 'hotová k převedení' => [AreaState::LockedToConvert, 0, AreaAdvice::Convert];
        yield 'připravená' => [AreaState::Ready, 0, AreaAdvice::Lock];
        yield 'hotová' => [AreaState::Done, 0, null];
        // Kandidáti úvodního nastavení mění radu jen nerozhodnuté oblasti.
        yield 'k převedení vedle nerozhodnutých' => [AreaState::ToConvert, 3, AreaAdvice::Convert];
        yield 'hotová vedle nerozhodnutých' => [AreaState::Done, 3, null];
    }

    #[DataProvider('states')]
    public function testEachStateHasItsAdvice(AreaState $state, int $takeSetup, ?AreaAdvice $expected): void
    {
        $this->assertSame($expected, AreaAdvice::of($state, $takeSetup));
    }

    /** @return iterable<string, array{RecordsRead, bool, AreaAdvice}> */
    public static function recordAreas(): iterable
    {
        // Pět převoditelných záznamů (FV 3, FP 2).
        yield 'bez výsledků' => [PageFixture::records(), false, AreaAdvice::CheckRecords];
        yield 'po kontrole' => [PageFixture::records([[RecordState::Ready, 'FV', 3], [RecordState::Ready, 'FP', 2]]), false, AreaAdvice::ConvertRecords];
        yield 'část převedená' => [PageFixture::records([[RecordState::Converted, 'FV', 3]]), false, AreaAdvice::ConvertRecords];
        yield 'nálezy vedle záznamů k převodu' => [
            PageFixture::records([[RecordState::Ready, 'FV', 3], [RecordState::Unresolved, 'FP', 1]]),
            false,
            AreaAdvice::ConvertRecords,
        ];
        yield 'zbývají jen nálezy' => [
            PageFixture::records([[RecordState::Converted, 'FV', 3], [RecordState::Converted, 'FP', 1], [RecordState::Failed, 'FP', 1]]),
            false,
            AreaAdvice::ResolveRecords,
        ];
        // Chyba účtování je nález převedeného záznamu.
        yield 'převedeno s chybou účtování' => [
            PageFixture::records([[RecordState::Converted, 'FV', 3, 1], [RecordState::Converted, 'FP', 2]]),
            false,
            AreaAdvice::ResolveRecords,
        ];
        // Vše převedené, ale ne úplným během nad aktivním snímkem.
        yield 'výsledky ze staršího snímku' => [
            PageFixture::records([[RecordState::Converted, 'FV', 3], [RecordState::Converted, 'FP', 2]], outdated: true),
            false,
            AreaAdvice::ConvertRecords,
        ];
        // Hotová oblast po Přestavět z rozhodnutí se staví z rozhodnutí — kontrola se neradí.
        yield 'hotová bez výsledků' => [PageFixture::records(), true, AreaAdvice::ConvertRecords];
    }

    #[DataProvider('recordAreas')]
    public function testRecordsAreaIsAdvisedByItsResults(RecordsRead $records, bool $locked, AreaAdvice $expected): void
    {
        $area = PageFixture::recordsArea($records, $locked);
        $this->assertSame($locked ? AreaState::LockedToConvert : AreaState::ToConvert, $area->state);
        $this->assertSame($expected, AreaAdvice::of($area->state, 0, $area->records));

        // Další krok oblasti, na které převod stojí, je táž rada.
        $state = new ConversionState(hasSnapshot: true, hasConnector: true, redacted: true, yearChosen: true, mapsCurrent: true);
        $focus = new AreaFocus('Documents', 'documents', 'Documents', $area->state, 7, lockedToConvert: $locked ? 1 : 0, records: $records);
        $this->assertSame($expected->nextStep(), $state->withFocus($focus)->nextStep());
    }

    public function testResultsAdviseOnlyAnAreaThatWaitsForConvert(): void
    {
        // Vyrovnaná oblast se zamyká, ostatní stavy radí jako u každé oblasti.
        $settled = PageFixture::records([[RecordState::Converted, 'FV', 3], [RecordState::Converted, 'FP', 1], [RecordState::Skipped, 'FP', 1]]);
        $this->assertSame(AreaState::Ready, PageFixture::recordsArea($settled)->state);
        $this->assertSame(AreaAdvice::Lock, AreaAdvice::of(AreaState::Ready, 0, $settled));
        $this->assertNull(AreaAdvice::of(AreaState::Done, 0, $settled));
        $this->assertSame(AreaAdvice::ChooseMode, AreaAdvice::of(AreaState::Undecided, 0, PageFixture::records()));
        $this->assertSame(AreaAdvice::RefreshMaps, AreaAdvice::of(AreaState::Stale, 0, PageFixture::records()));
    }

    /**
     * Položky bez cíle (#195 D152): oblast k rozhodnutí radí rozhodnout je
     * znovu, hotová oblast nejdřív odemknout; v ostatních stavech počet nic
     * nemění (volající ho dává, až když Převést nemá co dělat).
     */
    public function testEntriesWithoutATargetAreDecidedAgainOrTheAreaIsUnlockedFirst(): void
    {
        $this->assertSame(AreaAdvice::TargetMissing, AreaAdvice::of(AreaState::ToDecide, 0, null, 3));
        $this->assertSame(AreaAdvice::TargetMissingLocked, AreaAdvice::of(AreaState::LockedToConvert, 0, null, 3));
        $this->assertSame(AreaAdvice::Decide, AreaAdvice::of(AreaState::ToDecide, 0, null, 0));
        $this->assertSame(AreaAdvice::Convert, AreaAdvice::of(AreaState::ToConvert, 0, null, 3));
        $this->assertSame(AreaAdvice::Convert, AreaAdvice::of(AreaState::LockedToConvert, 0, null, 0));
        $this->assertSame(AreaAdvice::Lock, AreaAdvice::of(AreaState::Ready, 0, null, 3));
        $this->assertSame(AreaAdvice::TakeSetup, AreaAdvice::of(AreaState::Undecided, 2, null, 3));
        $this->assertNull(AreaAdvice::of(AreaState::Done, 0, null, 3));
        $this->assertSame([NextStep::TargetMissing, NextStep::TargetMissingLocked], [AreaAdvice::TargetMissing->nextStep(), AreaAdvice::TargetMissingLocked->nextStep()]);

        // Další krok: oblast, na které převod stojí; víc hotových oblastí k převedení má dál přednost.
        $state = new ConversionState(hasSnapshot: true, hasConnector: true, redacted: true, yearChosen: true, mapsCurrent: true);
        $focus = static fn (AreaState $areaState, int $lockedToConvert = 0): AreaFocus
            => new AreaFocus('Codebooks', 'costCenters', 'Cost centers', $areaState, 7, lockedToConvert: $lockedToConvert, targetMissing: 3);
        $this->assertSame(NextStep::TargetMissing, $state->withFocus($focus(AreaState::ToDecide))->nextStep());
        $this->assertSame(NextStep::TargetMissingLocked, $state->withFocus($focus(AreaState::LockedToConvert, 1))->nextStep());
        $this->assertSame(NextStep::ConvertAll, $state->withFocus($focus(AreaState::LockedToConvert, 2))->nextStep());
        $this->assertSame(NextStep::ConvertArea, $state->withFocus($focus(AreaState::ToConvert))->nextStep());
    }

    public function testEveryStateIsCovered(): void
    {
        foreach (AreaState::cases() as $state) {
            $advice = AreaAdvice::of($state);
            $this->assertSame($state === AreaState::Done, $advice === null, $state->value);
        }
    }

    public function testAdviceNamesTheActionAndWhereItRuns(): void
    {
        $this->assertSame(
            [
                'takeSetup'   => [AreaAdvice::ACTION_TAKE_SETUP, true],
                'chooseMode'  => [AreaAdvice::ACTION_MODE, false],
                'refreshMaps' => [AreaAdvice::ACTION_REFRESH_MAPS, true],
                'rebuild'     => [AreaAdvice::ACTION_REBUILD, true],
                // Nabízené návrhy schválí akce oblasti; položky bez návrhu se vybírají v položkách mapy (#225 D11).
                'approveProposals' => [AreaAdvice::ACTION_APPROVE_PROPOSED, false],
                'choose'           => [null, false],
                // Rozhoduje se v položkách mapy, ne akcí záznamu.
                'decide'      => [null, false],
                // Položky bez cíle (#195 D152): rozhodnout znovu, u hotové oblasti nejdřív odemknout.
                'targetMissing'       => [null, false],
                'targetMissingLocked' => [AreaAdvice::ACTION_UNLOCK, false],
                // Konflikty (#225 D12): řeší se u položek mapy, u hotové oblasti nejdřív odemknout.
                'resolveConflicts'       => [null, false],
                'resolveConflictsLocked' => [AreaAdvice::ACTION_UNLOCK, false],
                // Nálezy, které nejdou převést (#225 D19): ukáže je plán převodu oblasti, hotovou nejdřív odemknout.
                'showFindings'       => [null, false],
                'showFindingsLocked' => [AreaAdvice::ACTION_UNLOCK, false],
                'convert'     => [AreaAdvice::ACTION_CONVERT, false],
                'lock'        => [AreaAdvice::ACTION_LOCK, false],
                // Oblast záznamů: kontrola a převod jsou akce oblasti, nálezy se řeší jinde.
                'checkRecords'   => [AreaAdvice::ACTION_CHECK_RECORDS, false],
                'convertRecords' => [AreaAdvice::ACTION_CONVERT, false],
                'resolveRecords' => [null, false],
            ],
            array_combine(
                array_map(static fn (AreaAdvice $advice): string => $advice->value, AreaAdvice::cases()),
                array_map(static fn (AreaAdvice $advice): array => [$advice->action(), $advice->onSource()], AreaAdvice::cases()),
            ),
        );
    }

    /**
     * Konflikty položek mapy (#225 D12): oblast ve stavu `conflict` radí
     * vyřešit je u položek; hotová oblast, kterou drží jen konflikty,
     * nejdřív odemknout. Jinde počet konfliktů radu nemění.
     */
    public function testConflictsAreResolvedAtTheEntries(): void
    {
        $this->assertSame(AreaAdvice::ResolveConflicts, AreaAdvice::of(AreaState::Conflict));
        $this->assertSame(AreaAdvice::ResolveConflicts, AreaAdvice::of(AreaState::Conflict, conflicts: 2));
        $this->assertSame(AreaAdvice::ResolveConflictsLocked, AreaAdvice::of(AreaState::LockedToConvert, conflicts: 2));
        $this->assertSame(AreaAdvice::Convert, AreaAdvice::of(AreaState::LockedToConvert));
        $this->assertSame(AreaAdvice::Convert, AreaAdvice::of(AreaState::ToConvert, conflicts: 2));
        $this->assertSame(AreaAdvice::Decide, AreaAdvice::of(AreaState::ToDecide, conflicts: 2));
        // Položky bez cíle se rozhodují dřív.
        $this->assertSame(AreaAdvice::TargetMissingLocked, AreaAdvice::of(AreaState::LockedToConvert, targetMissing: 1, conflicts: 2));

        // Další krok oblasti, na které převod stojí: táž rada, varuje; víc hotových oblastí k převedení ji nepřebije.
        $state = new ConversionState(hasSnapshot: true, hasConnector: true, redacted: true, yearChosen: true, mapsCurrent: true);
        $focus = new AreaFocus('Items', 'items', 'Items', AreaState::Conflict, 7, conflicts: 2);
        $this->assertSame(NextStep::ResolveConflicts, $state->withFocus($focus)->nextStep());
        $locked = new AreaFocus('Items', 'items', 'Items', AreaState::LockedToConvert, 7, lockedToConvert: 0, conflicts: 2);
        $this->assertSame(NextStep::ResolveConflictsLocked, $state->withFocus($locked)->nextStep());
        $this->assertSame('warning', NextStep::ResolveConflicts->tone());
    }

    /**
     * Nálezy, které nejdou převést (#225 D19): oblast ve stavu `findings`
     * radí podívat se proč; hotová oblast bez zápisů nejdřív odemknout —
     * konflikty a položky bez cíle mají přednost. Jinde počet radu nemění.
     */
    public function testFindingsThatCannotBeConvertedAreShown(): void
    {
        $this->assertSame(AreaAdvice::ShowFindings, AreaAdvice::of(AreaState::Findings));
        $this->assertSame(AreaAdvice::ShowFindings, AreaAdvice::of(AreaState::Findings, findings: 3));
        // Stav čte jen plán převodu — počty nabízených položek ho nepřebijí.
        $this->assertSame(AreaAdvice::ShowFindings, AreaAdvice::of(AreaState::Findings, proposals: 5, toChoose: 2));
        $this->assertSame(AreaAdvice::ShowFindingsLocked, AreaAdvice::of(AreaState::LockedToConvert, findings: 3));
        $this->assertSame(AreaAdvice::ResolveConflictsLocked, AreaAdvice::of(AreaState::LockedToConvert, conflicts: 1, findings: 3));
        $this->assertSame(AreaAdvice::TargetMissingLocked, AreaAdvice::of(AreaState::LockedToConvert, targetMissing: 1, findings: 3));
        $this->assertSame(AreaAdvice::Convert, AreaAdvice::of(AreaState::ToConvert, findings: 3));
        $this->assertSame(AreaAdvice::ResolveConflicts, AreaAdvice::of(AreaState::Conflict, findings: 3));
        $this->assertNull(AreaAdvice::ShowFindings->besides(AreaState::Findings));

        $state = new ConversionState(hasSnapshot: true, hasConnector: true, redacted: true, yearChosen: true, mapsCurrent: true);
        $focus = new AreaFocus('Items', 'items', 'Items', AreaState::Findings, 7, findings: 3);
        $this->assertSame(NextStep::ShowFindings, $state->withFocus($focus)->nextStep());
        $locked = new AreaFocus('Items', 'items', 'Items', AreaState::LockedToConvert, 7, lockedToConvert: 0, findings: 3);
        $this->assertSame(NextStep::ShowFindingsLocked, $state->withFocus($locked)->nextStep());
        $this->assertSame('warning', NextStep::ShowFindings->tone());
    }

    /**
     * Pořadí u oblasti s mapou (#225 D11): Schválit návrhy → Rozhodnout
     * (K výběru) → Převést → Hotovo. Vedle rozhodování položek, na které
     * převod nečeká, jde oblast převést nebo označit Hotovo.
     */
    public function testOfferedEntriesComeBeforeConvertAndDone(): void
    {
        foreach ([AreaState::ToDecide, AreaState::ToConvert, AreaState::Ready] as $state) {
            $this->assertSame(AreaAdvice::ApproveProposals, AreaAdvice::of($state, proposals: 5, toChoose: 2), $state->value);
            $this->assertSame(AreaAdvice::Choose, AreaAdvice::of($state, toChoose: 2), $state->value);
        }
        $this->assertSame(AreaAdvice::Decide, AreaAdvice::of(AreaState::ToDecide));
        $this->assertSame(AreaAdvice::Convert, AreaAdvice::of(AreaState::ToConvert));
        $this->assertSame(AreaAdvice::Lock, AreaAdvice::of(AreaState::Ready));

        // Jiné stavy počty nabízených položek nečtou — zamčená oblast, konflikty, nerozhodnutý způsob.
        $this->assertSame(AreaAdvice::Convert, AreaAdvice::of(AreaState::LockedToConvert, proposals: 5));
        $this->assertSame(AreaAdvice::ResolveConflicts, AreaAdvice::of(AreaState::Conflict, proposals: 5));
        $this->assertSame(AreaAdvice::ChooseMode, AreaAdvice::of(AreaState::Undecided, proposals: 5));
        $this->assertSame(AreaAdvice::RefreshMaps, AreaAdvice::of(AreaState::Stale, toChoose: 5));
        $this->assertNull(AreaAdvice::of(AreaState::Done, proposals: 5));
        // Položky bez cíle se rozhodují dřív.
        $this->assertSame(AreaAdvice::TargetMissing, AreaAdvice::of(AreaState::ToDecide, targetMissing: 1, proposals: 5));

        // Vedlejší rada: Převést, nebo Hotovo; kde oblast na rozhodnutí čeká, není.
        foreach ([AreaAdvice::ApproveProposals, AreaAdvice::Choose] as $advice) {
            $this->assertSame(AreaAdvice::Convert, $advice->besides(AreaState::ToConvert));
            $this->assertSame(AreaAdvice::Lock, $advice->besides(AreaState::Ready));
            $this->assertNull($advice->besides(AreaState::ToDecide));
        }
        $this->assertNull(AreaAdvice::Lock->besides(AreaState::Ready));
        $this->assertNull(AreaAdvice::Convert->besides(AreaState::ToConvert));

        // Další krok oblasti, na které převod stojí, je táž rada.
        $state = new ConversionState(hasSnapshot: true, hasConnector: true, redacted: true, yearChosen: true, mapsCurrent: true);
        $focus = static fn (int $proposals, int $toChoose): AreaFocus
            => new AreaFocus('Chart', 'accounts', 'Accounts', AreaState::Ready, 7, proposals: $proposals, toChoose: $toChoose);
        $this->assertSame(NextStep::ApproveProposals, $state->withFocus($focus(5, 2))->nextStep());
        $this->assertSame(NextStep::ChooseEntries, $state->withFocus($focus(0, 2))->nextStep());
        $this->assertSame(NextStep::LockArea, $state->withFocus($focus(0, 0))->nextStep());
    }

    public function testActionsAreDeclaredOnTheTableWhereTheAdviceRuns(): void
    {
        $declared = [];
        foreach (JsoncParser::parseFile(self::MODULE . '/module.jsonc')['recordActions'] as $action) {
            $declared['imports.core.' . $action['id']] = $action['table'];
        }
        foreach (AreaAdvice::cases() as $advice) {
            if ($advice->action() === null) {
                continue;
            }
            $this->assertSame(
                $advice->onSource() ? 'imports_core_sources' : 'imports_core_areas',
                $declared[$advice->action()] ?? null,
                $advice->value,
            );
        }
    }

    public function testNextStepOfTheFocusedAreaIsItsAdvice(): void
    {
        $state = new ConversionState(hasSnapshot: true, hasConnector: true, redacted: true, yearChosen: true, mapsCurrent: true);
        foreach (AreaState::cases() as $areaState) {
            $advice = AreaAdvice::of($areaState);
            if ($advice === null) {
                continue;
            }
            $focus = new AreaFocus('Codebooks', 'costCenters', 'Cost centers', $areaState, 7);
            $this->assertSame($advice->nextStep(), $state->withFocus($focus)->nextStep(), $areaState->value);
        }
        // Rady oblastí pokrývají právě kroky plánu mimo Převést vše a hotový plán.
        $this->assertSame(
            [
                NextStep::TakeSetup, NextStep::ChooseMode, NextStep::RefreshMaps, NextStep::RebuildForMode,
                NextStep::ApproveProposals, NextStep::ChooseEntries, NextStep::DecideArea,
                NextStep::TargetMissing, NextStep::TargetMissingLocked, NextStep::ResolveConflicts, NextStep::ResolveConflictsLocked,
                NextStep::ShowFindings, NextStep::ShowFindingsLocked,
                NextStep::ConvertArea, NextStep::LockArea,
                NextStep::CheckRecords, NextStep::ConvertRecords, NextStep::ResolveRecords,
            ],
            array_map(static fn (AreaAdvice $advice): NextStep => $advice->nextStep(), AreaAdvice::cases()),
        );
    }
}
