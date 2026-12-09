<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Reaccount;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\Reaccount\RuleReaccountLog;

/** Poslední přeúčtování pravidla (#197 U24): zápis přímým UPDATE a stav. */
class RuleReaccountLogTest extends TestCase
{
    public function testRuleWithoutReaccountingHasNoState(): void
    {
        $this->assertNull(RuleReaccountLog::state([], false));
        $this->assertNull(RuleReaccountLog::state(['reaccount_started_at' => null], true));
    }

    public function testStartWithoutFinishIsRunningOnlyWithLockHeld(): void
    {
        $rule = ['reaccount_started_at' => '2026-12-09 10:00:00', 'reaccount_finished_at' => null];

        $this->assertSame(RuleReaccountLog::STATE_RUNNING, RuleReaccountLog::state($rule, true));
        $this->assertSame(RuleReaccountLog::STATE_UNFINISHED, RuleReaccountLog::state($rule, false));
    }

    public function testFinishedRunIsDoneOrError(): void
    {
        $finished = ['reaccount_started_at' => '2026-12-09 10:00:00', 'reaccount_finished_at' => '2026-12-09 10:01:00'];

        $this->assertSame(RuleReaccountLog::STATE_DONE, RuleReaccountLog::state($finished + ['reaccount_result' => '{"candidates":3}'], true));
        $this->assertSame(RuleReaccountLog::ERROR_NOT_STARTED, RuleReaccountLog::state($finished + ['reaccount_result' => '{"error":"notStarted"}'], false));
        $this->assertSame(RuleReaccountLog::ERROR_BUSY, RuleReaccountLog::state($finished + ['reaccount_result' => ['error' => 'busy']], false));
        $this->assertSame(RuleReaccountLog::STATE_DONE, RuleReaccountLog::state($finished + ['reaccount_result' => 'nonsense'], false));
        $this->assertSame(['candidates' => 3], RuleReaccountLog::result(['reaccount_result' => '{"candidates":3}']));
    }

    public function testWritesStartFinishAndNotStarted(): void
    {
        $writes = [];
        $log = new class ($this->createMock(DataSourceConnection::class), $writes) extends RuleReaccountLog {
            /** @param list<array{0: int, 1: array<string, mixed>}> $writes */
            public function __construct(DataSourceConnection $db, private array &$writes)
            {
                parent::__construct($db);
            }

            protected function write(int $ruleId, array $values): void
            {
                $this->writes[] = [$ruleId, $values];
            }

            protected function now(): string
            {
                return '2026-12-09 10:00:00';
            }
        };

        $log->start(7);
        $log->finish(7, ['candidates' => 2]);
        $log->notStarted(8);

        $this->assertSame([
            [7, ['reaccount_started_at' => '2026-12-09 10:00:00', 'reaccount_finished_at' => null, 'reaccount_result' => null]],
            [7, ['reaccount_finished_at' => '2026-12-09 10:00:00', 'reaccount_result' => '{"candidates":2}']],
            [8, ['reaccount_finished_at' => '2026-12-09 10:00:00', 'reaccount_result' => '{"error":"notStarted"}']],
        ], $writes);
    }
}
