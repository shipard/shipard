<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Jobs;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobConflict;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Tests\Fixtures\Module\Imports\Core\InMemoryJobsDb;

/**
 * Evidence úloh převodu (#185 D59, task U1): životní cyklus řádku,
 * převzetí procesem, odvozený stav *Přerušeno*, nejvýš jedna běžící úloha
 * na zdroj a řídký zápis průběhu.
 */
class JobLogTest extends TestCase
{
    private InMemoryJobsDb $db;
    private \DateTimeImmutable $now;
    /** @var array<string, bool> kód zdroje → zámek někdo drží */
    private array $locks = [];
    private int $probes = 0;
    private JobLog $log;

    protected function setUp(): void
    {
        $this->db = InMemoryJobsDb::create([1 => 'testSystem-1', 2 => 'testSystem-2']);
        $this->now = new \DateTimeImmutable('2026-12-01 10:00:00');
        $this->log = new JobLog(
            $this->db,
            function (string $code): bool {
                $this->probes++;
                return $this->locks[$code] ?? false;
            },
            fn (): \DateTimeImmutable => $this->now,
            static fn (callable $work): mixed => $work(),
        );
    }

    private function later(int $seconds): void
    {
        $this->now = $this->now->modify("+{$seconds} seconds");
    }

    private function startApp(int $source = 1, string $mode = Job::MODE_SNAPSHOT): Job
    {
        return $this->log->start(Job::KIND_FETCH, $source, $mode, Job::ORIGIN_APP, user: 7, osUser: 'www-data');
    }

    public function testAvailabilityFollowsTheTable(): void
    {
        $this->assertTrue($this->log->available());
        $this->db->tableExists = false;
        $this->assertFalse($this->log->available());
    }

    public function testStartFromTheApplicationRecordsTheUser(): void
    {
        $job = $this->startApp();

        $this->assertSame(1, $job->id);
        $this->assertSame(Job::KIND_FETCH, $job->kind);
        $this->assertSame(1, $job->sourceId);
        $this->assertSame('testSystem-1', $job->sourceCode);
        $this->assertSame(Job::MODE_SNAPSHOT, $job->mode);
        $this->assertSame(Job::STATE_RUNNING, $job->state);
        $this->assertSame(Job::ORIGIN_APP, $job->origin);
        $this->assertSame(7, $job->user);
        $this->assertNull($job->osUser, 'uživatel systému patří jen úloze z konzole');
        $this->assertEquals($this->now, $job->startedAt);
        $this->assertNull($job->takenAt, 'úlohu z aplikace převezme až proces');
        $this->assertNull($job->finishedAt);
        $this->assertNull($job->phase);
    }

    public function testStartFromTheConsoleIsTakenOverAtOnce(): void
    {
        $job = $this->log->start(Job::KIND_FETCH, 1, Job::MODE_ATTACHMENTS, Job::ORIGIN_CLI, user: 7, osUser: 'jana', taken: true);

        $this->assertSame(Job::ORIGIN_CLI, $job->origin);
        $this->assertSame('jana', $job->osUser);
        $this->assertNull($job->user);
        $this->assertEquals($this->now, $job->takenAt);
    }

    public function testStartRejectsUnknownValuesAndSource(): void
    {
        foreach ([
            fn () => $this->log->start('reindex', 1, null, Job::ORIGIN_APP),
            fn () => $this->log->start(Job::KIND_FETCH, 1, 'everything', Job::ORIGIN_APP),
            fn () => $this->log->start(Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT, 'cron'),
        ] as $start) {
            try {
                $start();
                $this->fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Import source 99 does not exist');
        $this->log->start(Job::KIND_FETCH, 99, Job::MODE_SNAPSHOT, Job::ORIGIN_APP);
    }

    public function testOnlyOneJobRunsForASource(): void
    {
        $first = $this->startApp();

        try {
            $this->startApp();
            $this->fail('expected JobConflict');
        } catch (JobConflict $e) {
            $this->assertSame($first->id, $e->running->id);
        }

        // Jiný zdroj má vlastní úlohu.
        $other = $this->startApp(2);
        $this->assertSame(2, $other->sourceId);
        $this->assertCount(2, $this->log->runningAll());

        // Po konci první úlohy jde založit další.
        $this->log->finish($first->id, Job::STATE_DONE);
        $this->assertSame(3, $this->startApp()->id);
    }

    public function testRebuildJobHasItsOwnModeAndPhases(): void
    {
        // #185 D72, #196 D146: Přestavět z rozhodnutí — druh `rebuild` s jediným režimem `all`.
        $job = $this->log->start(Job::KIND_REBUILD, 1, Job::MODE_ALL, Job::ORIGIN_APP, user: 7);
        $this->assertSame(Job::KIND_REBUILD, $job->kind);
        $this->assertSame(Job::MODE_ALL, $job->mode);

        foreach ([Job::PHASE_RESET, Job::PHASE_UPGRADE, Job::PHASE_MAPS] as $phase) {
            $this->log->phase($job->id, $phase);
            $this->assertSame($phase, $this->log->get($job->id)?->phase);
        }
        $this->log->finish($job->id, Job::STATE_DONE, message: 'Dropped 12 table(s).');
        $done = $this->log->lastOf(1, Job::KIND_REBUILD);
        $this->assertSame(Job::STATE_DONE, $done?->state);
        $this->assertSame('Dropped 12 table(s).', $done->message);
        $this->assertNull($this->log->lastOf(1, Job::KIND_FETCH));

        // Režimy se mezi druhy nepůjčují.
        foreach ([[Job::KIND_REBUILD, Job::MODE_SNAPSHOT], [Job::KIND_FETCH, Job::MODE_ALL]] as [$kind, $mode]) {
            try {
                $this->log->start($kind, 2, $mode, Job::ORIGIN_APP);
                $this->fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testStartOverJobHasItsOwnPhasesAndTheLastOfKindsIsTheNewest(): void
    {
        // #196 D146: Začít od začátku — druh `startOver`, fáze zahození před resetem.
        $startOver = $this->log->start(Job::KIND_START_OVER, 1, Job::MODE_ALL, Job::ORIGIN_APP, user: 7);
        $this->assertSame([Job::KIND_START_OVER, Job::MODE_ALL], [$startOver->kind, $startOver->mode]);
        foreach ([Job::PHASE_DISCARD, Job::PHASE_RESET, Job::PHASE_UPGRADE] as $phase) {
            $this->log->phase($startOver->id, $phase);
            $this->assertSame($phase, $this->log->get($startOver->id)?->phase);
        }
        $this->log->finish($startOver->id, Job::STATE_FAILED, message: 'Discarding the decisions failed.');

        // Z přestavby a Začít od začátku rozhoduje poslední — jedním dotazem.
        $this->assertSame($startOver->id, $this->log->lastOfKinds(1, [Job::KIND_REBUILD, Job::KIND_START_OVER])?->id);
        $rebuild = $this->log->start(Job::KIND_REBUILD, 1, Job::MODE_ALL, Job::ORIGIN_APP, user: 7);
        $this->assertSame($rebuild->id, $this->log->lastOfKinds(1, [Job::KIND_REBUILD, Job::KIND_START_OVER])?->id);
        $this->assertSame($startOver->id, $this->log->lastOfKinds(1, [Job::KIND_START_OVER])?->id);
        $this->assertNull($this->log->lastOfKinds(1, [Job::KIND_FETCH]));
        $this->assertNull($this->log->lastOfKinds(1, []));
        $this->assertNull($this->log->lastOfKinds(2, [Job::KIND_REBUILD, Job::KIND_START_OVER]));

        try {
            $this->log->start(Job::KIND_START_OVER, 2, Job::MODE_SNAPSHOT, Job::ORIGIN_APP);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
        }
    }

    public function testRecordsJobCarriesItsAreaAndCountsRecords(): void
    {
        // #185 D118: převod záznamů — druh `records`, režimy `convert` a `check`, oblast plánu.
        $job = $this->log->start(Job::KIND_RECORDS, 1, Job::MODE_CHECK, Job::ORIGIN_APP, user: 7, area: 'documents');
        $this->assertSame([Job::KIND_RECORDS, Job::MODE_CHECK, 'documents'], [$job->kind, $job->mode, $job->area]);
        $this->assertTrue($job->isRecordsOf('documents'));
        $this->assertFalse($job->isRecordsOf('persons'));
        $this->assertNull($this->startApp(2)->area);
        $this->assertFalse($this->log->lastOf(2)?->isRecordsOf('documents'));

        // Průběh fáze je počet záznamů, ne bajty.
        $this->log->phase($job->id, Job::PHASE_RECORDS_CHECK);
        $this->log->progress($job->id, 0, 216);
        $this->assertSame(['done' => 0, 'total' => 216, 'unit' => Job::UNIT_COUNT], $this->log->get($job->id)?->progress());
        $this->assertNull($this->log->get($job->id)?->downloadProgress(), 'počet záznamů není stahování');

        $this->log->finish($job->id, Job::STATE_DONE, message: 'Checked 216 records of 216 (1.0 s).');
        $convert = $this->log->start(Job::KIND_RECORDS, 1, Job::MODE_CONVERT, Job::ORIGIN_CLI, osUser: 'jana', taken: true, area: 'documents');
        $this->log->phase($convert->id, Job::PHASE_RECORDS);
        $this->log->progress($convert->id, 250, 216);
        $this->assertSame(['done' => 216, 'total' => 216, 'unit' => Job::UNIT_COUNT], $this->log->get($convert->id)?->progress());
    }

    public function testAreaBelongsOnlyToARecordsJob(): void
    {
        foreach ([
            [Job::KIND_RECORDS, Job::MODE_CONVERT, null, 'needs the area'],
            [Job::KIND_RECORDS, Job::MODE_CONVERT, '', 'needs the area'],
            [Job::KIND_FETCH, Job::MODE_SNAPSHOT, 'documents', 'has no area'],
            [Job::KIND_REBUILD, Job::MODE_ALL, 'documents', 'has no area'],
            [Job::KIND_RECORDS, Job::MODE_ALL, 'documents', "Unknown mode 'all'"],
            [Job::KIND_FETCH, Job::MODE_CHECK, null, "Unknown mode 'check'"],
        ] as [$kind, $mode, $area, $expected]) {
            try {
                $this->log->start($kind, 1, $mode, Job::ORIGIN_APP, user: 7, area: $area);
                $this->fail("expected InvalidArgumentException: {$expected}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->assertNull($this->log->runningOf(1));
    }

    public function testTakeOverOfARecordsJobComparesTheArea(): void
    {
        $job = $this->log->start(Job::KIND_RECORDS, 1, Job::MODE_CONVERT, Job::ORIGIN_APP, user: 7, area: 'documents');

        foreach ([
            [Job::KIND_RECORDS, Job::MODE_CONVERT, 'persons'],
            [Job::KIND_RECORDS, Job::MODE_CONVERT, null],
            [Job::KIND_RECORDS, Job::MODE_CHECK, 'documents'],
        ] as [$kind, $mode, $area]) {
            try {
                $this->log->takeOver($job->id, $kind, 1, $mode, $area);
                $this->fail('expected RuntimeException');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('not to this run', $e->getMessage());
            }
        }
        $this->assertNotNull($this->log->takeOver($job->id, Job::KIND_RECORDS, 1, Job::MODE_CONVERT, 'documents')->takenAt);
    }

    public function testForcedProgressIgnoresTheInterval(): void
    {
        $job = $this->log->start(Job::KIND_RECORDS, 1, Job::MODE_CONVERT, Job::ORIGIN_APP, user: 7, area: 'documents');
        $this->log->phase($job->id, Job::PHASE_RECORDS);

        $this->assertTrue($this->log->progress($job->id, 0, 400, force: true));
        $this->assertFalse($this->log->progress($job->id, 200, 400));
        $this->assertTrue($this->log->progress($job->id, 400, 400, force: true));
        $this->assertSame(400, $this->log->get($job->id)?->progressDone);
    }

    public function testRunningJobBlocksAJobOfAnyKind(): void
    {
        // Na zdroj nejvýš jedna běžící úloha bez ohledu na druh (D59).
        $fetch = $this->startApp();
        try {
            $this->log->start(Job::KIND_REBUILD, 1, Job::MODE_ALL, Job::ORIGIN_APP, user: 7);
            $this->fail('expected JobConflict');
        } catch (JobConflict $e) {
            $this->assertSame($fetch->id, $e->running->id);
        }
        $this->log->finish($fetch->id, Job::STATE_DONE);

        $restart = $this->log->start(Job::KIND_REBUILD, 1, Job::MODE_ALL, Job::ORIGIN_APP, user: 7);
        $this->expectException(JobConflict::class);
        try {
            $this->startApp();
        } finally {
            $this->assertSame($restart->id, $this->log->runningOf(1)?->id);
        }
    }

    public function testTakeOverMarksTheJobAndWorksOnlyOnce(): void
    {
        $job = $this->startApp();
        $this->later(2);

        $taken = $this->log->takeOver($job->id, Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT);
        $this->assertEquals($this->now, $taken->takenAt);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already been taken over');
        $this->log->takeOver($job->id, Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT);
    }

    public function testTakeOverRefusesAJobOfAnotherRun(): void
    {
        $job = $this->startApp();

        foreach ([
            [99, Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT, 'does not exist'],
            [$job->id, Job::KIND_FETCH, 2, Job::MODE_SNAPSHOT, 'not to this run'],
            [$job->id, Job::KIND_FETCH, 1, Job::MODE_ATTACHMENTS, 'not to this run'],
        ] as [$id, $kind, $source, $mode, $expected]) {
            try {
                $this->log->takeOver($id, $kind, $source, $mode);
                $this->fail('expected RuntimeException');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->assertNull($this->log->get($job->id)?->takenAt);

        $this->log->finish($job->id, Job::STATE_FAILED, message: 'spawn failed');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not running');
        $this->log->takeOver($job->id, Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT);
    }

    public function testFinishStoresTheResult(): void
    {
        $job = $this->startApp();
        $this->log->takeOver($job->id, Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT);
        $this->later(90);
        $this->log->finish($job->id, Job::STATE_DONE, snapshot: 12, attState: 'complete', message: ' Snapshot 12 is active. ');

        $done = $this->log->get($job->id);
        $this->assertNotNull($done);
        $this->assertSame(Job::STATE_DONE, $done->state);
        $this->assertSame(12, $done->snapshot);
        $this->assertSame('complete', $done->attState);
        $this->assertSame('Snapshot 12 is active.', $done->message);
        $this->assertNull($done->outputTail);
        $this->assertEquals($this->now, $done->finishedAt);
        $this->assertSame(90, $done->durationSeconds($this->now->modify('+1 hour')));
        $this->assertSame(Job::STATE_DONE, $this->log->effectiveState($done));
        $this->assertNull($this->log->runningOf(1));

        try {
            $this->log->finish($job->id, Job::STATE_RUNNING);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('not a final', $e->getMessage());
        }
    }

    public function testFailureKeepsTheTailOfTheOutput(): void
    {
        $job = $this->startApp();
        $output = str_repeat('ř', 3000) . "\nlast line\n";
        $this->log->finish($job->id, Job::STATE_FAILED, message: 'The transport failed.', outputTail: $output);

        $failed = $this->log->get($job->id);
        $this->assertSame(Job::STATE_FAILED, $failed?->state);
        $this->assertSame('The transport failed.', $failed->message);
        $this->assertLessThanOrEqual(JobLog::OUTPUT_TAIL_BYTES, strlen((string) $failed->outputTail));
        $this->assertStringEndsWith('last line', (string) $failed->outputTail);
        $this->assertTrue(mb_check_encoding((string) $failed->outputTail, 'UTF-8'), 'konec výpisu nerozsekne znak');
    }

    public function testFreshJobIsRunningWithoutAskingForTheLock(): void
    {
        $job = $this->startApp();
        $this->later(Job::START_GRACE_SECONDS);

        $this->assertSame(Job::STATE_RUNNING, $this->log->effectiveState($job));
        $this->assertSame(0, $this->probes, 'do lhůty se sonda zámku nevolá — proces teprve startuje');
    }

    public function testJobNotTakenOverInTimeIsInterrupted(): void
    {
        $job = $this->startApp();
        // Zámek drží někdo jiný (ruční načtení z konzole) — úloze to nepomůže.
        $this->locks['testSystem-1'] = true;
        $this->later(Job::START_GRACE_SECONDS + 1);

        $this->assertSame(Job::STATE_INTERRUPTED, $this->log->effectiveState($job));
        $this->assertNull($this->log->runningOf(1));
        $this->assertSame([], $this->log->runningAll());
    }

    public function testTakenJobIsRunningWhileTheLockIsHeld(): void
    {
        $job = $this->startApp();
        $taken = $this->log->takeOver($job->id, Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT);
        $this->locks['testSystem-1'] = true;
        $this->later(3600);

        $this->assertSame(Job::STATE_RUNNING, $this->log->effectiveState($taken));
        $this->assertSame($job->id, $this->log->runningOf(1)?->id);

        // Proces spadl: zámek je volný a řádek zůstal `running`.
        $this->locks['testSystem-1'] = false;
        $this->assertSame(Job::STATE_INTERRUPTED, $this->log->effectiveState($taken));
        $this->assertSame(Job::STATE_RUNNING, $this->log->get($job->id)?->state, 'Přerušeno se neukládá');
    }

    public function testInterruptedJobDoesNotBlockANewOne(): void
    {
        $job = $this->startApp();
        $this->log->takeOver($job->id, Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT);
        $this->later(120);

        $next = $this->startApp();
        $this->assertSame(2, $next->id);
        $this->assertSame($next->id, $this->log->runningOf(1)?->id);
        $this->assertSame($next->id, $this->log->lastOf(1)?->id);
    }

    public function testPhaseDropsTheProgressOfThePreviousOne(): void
    {
        $job = $this->startApp();
        $this->log->phase($job->id, Job::PHASE_PACKAGE);
        $this->assertTrue($this->log->progress($job->id, 500, 2000));

        $downloading = $this->log->get($job->id);
        $this->assertSame(Job::PHASE_PACKAGE, $downloading?->phase);
        $this->assertSame(['done' => 500, 'total' => 2000], $downloading->downloadProgress());

        $this->log->phase($job->id, Job::PHASE_LOAD);
        $loading = $this->log->get($job->id);
        $this->assertSame(Job::PHASE_LOAD, $loading?->phase);
        $this->assertNull($loading->progressDone);
        $this->assertNull($loading->progressTotal);
        $this->assertNull($loading->downloadProgress());

        $this->expectException(\InvalidArgumentException::class);
        $this->log->phase($job->id, 'coffee');
    }

    public function testProgressIsWrittenAtMostOnceInFiveSeconds(): void
    {
        $job = $this->startApp();
        $this->log->phase($job->id, Job::PHASE_ATTACHMENTS);

        $this->assertTrue($this->log->progress($job->id, 100, 1000));
        $this->later(1);
        $this->assertFalse($this->log->progress($job->id, 200, 1000));
        $this->later(3);
        $this->assertFalse($this->log->progress($job->id, 300, 1000));
        $this->assertSame(100, $this->log->get($job->id)?->progressDone);

        $this->later(1);
        $this->assertTrue($this->log->progress($job->id, 400, 1000));
        $written = $this->log->get($job->id);
        $this->assertSame(400, $written?->progressDone);
        $this->assertEquals($this->now, $written->progressAt);

        // Nová fáze zapíše první průběh hned.
        $this->log->phase($job->id, Job::PHASE_PACKAGE);
        $this->assertTrue($this->log->progress($job->id, 1, null));
        $this->assertNull($this->log->get($job->id)?->downloadProgress(), 'bez celku průběh není');
    }

    public function testDownloadProgressNeverExceedsTheTotal(): void
    {
        $job = $this->startApp();
        $this->log->phase($job->id, Job::PHASE_ATTACHMENTS);
        $this->log->progress($job->id, 1500, 1000);

        $this->assertSame(['done' => 1000, 'total' => 1000], $this->log->get($job->id)?->downloadProgress());
    }

    public function testRecentJobsOfASourceComeNewestFirst(): void
    {
        $first = $this->startApp();
        $this->log->finish($first->id, Job::STATE_FAILED, message: 'failed');
        $second = $this->startApp();
        $this->log->finish($second->id, Job::STATE_DONE);
        $this->startApp(2);

        $this->assertSame([$second->id, $first->id], array_map(static fn (Job $job): int => $job->id, $this->log->recentOf(1)));
        $this->assertCount(1, $this->log->recentOf(1, 1));
        $this->assertNull($this->log->lastOf(3));
    }

    public function testRenameKindRewritesTheLegacyKindAndTheSecondRunChangesNothing(): void
    {
        // #196 D146: úlohy druhu `restart` z doby před přejmenováním jsou `rebuild`.
        $legacy = $this->log->start(Job::KIND_REBUILD, 1, Job::MODE_ALL, Job::ORIGIN_APP, user: 7);
        $this->log->finish($legacy->id, Job::STATE_DONE);
        $this->db->patch($legacy->id, ['kind' => 'restart']);
        $fetch = $this->startApp();
        $this->assertNull($this->log->lastOf(1, Job::KIND_REBUILD));

        $this->assertSame(1, $this->log->renameKind('restart', Job::KIND_REBUILD));
        $this->assertSame($legacy->id, $this->log->lastOf(1, Job::KIND_REBUILD)?->id);
        $this->assertSame(Job::KIND_FETCH, $this->log->get($fetch->id)?->kind, 'jiné druhy se nemění');

        $this->assertSame(0, $this->log->renameKind('restart', Job::KIND_REBUILD), 'druhý běh nic nepřepíše');
        $this->assertSame(0, $this->log->renameKind(Job::KIND_REBUILD, Job::KIND_REBUILD));

        $this->expectException(\InvalidArgumentException::class);
        $this->log->renameKind('restart', 'whatever');
    }
}
