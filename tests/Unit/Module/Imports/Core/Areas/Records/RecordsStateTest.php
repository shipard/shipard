<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Records;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaConvertRules;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\PlanStep;
use Shipard\Module\Imports\Core\Areas\Records\RecordCounts;
use Shipard\Module\Imports\Core\Areas\Records\RecordResult;
use Shipard\Module\Imports\Core\Areas\Records\RecordRunResult;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Areas\Records\RecordTally;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\StepStatus;
use Shipard\Module\Imports\Core\Connector\RecordGroup;

/**
 * Stav oblasti záznamů, kdy ji jde převést a počítadlo běhu (#185 D117,
 * D119, task import-records U5, U8).
 */
class RecordsStateTest extends TestCase
{
    private static function area(): PlanArea
    {
        $area = ConversionPlan::fromConfig(null)->area('documents');
        self::assertNotNull($area);
        return $area;
    }

    /** @param list<array{0: RecordState, 1: string, 2: int, 3?: int}> $rows */
    private static function read(array $rows = [], bool $outdated = false, ?string $problem = null): RecordsRead
    {
        return new RecordsRead(
            groups: [
                new RecordGroup('FV', 'Faktury vydané', 3),
                new RecordGroup('FP', 'Faktury přijaté', 2),
                new RecordGroup('POK', 'Pokladna', 4, convertible: false, reason: 'Pokladní doklady se zatím nepřevádějí.'),
            ],
            counts: new RecordCounts(array_map(
                static fn (array $row): array => ['state' => $row[0], 'group' => $row[1], 'count' => $row[2], 'withFindings' => $row[3] ?? 0],
                $rows,
            )),
            outdated: $outdated,
            problem: $problem,
        );
    }

    private static function areaStatus(
        ?RecordsRead $records,
        AreaMode $mode = AreaMode::Source,
        bool $locked = false,
        bool $hasSource = true,
        bool $stale = false,
    ): AreaStatus {
        return new AreaStatus(
            self::area(),
            null,
            $mode,
            $locked,
            null,
            $hasSource,
            $stale,
            null,
            AreaState::ofRecords($mode, $locked, $hasSource, $stale, $records),
            records: $records,
        );
    }

    private static function step(StepState $state = StepState::Ready): StepStatus
    {
        return new StepStatus(new PlanStep('documents', 'Documents', 70, ['docsPrep', 'items'], [self::area()]), $state, []);
    }

    public function testAreaIsSettledWhenEveryConvertibleRecordIsConvertedOrSkipped(): void
    {
        // Bez výsledků: pět záznamů čeká, pokladna se nepočítá.
        $read = self::read();
        $this->assertSame([5, 4, 5, 0, false], [$read->convertible(), $read->notConvertible(), $read->toConvert(), $read->findings(), $read->isSettled()]);

        // Nález Převést nevyřeší — mezi čekající se nepočítá.
        $read = self::read([[RecordState::Converted, 'FV', 2], [RecordState::Failed, 'FV', 1], [RecordState::Skipped, 'FP', 1]]);
        $this->assertSame([1, 1, false], [$read->toConvert(), $read->findings(), $read->isSettled()]);

        // Převedený s chybou účtování je nález, ne vyřízený záznam.
        $read = self::read([[RecordState::Converted, 'FV', 3, 1], [RecordState::Converted, 'FP', 2]]);
        $this->assertSame([0, 1, false], [$read->toConvert(), $read->findings(), $read->isSettled()]);

        $settled = [[RecordState::Converted, 'FV', 3], [RecordState::Converted, 'FP', 1], [RecordState::Skipped, 'FP', 1]];
        $this->assertTrue(self::read($settled)->isSettled());
        // Výsledky z běhu s filtrem nebo z doby před novým snímkem vyrovnané nejsou.
        $this->assertFalse(self::read($settled, outdated: true)->isSettled());
        $this->assertFalse(self::read($settled, problem: RecordsRead::UNAVAILABLE)->isSettled());

        // Zdroj bez převoditelných záznamů nemá co převádět.
        $empty = new RecordsRead(groups: [new RecordGroup('POK', 'Pokladna', 4, convertible: false, reason: 'r')], outdated: true);
        $this->assertTrue($empty->isSettled());
    }

    public function testStateOfARecordsArea(): void
    {
        $settled = self::read([[RecordState::Converted, 'FV', 3], [RecordState::Converted, 'FP', 2]]);
        $open = self::read([[RecordState::Converted, 'FV', 3]]);

        // Jiný způsob než „ze zdroje“ a „nepřevádí se“ oblast záznamů nemá.
        foreach ([AreaMode::Undecided, AreaMode::Manual, AreaMode::Standard] as $mode) {
            $this->assertSame(AreaState::Undecided, AreaState::ofRecords($mode, false, true, false, $settled), $mode->value);
        }
        // Oblast, která se nepřevádí, je hotová i bez zámku a bez konektoru (#225 D2)…
        foreach ([true, false] as $locked) {
            $this->assertSame(AreaState::Done, AreaState::ofRecords(AreaMode::Skip, $locked, false, true, null));
            // …s převedenými záznamy má data z jiného způsobu (D89).
            $this->assertSame(AreaState::Mismatch, AreaState::ofRecords(AreaMode::Skip, $locked, true, false, null, 4));
        }
        $this->assertSame(AreaState::Stale, AreaState::ofRecords(AreaMode::Source, false, false, false, $settled));
        $this->assertSame(AreaState::Stale, AreaState::ofRecords(AreaMode::Source, false, true, true, $settled));
        $this->assertSame(AreaState::Stale, AreaState::ofRecords(AreaMode::Source, true, true, false, null));

        $this->assertSame(AreaState::ToConvert, AreaState::ofRecords(AreaMode::Source, false, true, false, $open));
        $this->assertSame(AreaState::Ready, AreaState::ofRecords(AreaMode::Source, false, true, false, $settled));
        // Hotovo zamyká rozhodnutí, ne převod (D72).
        $this->assertSame(AreaState::LockedToConvert, AreaState::ofRecords(AreaMode::Source, true, true, false, $open));
        $this->assertSame(AreaState::Done, AreaState::ofRecords(AreaMode::Source, true, true, false, $settled));

        // Co oblast hlásí plánu: kolik záznamů čeká a kolik má nález.
        $status = self::areaStatus(self::read([[RecordState::Converted, 'FV', 2], [RecordState::Unresolved, 'FP', 1]]));
        $this->assertSame([2, 1, true], [$status->operations(), $status->findings(), $status->hasSource()]);
        $this->assertFalse(self::areaStatus(null, hasSource: false)->hasSource());
    }

    public function testRecordsAreConvertedOnlyFromACurrentSourceInAnOpenStep(): void
    {
        $read = self::read();
        $this->assertNull(AreaConvertRules::violation(self::areaStatus($read), self::step()));
        // Zamčená oblast jde postavit znovu (D72).
        $this->assertNull(AreaConvertRules::violation(self::areaStatus($read, locked: true), self::step(StepState::Done)));

        $this->assertSame(AreaRuleException::NOT_SOURCE, AreaConvertRules::violation(self::areaStatus($read, AreaMode::Undecided), self::step()));
        $this->assertSame(AreaRuleException::STEP_LOCKED, AreaConvertRules::violation(self::areaStatus($read), self::step(StepState::Locked)));
        $this->assertSame(
            AreaRuleException::RECORDS_NOT_SUPPORTED,
            AreaConvertRules::violation(self::areaStatus(null, hasSource: false), self::step()),
        );
        $this->assertSame(
            AreaRuleException::RECORDS_UNAVAILABLE,
            AreaConvertRules::violation(self::areaStatus(RecordsRead::failed(RecordsRead::UNAVAILABLE, 'No active snapshot.'), stale: true), self::step()),
        );
        // Mapy odkazovaných oblastí nejsou aktuální — nejdřív Obnovit mapy.
        $this->assertSame(AreaRuleException::STALE, AreaConvertRules::violation(self::areaStatus(null, stale: true), self::step()));
    }

    public function testTallyCountsEveryRecordOfTheRun(): void
    {
        $tally = new RecordTally();
        $tally->add(new RecordResult('R1', 'FV', 'FV-1', '2023-03-01', RecordState::Converted, 11, 'f1'), created: true);
        $tally->add(new RecordResult('R2', 'FV', 'FV-2', '2023-03-02', RecordState::Converted, 12, 'f2', [RecordResult::entry('accountingError', 'Účet 999 neexistuje')]));
        $tally->add(new RecordResult('R3', 'FP', 'FP-1', null, RecordState::Skipped));
        $tally->add(new RecordResult('R4', 'FP', 'FP-2', null, RecordState::Blocked, findings: [RecordResult::entry('blocked', 'Storno')]));
        $tally->add(new RecordResult('R5', 'FP', 'FP-3', null, RecordState::Unresolved));
        // Výsledek, který běh nemění, a zmizelý záznam, který zdroj nedodal.
        $tally->count(RecordState::Converted, 'FV');
        $tally->count(RecordState::Gone, 'FV', true);
        // Co konektor dodal a záznamem není.
        $tally->lost();

        $result = $tally->result(self::area(), false, 7, 1.234);
        $this->assertSame([7, 7, 1, 5], [$result->processed, $result->total, $result->created, $result->withFindings]);
        $this->assertSame([3, 2, 1, 1, 1, 0], [
            $result->of(RecordState::Converted),
            $result->of(RecordState::Converted, 'FV') - 1,
            $result->of(RecordState::Skipped, 'FP'),
            $result->of(RecordState::Blocked),
            $result->of(RecordState::Gone),
            $result->of(RecordState::Failed),
        ]);
        $this->assertFalse($result->isClean());
        $this->assertSame(
            [['R2', 'converted', 'accountingError'], ['R4', 'blocked', 'blocked'], ['R5', 'unresolved', 'unresolved']],
            array_map(static fn (array $example): array => [$example['key'], $example['state'], $example['code']], $result->examples),
        );
        $array = $result->toArray();
        $this->assertSame(['documents', false, null, 7, 7, 1, 5], [
            $array['area'], $array['check'], $array['refused'], $array['processed'], $array['total'], $array['created'], $array['withFindings'],
        ]);
        $this->assertSame(['blocked' => 1, 'converted' => 3, 'gone' => 1, 'skipped' => 1, 'unresolved' => 1], $array['states']);

        // Nejvýš pět nálezů slovy.
        $many = new RecordTally();
        for ($i = 0; $i < 9; $i++) {
            $many->add(new RecordResult("F{$i}", 'FV', "FV-{$i}", null, RecordState::Failed, findings: [RecordResult::entry('validation_failed', 'x')]));
        }
        $this->assertCount(RecordRunResult::EXAMPLES_MAX, $many->result(self::area(), true, null, 0.0)->examples);

        $clean = new RecordTally();
        $clean->add(new RecordResult('R1', 'FV', 'FV-1', null, RecordState::Converted, 11, 'f1'));
        $this->assertTrue($clean->result(self::area(), false, 1, 0.0)->isClean());
        $refused = RecordRunResult::refused(self::area(), AreaRuleException::STEP_LOCKED, true);
        $this->assertSame([false, AreaRuleException::STEP_LOCKED, true], [$refused->isClean(), $refused->refused, $refused->check]);
    }

    public function testSummaryIsTheSentenceOfTheJob(): void
    {
        // Věta do souhrnu úlohy a výpisu konzole (U7); nález = varování.
        $clean = new RecordRunResult(self::area(), false, processed: 216, total: 216, counts: [
            'converted' => ['FV' => 150, 'FP' => 60],
            'skipped' => ['FV' => 6],
        ], created: 210, seconds: 12.34);
        $this->assertSame('Converted 216 records of 216 — converted 210, skipped 6; created 210 (12.3 s).', $clean->summary());

        $findings = new RecordRunResult(self::area(), false, processed: 7, total: 7, counts: [
            'blocked' => ['FV' => 1],
            'converted' => ['FV' => 3, 'FP' => 1],
            'failed' => ['FP' => 2],
        ], created: 4, withFindings: 3, seconds: 0.14);
        $this->assertSame(
            'Warning: Converted 7 records of 7 — blocked 1, converted 4, failed 2; created 4; 3 with findings (0.1 s).',
            $findings->summary(),
        );

        // Kontrola nic nezakládá; běh s filtrem nezná celek.
        $check = new RecordRunResult(self::area(), true, processed: 1, total: null, counts: ['toConvert' => ['FV' => 1]], seconds: 0.04);
        $this->assertSame('Checked 1 record (filtered run) — toConvert 1 (0.0 s).', $check->summary());
        $this->assertSame('Checked 0 records of 0 (0.0 s).', (new RecordRunResult(self::area(), true, total: 0))->summary());

        $this->assertSame(
            'Warning: the records of the area documents were not converted: ' . AreaRuleException::STEP_LOCKED . '.',
            RecordRunResult::refused(self::area(), AreaRuleException::STEP_LOCKED, false)->summary(),
        );
        $this->assertStringContainsString('were not checked', RecordRunResult::refused(self::area(), AreaRuleException::STEP_LOCKED, true)->summary());
    }

    public function testDigestTellsWhetherAResultWouldChangeItsRow(): void
    {
        $result = static fn (RecordState $state = RecordState::Converted, ?string $fingerprint = 'f1', array $findings = [], string $label = 'FV-1'): RecordResult
            => new RecordResult('R1', 'FV', $label, '2023-03-01', $state, $state->hasTarget() ? 11 : null, $fingerprint, $findings);

        $digest = RecordStore::digest($result());
        $this->assertSame($digest, RecordStore::digest($result()));
        $this->assertSame(40, strlen($digest));
        foreach ([
            'state' => $result(RecordState::Changed),
            'fingerprint' => $result(fingerprint: 'f2'),
            'findings' => $result(findings: [RecordResult::entry('accountingError', 'x')]),
            'label' => $result(label: 'FV-2'),
        ] as $what => $other) {
            $this->assertNotSame($digest, RecordStore::digest($other), $what);
        }
    }
}
