<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Reaccount;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Economy\Accounting\Command\AccountingReaccountCommand;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountBusy;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountFilter;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountResult;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountRun;
use Shipard\Module\Economy\Accounting\Reaccount\RuleReaccountLog;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `accounting-reaccount` (#197 U23): vstup, výstup s počty, zápis výsledku
 * na pravidlo s `--rule` a obsazený zámek.
 */
class AccountingReaccountCommandTest extends TestCase
{
    private ?ReaccountFilter $filter = null;
    private ?bool $dryRun = null;
    /** @var list<array{0: string, 1: int, 2?: array<string, mixed>}> */
    private array $log = [];
    private string $logPath;

    protected function setUp(): void
    {
        ErrorLogger::resetForTesting();
        $this->logPath = sys_get_temp_dir() . '/shpd-reaccount-cmd-' . uniqid() . '.log';
        ErrorLogger::setLogPath($this->logPath);
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        @unlink($this->logPath);
    }

    private function tester(ReaccountResult|\Throwable $outcome): CommandTester
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(
            static fn(string $sql, mixed ...$params): ?array => ($params[1] ?? null) === 7
                ? ['id' => 7, 'synthetic' => '602', 'valid_from' => '2026-01-01', 'valid_to' => null]
                : null,
        );
        $run = $this->createMock(ReaccountRun::class);
        $run->method('run')->willReturnCallback(function (ReaccountFilter $filter, bool $dryRun) use ($outcome): ReaccountResult {
            $this->filter = $filter;
            $this->dryRun = $dryRun;
            if ($outcome instanceof \Throwable) {
                throw $outcome;
            }
            return $outcome;
        });
        $log = $this->createMock(RuleReaccountLog::class);
        $log->method('start')->willReturnCallback(function (int $id): void {
            $this->log[] = ['start', $id];
        });
        $log->method('finish')->willReturnCallback(function (int $id, array $result): void {
            $this->log[] = ['finish', $id, $result];
        });

        $command = new class ($this->createMock(DataSourceConfig::class), $db, $run, $log) extends AccountingReaccountCommand {
            public function __construct(DataSourceConfig $c, DataSourceConnection $db, private readonly ReaccountRun $run, private readonly RuleReaccountLog $ruleLog)
            {
                parent::__construct($c, $db);
            }

            protected function getDataSourceDir(): string
            {
                return sys_get_temp_dir();
            }

            protected function getLogPath(): ?string
            {
                return null;
            }

            protected function buildRun(DataSourceConfig $dsConfig, DataSourceConnection $db, ?ConfigRuntime $config): ReaccountRun
            {
                return $this->run;
            }

            protected function buildLog(DataSourceConnection $db): RuleReaccountLog
            {
                return $this->ruleLog;
            }
        };
        return new CommandTester($command);
    }

    private static function sampleResult(): ReaccountResult
    {
        $result = new ReaccountResult(3);
        $result->reaccountedDocs = ['FP1'];
        $result->errorDocs = ['FP2'];
        $result->lockedDocs = ['FP3'];
        return $result;
    }

    public function testFilterIsRequiredAndRuleExcludesSynthetic(): void
    {
        $tester = $this->tester(self::sampleResult());
        $this->assertSame(1, $tester->execute([]));
        $this->assertStringContainsString('aspoň jeden filtr', $tester->getDisplay());

        $this->assertSame(1, $tester->execute(['--rule' => '7', '--synthetic' => '602']));
        $this->assertStringContainsString('--rule a --synthetic spolu nejdou', $tester->getDisplay());

        $this->assertSame(1, $tester->execute(['--rule' => '99']));
        $this->assertStringContainsString('Pravidlo #99 nenalezeno', $tester->getDisplay());
        $this->assertNull($this->filter, 'chyba vstupu nic nespustí');
    }

    public function testRunPrintsCountsAndDocNumbersWhenVerbose(): void
    {
        $tester = $this->tester(self::sampleResult());
        $exit = $tester->execute(
            ['--synthetic' => '602', '--from' => '2026-01-01', '--doc-type' => ['invni', 'cash'], '--series' => ['4']],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE],
        );

        $this->assertSame(0, $exit);
        $this->assertSame('602', $this->filter?->synthetic);
        $this->assertSame(['invni', 'cash'], $this->filter?->docTypes);
        $this->assertSame([4], $this->filter?->series);
        $this->assertFalse($this->dryRun);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Kandidátů: 3', $display);
        $this->assertStringContainsString('Přeúčtováno: 2', $display);
        $this->assertStringContainsString('z toho s chybou zaúčtování: 1', $display);
        $this->assertStringContainsString('Přeskočeno zamčených: 1', $display);
        $this->assertStringContainsString('Zamčené: FP3', $display);
        $this->assertSame([], $this->log, 'bez --rule se na pravidlo nic nezapisuje');
    }

    public function testRuleRunWritesStartAndResult(): void
    {
        $tester = $this->tester(self::sampleResult());

        $this->assertSame(0, $tester->execute(['--rule' => '7', '--to' => '2026-06-30']));
        $this->assertSame(7, $this->filter?->ruleId);
        $this->assertSame('2026-01-01', $this->filter?->from);
        $this->assertSame('2026-06-30', $this->filter?->to);
        $this->assertSame([
            ['start', 7],
            ['finish', 7, ['candidates' => 3, 'reaccounted' => 2, 'accountingErrors' => 1, 'skippedLocked' => 1, 'failed' => 0]],
        ], $this->log);
    }

    public function testDryRunWritesNothingOnTheRule(): void
    {
        $tester = $this->tester(new ReaccountResult(2, dryRun: true));

        $this->assertSame(0, $tester->execute(['--rule' => '7', '--dry-run' => true]));
        $this->assertTrue($this->dryRun);
        $this->assertSame([], $this->log);
        $this->assertStringContainsString('--dry-run: nic se nezměnilo', $tester->getDisplay());
    }

    public function testBusyLockIsAnErrorWrittenOnTheRule(): void
    {
        $tester = $this->tester(new ReaccountBusy('busy'));

        $this->assertSame(1, $tester->execute(['--rule' => '7']));
        $this->assertStringContainsString('Přeúčtování už běží', $tester->getDisplay());
        $this->assertSame([['start', 7], ['finish', 7, ['error' => 'busy']]], $this->log);
    }

    public function testFailedDocumentMakesExitCodeOne(): void
    {
        $result = self::sampleResult();
        $result->failedDocs = ['FP4'];

        $this->assertSame(1, $this->tester($result)->execute(['--synthetic' => '602']));
    }
}
