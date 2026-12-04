<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Records;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\Records\RecordCounts;
use Shipard\Module\Imports\Core\Areas\Records\RecordResult;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;

/**
 * Výsledek záznamu a počty výsledků oblasti záznamů (#185 D117, D119).
 */
class RecordResultTest extends TestCase
{
    public function testFindingStatesKeepTheAreaOpen(): void
    {
        $findings = array_filter(RecordState::cases(), static fn (RecordState $state): bool => $state->isFinding());

        $this->assertSame(
            [RecordState::Failed, RecordState::Blocked, RecordState::Unresolved, RecordState::Changed, RecordState::Gone],
            array_values($findings),
        );
        $this->assertSame(['failed', 'blocked', 'unresolved', 'changed', 'gone'], RecordState::findingValues());
        // Vyřízený záznam nález není; připravený ještě převedený není.
        $this->assertTrue(RecordState::Converted->isSettled());
        $this->assertTrue(RecordState::Skipped->isSettled());
        $this->assertFalse(RecordState::Ready->isSettled());
        $this->assertFalse(RecordState::Ready->isFinding());
        foreach (RecordState::cases() as $state) {
            $this->assertFalse($state->isFinding() && $state->isSettled(), $state->value);
        }
        $this->assertSame(
            [RecordState::Converted, RecordState::Changed, RecordState::Gone],
            array_values(array_filter(RecordState::cases(), static fn (RecordState $state): bool => $state->hasTarget())),
        );
    }

    public function testResultKeepsOnlyWellFormedFindingsAndNotes(): void
    {
        $findings = [];
        for ($i = 0; $i < 25; $i++) {
            $findings[] = ['code' => 'vat_code_missing', 'path' => "rows.{$i}.vat.code", 'message' => 'Chybí kód DPH', 'severity' => 'error'];
        }
        $result = new RecordResult(
            'D-1',
            'invoicesOut',
            'FV-0001',
            '2026-03-01',
            RecordState::Failed,
            findings: [['message' => 'bez kódu'], 'text', ...$findings],
            notes: [RecordResult::entry('numberOutsidePattern', 'Číslo neodpovídá vzorci řady')],
        );

        // Nejvýš 20 položek; z těch se berou jen ty s kódem a jen tři klíče.
        $this->assertCount(RecordResult::ENTRIES_MAX - 2, $result->findings);
        $this->assertSame(['code' => 'vat_code_missing', 'path' => 'rows.0.vat.code', 'message' => 'Chybí kód DPH'], $result->findings[0]);
        $this->assertSame([['code' => 'numberOutsidePattern', 'path' => '', 'message' => 'Číslo neodpovídá vzorci řady']], $result->notes);

        $converted = $result->withState(RecordState::Converted, 42);
        $this->assertSame(42, $converted->targetId);
        $this->assertSame($result->findings, $converted->findings);
        $this->assertSame('D-1', $converted->key);
    }

    public function testResultRefusesAKeyThatCannotBecomeLineage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordResult(str_repeat('k', RecordResult::KEY_MAX_LENGTH + 1), 'g', 'label', null, RecordState::Ready);
    }

    public function testTargetBelongsOnlyToStatesWithARecordInTheDataSource(): void
    {
        foreach ([[RecordState::Ready, 5], [RecordState::Failed, 5], [RecordState::Converted, null], [RecordState::Gone, null]] as [$state, $target]) {
            try {
                new RecordResult('D-1', 'g', 'label', null, $state, $target);
                $this->fail("{$state->value} s cílem " . var_export($target, true) . ' prošlo');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($state->value, $e->getMessage());
            }
        }
    }

    public function testCountsTellSettledRecordsFromFindings(): void
    {
        $counts = new RecordCounts([
            ['state' => RecordState::Converted, 'group' => 'invoicesOut', 'count' => 20, 'withFindings' => 2],
            ['state' => RecordState::Skipped, 'group' => 'invoicesOut', 'count' => 3, 'withFindings' => 0],
            ['state' => RecordState::Failed, 'group' => 'invoicesOut', 'count' => 1, 'withFindings' => 1],
            ['state' => RecordState::Ready, 'group' => 'invoicesIn', 'count' => 7, 'withFindings' => 0],
            ['state' => RecordState::Gone, 'group' => '', 'count' => 1, 'withFindings' => 0],
        ]);

        $this->assertSame(32, $counts->total());
        $this->assertSame(24, $counts->total('invoicesOut'));
        $this->assertSame(20, $counts->of(RecordState::Converted));
        // Převedený doklad s chybou účtování je nález, ne vyřízený záznam.
        $this->assertSame(18, $counts->convertedClean());
        $this->assertSame(21, $counts->settled());
        $this->assertSame(4, $counts->findings());
        $this->assertSame(3, $counts->findings('invoicesOut'));
        $this->assertSame(0, $counts->findings('invoicesIn'));
        $this->assertSame(['invoicesOut', 'invoicesIn', ''], $counts->groups());

        $empty = new RecordCounts();
        $this->assertSame(0, $empty->total());
        $this->assertSame(0, $empty->findings());
        $this->assertSame([], $empty->groups());
    }
}
