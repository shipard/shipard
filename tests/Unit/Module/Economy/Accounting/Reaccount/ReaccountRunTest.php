<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Reaccount;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentLockReason;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountBusy;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountCandidates;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountFilter;
use Shipard\Module\Economy\Accounting\Reaccount\Reaccounting;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountLock;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountResult;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountRun;

/**
 * Hromadné přeúčtování (#197 U23): zamčené doklady přeskočí, výjimka
 * u jednoho dokladu běh nezastaví, dry-run nic nemění, obsazený zámek běh
 * odmítne.
 */
class ReaccountRunTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $heads = [
        1 => ['id' => 1, 'doc_number' => 'FP1', 'docState' => 40],
        2 => ['id' => 2, 'doc_number' => 'FP2', 'docState' => 40, '_locked' => true],
        3 => ['id' => 3, 'doc_number' => 'FP3', 'docState' => 40, '_throws' => true],
        4 => ['id' => 4, 'doc_number' => 'FP4', 'docState' => 40, '_error' => true],
        5 => ['id' => 5, 'doc_number' => '', 'docState' => 70],
    ];

    /** @var list<int> */
    private array $accounted = [];

    private string $logPath;

    protected function setUp(): void
    {
        ErrorLogger::resetForTesting();
        $this->logPath = sys_get_temp_dir() . '/shpd-reaccount-run-' . uniqid() . '.log';
        ErrorLogger::setLogPath($this->logPath);
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        @unlink($this->logPath);
    }

    private function runWith(ReaccountLock $lock, bool $dryRun = false): ReaccountResult
    {
        $candidates = $this->createMock(ReaccountCandidates::class);
        $candidates->method('ids')->willReturn([1, 2, 3, 4, 5]);

        $reaccounting = new class ($this->accounted) extends Reaccounting {
            /** @param list<int> $accounted */
            public function __construct(private array &$accounted)
            {
            }

            public function lockReasons(array $head): array
            {
                return !empty($head['_locked']) ? [new DocumentLockReason('test', 'Zamčené období')] : [];
            }

            public function account(int $docId): array
            {
                $this->accounted[] = $docId;
                if ($docId === 3) {
                    throw new \RuntimeException('boom');
                }
                return ['state' => $docId === 4 ? 2 : 1, 'messages' => []];
            }
        };

        $heads = $this->heads;
        $run = new class ($this->createMock(DataSourceConnection::class), $candidates, $reaccounting, $lock, $heads) extends ReaccountRun {
            /** @param array<int, array<string, mixed>> $heads */
            public function __construct(DataSourceConnection $db, ReaccountCandidates $c, Reaccounting $r, ReaccountLock $l, private array $heads)
            {
                parent::__construct($db, $c, $r, $l);
            }

            protected function loadHead(int $docId): ?array
            {
                return $this->heads[$docId] ?? null;
            }
        };

        return $run->run(new ReaccountFilter(synthetic: '602'), $dryRun);
    }

    private function lock(bool $free = true): ReaccountLock
    {
        $lock = $this->createMock(ReaccountLock::class);
        $lock->method('acquire')->willReturn($free);
        return $lock;
    }

    public function testRunSkipsLockedAndContinuesAfterFailure(): void
    {
        $lock = $this->lock();
        $lock->expects($this->once())->method('release');

        $result = $this->runWith($lock);

        $this->assertSame([1, 3, 4], $this->accounted, 'zamčený doklad a doklad mimo stav 40 se nepřeúčtují');
        $this->assertSame(['FP1'], $result->reaccountedDocs);
        $this->assertSame(['FP4'], $result->errorDocs);
        $this->assertSame(['FP2'], $result->lockedDocs);
        $this->assertSame(['FP3'], $result->failedDocs);
        $this->assertStringContainsString('accounting-reaccount: document failed (doc 3)', (string) file_get_contents($this->logPath));
        $this->assertSame(
            ['candidates' => 5, 'reaccounted' => 2, 'accountingErrors' => 1, 'skippedLocked' => 1, 'failed' => 1],
            $result->counts(),
        );
    }

    public function testDryRunChangesNothingAndTakesNoLock(): void
    {
        $lock = $this->createMock(ReaccountLock::class);
        $lock->expects($this->never())->method('acquire');
        $lock->expects($this->never())->method('release');

        $result = $this->runWith($lock, dryRun: true);

        $this->assertSame([], $this->accounted);
        $this->assertTrue($result->dryRun);
        $this->assertSame(['FP1', 'FP3', 'FP4'], $result->plannedDocs);
        $this->assertSame(['FP2'], $result->lockedDocs);
        $this->assertSame(0, $result->reaccounted());
    }

    public function testBusyLockRejectsTheRun(): void
    {
        $lock = $this->lock(free: false);
        $lock->expects($this->never())->method('release');

        try {
            $this->runWith($lock);
            $this->fail('obsazený zámek musí běh odmítnout');
        } catch (ReaccountBusy) {
            $this->assertSame([], $this->accounted);
        }
    }
}
