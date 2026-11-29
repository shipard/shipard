<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleChange;
use Shipard\Core\Module\ModuleChangeLog;
use Shipard\Tests\Fixtures\Core\Module\InMemoryModuleChangesDb;

/**
 * Evidence změn modulů (#178 D6, D11, U1, U3): založení, převzetí řádku
 * z aplikace, uzavření, odvozené stavy *Přerušeno* / *Nedokončeno*
 * a uzavření nedokončených změn úspěšným upgradem.
 */
class ModuleChangeLogTest extends TestCase
{
    private InMemoryModuleChangesDb $db;
    private \DateTimeImmutable $now;
    private ModuleChangeLog $log;

    protected function setUp(): void
    {
        $this->db = InMemoryModuleChangesDb::create();
        $this->now = new \DateTimeImmutable('2026-11-29 10:00:00');
        $this->log = new ModuleChangeLog($this->db, fn (): \DateTimeImmutable => $this->now);
        ModuleChangeLog::holdActive(null);
    }

    protected function tearDown(): void
    {
        ModuleChangeLog::holdActive(null);
    }

    private function later(int $seconds): void
    {
        $this->now = $this->now->modify("+{$seconds} seconds");
    }

    public function testAvailabilityFollowsTheTable(): void
    {
        $this->assertTrue($this->log->available());
        $this->db->tableExists = false;
        $this->assertFalse($this->log->available());
    }

    public function testStartFromConsoleRecordsTheSystemUser(): void
    {
        $change = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI, user: 7, osUser: 'jana');

        $this->assertSame(1, $change->id);
        $this->assertSame('facility.rooms', $change->module);
        $this->assertSame(ModuleChange::ACTION_ENABLE, $change->action);
        $this->assertSame(ModuleChange::SOURCE_CLI, $change->source);
        $this->assertSame(ModuleChange::STATE_RUNNING, $change->state);
        $this->assertSame('jana', $change->osUser);
        $this->assertNull($change->user, 'uživatel aplikace patří jen změně z aplikace');
        $this->assertFalse($change->configWritten);
        $this->assertFalse($change->forced);
        $this->assertSame([], $change->findings);
        $this->assertEquals($this->now, $change->created);
        $this->assertNull($change->finished);
    }

    public function testStartFromApplicationRecordsTheUserAndFindings(): void
    {
        $findings = [['severity' => 'warning', 'message' => 'Platná registrace', 'module' => 'economy.sales']];
        $change = $this->log->start('economy.sales', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_APP, user: 7, osUser: 'www-data', findings: $findings);

        $this->assertSame(7, $change->user);
        $this->assertNull($change->osUser);
        $this->assertSame($findings, $change->findings);
        $this->assertIsString($this->db->row($change->id)['findings'], 'nálezy se ukládají jako JSON');
    }

    public function testStartRejectsUnknownActionAndSource(): void
    {
        try {
            $this->log->start('facility.rooms', 'toggle', ModuleChange::SOURCE_CLI);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('toggle', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, 'cron');
    }

    public function testCloseStoresStateMessageAndOutputTail(): void
    {
        $change = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI);
        $this->log->markConfigWritten($change->id);
        $this->later(12);
        $this->log->close($change->id, ModuleChange::STATE_INCOMPLETE, 'ds-upgrade failed', str_repeat('x', 6000) . "příliš žluťoučký\n");

        $closed = $this->log->get($change->id);
        $this->assertSame(ModuleChange::STATE_INCOMPLETE, $closed->state);
        $this->assertTrue($closed->configWritten);
        $this->assertSame('ds-upgrade failed', $closed->message);
        $this->assertEquals($this->now, $closed->finished);
        $this->assertLessThanOrEqual(ModuleChangeLog::OUTPUT_TAIL_BYTES, strlen((string) $closed->outputTail));
        $this->assertStringEndsWith('příliš žluťoučký', (string) $closed->outputTail);

        $this->expectException(\InvalidArgumentException::class);
        $this->log->close($change->id, ModuleChange::STATE_RUNNING);
    }

    public function testTailNeverCutsACharacter(): void
    {
        $tail = ModuleChangeLog::tail(str_repeat('ž', ModuleChangeLog::OUTPUT_TAIL_BYTES));
        $this->assertTrue(mb_check_encoding($tail, 'UTF-8'));
        $this->assertLessThanOrEqual(ModuleChangeLog::OUTPUT_TAIL_BYTES, strlen($tail));
        $this->assertSame('krátký', ModuleChangeLog::tail("krátký\n\n"));
    }

    public function testTakeOverAcceptsOnlyTheMatchingRunningChange(): void
    {
        $change = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 3);

        $this->assertSame($change->id, $this->log->takeOver($change->id, 'facility.rooms', ModuleChange::ACTION_ENABLE)->id);

        foreach ([
            [99, 'facility.rooms', ModuleChange::ACTION_ENABLE, 'does not exist'],
            [$change->id, 'facility.core', ModuleChange::ACTION_ENABLE, "belongs to 'enable facility.rooms'"],
            [$change->id, 'facility.rooms', ModuleChange::ACTION_DISABLE, "belongs to 'enable facility.rooms'"],
        ] as [$id, $module, $action, $expected]) {
            try {
                $this->log->takeOver($id, $module, $action);
                $this->fail("expected RuntimeException for {$id} {$module} {$action}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }

        $this->log->close($change->id, ModuleChange::STATE_DONE);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not running');
        $this->log->takeOver($change->id, 'facility.rooms', ModuleChange::ACTION_ENABLE);
    }

    public function testRunningChangeIsInterruptedOnlyWithoutLockAndAfterTheGracePeriod(): void
    {
        $change = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 3);

        // Čerstvá změna: proces ještě nemusel nastartovat.
        $this->assertSame(ModuleChange::STATE_RUNNING, $change->effectiveState(false, $this->now));
        $this->assertSame($change->id, $this->log->running(false)?->id);

        $this->later(ModuleChange::START_GRACE_SECONDS);
        $this->assertSame(ModuleChange::STATE_RUNNING, $change->effectiveState(false, $this->now));

        $this->later(1);
        // Zámek někdo drží = změna běží, ať je jakkoli stará.
        $this->assertSame(ModuleChange::STATE_RUNNING, $change->effectiveState(true, $this->now));
        $this->assertSame($change->id, $this->log->running(true)?->id);
        // Bez zámku je přerušená; před zápisem main.json se nic nestalo.
        $this->assertSame(ModuleChange::STATE_FAILED, $change->effectiveState(false, $this->now));
        $this->assertTrue($change->isInterrupted(false, $this->now));
        $this->assertFalse($change->isOpenIncomplete(false, $this->now));
        $this->assertNull($this->log->running(false));
    }

    public function testInterruptedChangeAfterConfigWriteIsIncomplete(): void
    {
        $change = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI);
        $this->log->markConfigWritten($change->id);
        $this->later(120);

        $change = $this->log->get($change->id);
        $this->assertSame(ModuleChange::STATE_RUNNING, $change->state, 'odvozený stav se neukládá');
        $this->assertSame(ModuleChange::STATE_INCOMPLETE, $change->effectiveState(false, $this->now));
        $this->assertTrue($change->isOpenIncomplete(false, $this->now));
        $this->assertFalse($change->isOpenIncomplete(true, $this->now));
    }

    public function testClosedChangeKeepsItsStoredState(): void
    {
        $change = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI);
        $this->log->close($change->id, ModuleChange::STATE_DONE);
        $this->later(3600);

        $done = $this->log->get($change->id);
        $this->assertSame(ModuleChange::STATE_DONE, $done->effectiveState(false, $this->now));
        $this->assertFalse($done->isInterrupted(false, $this->now));
    }

    public function testRecentAndLastOf(): void
    {
        $first = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI);
        $this->log->close($first->id, ModuleChange::STATE_DONE);
        $second = $this->log->start('economy.sales', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI);
        $this->log->close($second->id, ModuleChange::STATE_DONE);
        $third = $this->log->start('facility.rooms', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_CLI);

        $this->assertSame([3, 2, 1], array_map(static fn (ModuleChange $c): int => $c->id, $this->log->recent()));
        $this->assertSame([3, 2], array_map(static fn (ModuleChange $c): int => $c->id, $this->log->recent(2)));
        $this->assertSame($third->id, $this->log->lastOf('facility.rooms')?->id);
        $this->assertSame($first->id, $this->log->lastOf('facility.rooms', $third->id)?->id);
        $this->assertNull($this->log->lastOf('nope.nothing'));
    }

    public function testSuccessfulUpgradeClosesIncompleteChanges(): void
    {
        $incomplete = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI);
        $this->log->markConfigWritten($incomplete->id);
        $this->log->close($incomplete->id, ModuleChange::STATE_INCOMPLETE, 'ds-upgrade failed', 'boom');

        // Přerušená po zápisu main.json — pořád `running`.
        $interrupted = $this->log->start('economy.sales', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_APP, user: 3);
        $this->log->markConfigWritten($interrupted->id);

        // Čerstvý řádek z aplikace, proces ho ještě nepřevzal.
        $waiting = $this->log->start('facility.core', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 3);

        $failed = $this->log->start('facility.meters', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI);
        $this->log->close($failed->id, ModuleChange::STATE_FAILED, 'refused');

        $this->later(300);
        $this->assertSame(2, $this->log->closeIncomplete());

        $closed = $this->log->get($incomplete->id);
        $this->assertSame(ModuleChange::STATE_INCOMPLETE, $closed->state);
        $this->assertEquals($this->now, $closed->completedLater);
        $this->assertFalse($closed->isOpenIncomplete(false, $this->now), 'stránka už starou chybu neukazuje');

        $closedInterrupted = $this->log->get($interrupted->id);
        $this->assertSame(ModuleChange::STATE_INCOMPLETE, $closedInterrupted->state);
        $this->assertEquals($this->now, $closedInterrupted->completedLater);
        $this->assertEquals($this->now, $closedInterrupted->finished);

        $this->assertSame(ModuleChange::STATE_RUNNING, $this->log->get($waiting->id)->state);
        $this->assertNull($this->log->get($waiting->id)->completedLater);
        $this->assertNull($this->log->get($failed->id)->completedLater);

        // Druhý běh už nic nenajde.
        $this->assertSame(0, $this->log->closeIncomplete());
    }

    public function testUpgradeInsideAChangeLeavesThatChangeAlone(): void
    {
        // ds-module drží změnu a volá ds-upgrade ve stejném procesu.
        $own = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI);
        $this->log->markConfigWritten($own->id);
        ModuleChangeLog::holdActive($own->id);

        $this->assertSame($own->id, ModuleChangeLog::activeChange());
        $this->assertSame(0, $this->log->closeIncomplete());
        $this->assertSame(ModuleChange::STATE_RUNNING, $this->log->get($own->id)->state);
        $this->assertNull($this->log->get($own->id)->completedLater);

        ModuleChangeLog::holdActive(null);
        $this->assertSame(1, $this->log->closeIncomplete());
    }

    public function testRecordFindings(): void
    {
        $change = $this->log->start('economy.sales', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_CLI);
        $this->log->recordFindings($change->id, [['severity' => 'block', 'message' => 'Open sales', 'count' => 3]], true);

        $updated = $this->log->get($change->id);
        $this->assertTrue($updated->forced);
        $this->assertSame([['severity' => 'block', 'message' => 'Open sales', 'count' => 3]], $updated->findings);
    }
}
