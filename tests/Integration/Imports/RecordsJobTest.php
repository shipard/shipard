<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Shipard\Module\Imports\Core\Actions\CheckRecordsAction;
use Shipard\Module\Imports\Core\Actions\ConvertAllAction;
use Shipard\Module\Imports\Core\Actions\ConvertAreaAction;
use Shipard\Module\Imports\Core\Actions\PlanActionBase;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\Records\RecordConverter;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Command\ImportConvertCommand;
use Shipard\Module\Imports\Core\Command\ImportRebuildCommand;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobConflict;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Tests\Fixtures\Module\Imports\Core\RecordingResetConnection;
use Shipard\Tests\Fixtures\Module\Imports\Core\RecordsActionSeams;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Převod záznamů jako **úloha** (#185 D113, D118, task import-records U7):
 * `import-convert --area=<oblast záznamů>` si úlohu v evidenci založí nebo
 * převezme, drží zámek zdroje a píše průběh počtem záznamů; akce Převést,
 * Zkontrolovat a Převést vše ji zakládají a spouštějí na pozadí; Začít
 * znovu záznamy převádí jako svou poslední fázi.
 */
class RecordsJobTest extends RecordsTestCase
{
    private const RUNNER = __DIR__ . '/../../Fixtures/raw/import-records-job.php';
    private const WARNING_CHECK = 'Warning: Checked 7 records of 7 — blocked 1, ready 4, skipped 1, unresolved 1; 2 with findings (';
    private const WARNING_CONVERT = 'Warning: Converted 7 records of 7 — blocked 1, converted 4, skipped 1, unresolved 1; created 4; 2 with findings (';

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->tables[JobLog::TABLE])) {
            $this->markTestSkipped('Zdroj dat nemá evidenci úloh převodu — spusť ds-upgrade.');
        }
    }

    private function jobs(?DataSourceConfig $config = null): JobLog
    {
        return JobLog::forDataSource($this->db, $config ?? $this->dsConfig);
    }

    private function lockHeld(): bool
    {
        return RawSourceLock::isHeldAt($this->paths->lockFile($this->code));
    }

    private function lastJob(): ?Job
    {
        return $this->jobs()->lastOf($this->sourceId());
    }

    // ── příkaz ─────────────────────────────────────────────────────────────

    /**
     * `import-convert` s konvertory testu.
     *
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string}
     */
    private function convert(array $options = [], ?string $area = self::AREA_DOCUMENTS): array
    {
        $command = new class ($this->dsConfig, $this->db, $this->admin) extends ImportConvertCommand {
            public ?AreaConverter $converter = null;
            public ?RecordConverter $records = null;

            protected function createConverter(DataSourceConfig $config, DataSourceConnection $db): AreaConverter
            {
                return $this->converter ?? throw new \LogicException('converter');
            }

            protected function createRecordConverter(DataSourceConfig $config, DataSourceConnection $db): RecordConverter
            {
                return $this->records ?? throw new \LogicException('records');
            }

            protected function configureLogging(DataSourceConfig $config, string $context): void
            {
            }

            protected function runtime(DataSourceConfig $config): ConfigRuntime
            {
                return ConfigRuntime::load($config->getDataSourceDir(), 'cs');
            }
        };
        $command->converter = $this->converter();
        $command->records = $this->recordConverter();
        return $this->runCommand($command, ['code' => $this->code->code()] + ($area === null ? [] : ['--area' => $area]) + $options);
    }

    /** @return array<string, mixed> část `records` výstupu `--json` */
    private function convertJson(array $options, int $expectedExit): array
    {
        [$exit, $display] = $this->convert(['--json' => true] + $options);
        $this->assertSame($expectedExit, $exit, $display);
        return json_decode($display, true, flags: JSON_THROW_ON_ERROR)['records'];
    }

    public function testConsoleCheckAndConvertAreJobsOfTheSource(): void
    {
        $this->prepareDocuments();

        // Zkontrolovat: úloha v režimu check, do cíle nic.
        [$exit, $display] = $this->convert(['--dry-run' => true]);
        $this->assertSame(Command::FAILURE, $exit, $display);
        $this->assertStringContainsString('(check — the target is not written)', $display);
        $this->assertStringContainsString(self::WARNING_CHECK, $display);
        $this->assertMatchesRegularExpression('/^\[\d\d:\d\d:\d\d\] 0 \/ 7$/m', $display);
        $this->assertMatchesRegularExpression('/^\[\d\d:\d\d:\d\d\] 7 \/ 7$/m', $display);
        $this->assertStringContainsString('blocked', $display);
        $this->assertSame([], $this->heads());

        $check = $this->lastJob();
        $this->assertSame(
            [Job::KIND_RECORDS, Job::MODE_CHECK, self::AREA_DOCUMENTS, Job::ORIGIN_CLI, Job::STATE_DONE, Job::PHASE_RECORDS_CHECK],
            [$check?->kind, $check->mode, $check->area, $check->origin, $check->state, $check->phase],
        );
        $this->assertNotNull($check->takenAt);
        $this->assertNotNull($check->osUser);
        $this->assertStringStartsWith(self::WARNING_CHECK, (string) $check->message);
        $this->assertSame(['done' => 7, 'total' => 7, 'unit' => Job::UNIT_COUNT], $check->progress());
        $this->assertFalse($this->lockHeld(), 'zámek zdroje se po zápisu výsledku uvolní');

        // Převést: doklady vzniknou, nález je varování a exit 1.
        [$exit, $display] = $this->convert();
        $this->assertSame(Command::FAILURE, $exit, $display);
        $this->assertStringContainsString(self::WARNING_CONVERT, $display);
        $this->assertStringNotContainsString('check — the target', $display);
        $this->assertEqualsCanonicalizing(['R1', 'R2', 'R6', 'R7'], array_keys($this->heads()));

        $convert = $this->lastJob();
        $this->assertGreaterThan($check->id, $convert?->id);
        $this->assertSame(
            [Job::MODE_CONVERT, Job::STATE_DONE, Job::PHASE_RECORDS],
            [$convert->mode, $convert->state, $convert->phase],
        );
        $this->assertStringStartsWith(self::WARNING_CONVERT, (string) $convert->message);

        // Druhý běh nic nezaloží; --json nese výsledek bez řádků průběhu.
        $again = $this->convertJson([], Command::FAILURE);
        $this->assertSame(
            [self::AREA_DOCUMENTS, false, null, 7, 7, 0, 2],
            [$again['area'], $again['check'], $again['refused'], $again['processed'], $again['total'], $again['created'], $again['withFindings']],
        );
        $this->assertSame(['blocked' => 1, 'converted' => 4, 'skipped' => 1, 'unresolved' => 1], $again['states']);
        $this->assertCount(4, $this->heads());
        $this->assertCount(3, $this->jobs()->recentOf($this->sourceId()));

        // Běh bez --area oblast záznamů jen jmenuje — synchronně se nepřevádí nikdy.
        [, $display] = $this->convert([], null);
        $this->assertStringContainsString(
            "is converted record by record on its own: shpd-ds import-convert {$this->code} --area=documents (--dry-run checks it).",
            $display,
        );
        [, $display] = $this->convert(['--json' => true, '--dry-run' => true], null);
        $this->assertSame([self::AREA_DOCUMENTS], json_decode($display, true, flags: JSON_THROW_ON_ERROR)['recordAreas']);
        $this->assertCount(3, $this->jobs()->recentOf($this->sourceId()), 'převod tabulkových oblastí úlohu nezakládá');
    }

    public function testFiltersNarrowTheRunFromTheConsole(): void
    {
        $this->prepareDocuments();
        $key = fn (string $short): string => $this->prefix . $short;

        // Období: jen doklady s datem v rozsahu; běh s filtrem nezná celek.
        $period = $this->convertJson(['--dry-run' => true, '--from' => '2023-06-01', '--to' => '2023-07-31'], Command::SUCCESS);
        $this->assertSame([2, null, ['ready' => 2]], [$period['processed'], $period['total'], $period['states']]);
        $this->assertSame(['R2' => 'ready', 'R6' => 'ready'], $this->states());

        // Skupina a klíče.
        $group = $this->convertJson(['--dry-run' => true, '--group' => ['FP']], Command::SUCCESS);
        $this->assertSame([1, ['ready' => ['FP' => 1]]], [$group['processed'], $group['groups']]);
        $keys = $this->convertJson(['--dry-run' => true, '--key' => [$key('R1'), $key('R4')]], Command::FAILURE);
        $this->assertSame([2, ['blocked' => 1, 'ready' => 1], 1], [$keys['processed'], $keys['states'], $keys['withFindings']]);
        $limit = $this->convertJson(['--dry-run' => true, '--limit' => '2'], Command::SUCCESS);
        $this->assertSame([2, ['ready' => 1, 'skipped' => 1]], [$limit['processed'], $limit['states']]);

        // Ostrý běh jednoho záznamu: založí jen ten a je čistý.
        [$exit, $display] = $this->convert(['--key' => [$key('R1')]]);
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('Converted 1 record (filtered run) — converted 1; created 1 (', $display);
        $this->assertSame(['R1'], array_keys($this->heads()));
        $this->assertSame(Job::ORIGIN_CLI, $this->lastJob()?->origin);

        // Volba se špatným tvarem úlohu nezaloží.
        $jobs = count($this->jobs()->recentOf($this->sourceId()));
        foreach ([
            [['--limit' => '0'], '--limit expects a positive number.'],
            [['--from' => 'yesterday'], '--from and --to expect dates YYYY-MM-DD'],
            [['--from' => '2023-07-01', '--to' => '2023-06-01'], '--from and --to expect dates YYYY-MM-DD'],
            [['--job' => 'abc'], '--job expects the id of a running job'],
            [['--job' => '5', '--key' => ['x']], '--job cannot be combined with'],
        ] as [$options, $expected]) {
            [$exit, $display] = $this->convert($options);
            $this->assertSame(Command::FAILURE, $exit, $display);
            $this->assertStringContainsString($expected, $display);
        }
        // Volby záznamů mimo oblast záznamů.
        foreach ([[['--key' => ['x']], self::CC, '--key'], [['--job' => '5'], null, '--job'], [['--limit' => '2'], null, '--limit']] as [$options, $area, $option]) {
            [$exit, $display] = $this->convert($options, $area);
            $this->assertSame(Command::FAILURE, $exit, $display);
            $this->assertStringContainsString("{$option} belongs to an area of records — name one with --area.", $display);
        }
        $this->assertCount($jobs, $this->jobs()->recentOf($this->sourceId()));
        $this->assertSame(['R1'], array_keys($this->heads()));
    }

    public function testJobOfTheApplicationIsTakenOverAndConflictsAreRefused(): void
    {
        $this->prepareDocuments();
        $jobs = $this->jobs();
        $sourceId = $this->sourceId();
        $app = fn (string $mode): Job => $jobs->start(Job::KIND_RECORDS, $sourceId, $mode, Job::ORIGIN_APP, user: self::USER, area: self::AREA_DOCUMENTS);

        // Úlohu kontroly nepřevezme ostrý běh ani běh s filtrem.
        $check = $app(Job::MODE_CHECK);
        [$exit, $display] = $this->convert(['--job' => (string) $check->id]);
        $this->assertSame(Command::FAILURE, $exit, $display);
        $this->assertStringContainsString("Cannot take over job {$check->id}", $display);
        $this->assertStringContainsString('not to this run', $display);
        $this->assertNull($jobs->get($check->id)?->takenAt);
        $this->assertSame([], $this->results());

        [$exit, $display] = $this->convert(['--job' => (string) $check->id, '--dry-run' => true]);
        $this->assertSame(Command::FAILURE, $exit, $display);
        $taken = $jobs->get($check->id);
        $this->assertSame([Job::ORIGIN_APP, self::USER, Job::STATE_DONE], [$taken?->origin, $taken->user, $taken->state]);
        $this->assertNotNull($taken->takenAt);
        $this->assertStringStartsWith(self::WARNING_CHECK, (string) $taken->message);
        $this->assertCount(7, $this->results());

        // Jednou převzatá a ukončená úloha se znovu nepřevezme; neexistující taky ne.
        foreach ([$check->id => 'is not running', 999_999_999 => 'does not exist'] as $id => $expected) {
            [$exit, $display] = $this->convert(['--job' => (string) $id, '--dry-run' => true]);
            $this->assertSame(Command::FAILURE, $exit, $display);
            $this->assertStringContainsString($expected, $display);
        }

        // Na zdroji běží jiná úloha: převod záznamů se odmítne a nic nezaloží.
        $fetch = $jobs->start(Job::KIND_FETCH, $sourceId, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: self::USER);
        [$exit, $display] = $this->convert();
        $this->assertSame(Command::FAILURE, $exit, $display);
        $this->assertStringContainsString("already has a running job ({$fetch->id})", $display);
        $this->assertSame($fetch->id, $this->lastJob()?->id);
        $this->assertSame([], $this->heads());
        $jobs->finish($fetch->id, Job::STATE_FAILED, message: 'test');

        // A naopak: běžící převod záznamů nepustí načtení snímku ani převod oblastí.
        $convert = $app(Job::MODE_CONVERT);
        try {
            $jobs->start(Job::KIND_FETCH, $sourceId, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: self::USER);
            $this->fail('expected JobConflict');
        } catch (JobConflict $e) {
            $this->assertSame($convert->id, $e->running->id);
        }
        [$exit, $display] = $this->convert([], null);
        $this->assertSame(Command::FAILURE, $exit, $display);
        $this->assertStringContainsString('is running — wait until it ends', $display);

        // Běh, který pravidla převodu odmítnou, úlohu uzavře chybou s důvodem.
        $areas = new AreaStore($this->db);
        $areas->setLocked(self::AREA_ITEMS, false, self::USER);
        [$exit, $display] = $this->convert(['--job' => (string) $convert->id]);
        $this->assertSame(Command::FAILURE, $exit, $display);
        $refused = $jobs->get($convert->id);
        $this->assertSame(Job::STATE_FAILED, $refused?->state);
        $this->assertNotSame('', (string) $refused->message);
        $this->assertStringContainsString((string) $refused->message, $display);
        $this->assertSame([], $this->heads());
        $this->assertFalse($this->lockHeld());
    }

    // ── akce ───────────────────────────────────────────────────────────────

    /**
     * @template T of PlanActionBase
     * @param T $action akce se švy {@see RecordsActionSeams}
     * @return T
     */
    private function seam(PlanActionBase $action, JobSpawner $spawner): PlanActionBase
    {
        $action->testConnectors = $this->connectors();
        $action->testPlan = $this->plan();
        $action->testFills = $this->fills();
        $action->testSpawner = $spawner;
        return $action;
    }

    private function convertAction(JobSpawner $spawner): ConvertAreaAction
    {
        return $this->seam(new class extends ConvertAreaAction {
            use RecordsActionSeams;
        }, $spawner);
    }

    private function checkAction(JobSpawner $spawner): CheckRecordsAction
    {
        return $this->seam(new class extends CheckRecordsAction {
            use RecordsActionSeams;
        }, $spawner);
    }

    private function convertAllAction(JobSpawner $spawner): ConvertAllAction
    {
        return $this->seam(new class extends ConvertAllAction {
            use RecordsActionSeams;
        }, $spawner);
    }

    /** Skutečný odpojený proces `import-convert` s konektorem a plniči testu. */
    private function realSpawner(): JobSpawner
    {
        $params = $this->dsPath . '/records-params.json';
        file_put_contents($params, json_encode(
            ['realDsPath' => $this->realDsPath, 'logDir' => $this->dsPath] + $this->fillSeeds(),
            JSON_THROW_ON_ERROR,
        ));
        return new JobSpawner($this->dsPath, [PHP_BINARY, (string) realpath(self::RUNNER), $params], $this->dsPath . '/imports-jobs.log');
    }

    /** Spouštěč, který proces jen zapíše do souboru — úloha zůstane nepřevzatá. */
    private function recordingSpawner(): JobSpawner
    {
        return new JobSpawner($this->dsPath, ['sh', '-c', 'echo "$*"', 'shpd-ds'], $this->dsPath . '/spawned.log');
    }

    /** @return list<string> */
    private function spawned(): array
    {
        $deadline = microtime(true) + 5.0;
        do {
            usleep(50_000);
            $lines = array_values(array_filter(explode("\n", (string) @file_get_contents($this->dsPath . '/spawned.log'))));
        } while ($lines === [] && microtime(true) < $deadline);
        return $lines;
    }

    private function context(string $table = AreaStore::TABLE, bool $execute = false): RecordActionContext
    {
        return new RecordActionContext(
            $table,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            userId: self::USER,
            isAdmin: true,
            documents: $execute ? $this->documents : null,
            tables: $execute ? $this->tables : [],
        );
    }

    /** @return array<string, mixed> řádek evidence oblasti dokladů */
    private function areaRecord(): array
    {
        return (array) $this->area(self::AREA_DOCUMENTS);
    }

    /** Provedení akce jako v requestu PHP-FPM — bez `PATH` (#185 D64). */
    private function executeAction(PlanActionBase $action, ?array $record = null, string $table = AreaStore::TABLE): RecordActionResult
    {
        $path = getenv('PATH', true);
        putenv('PATH');
        try {
            return $action->execute($table, $record ?? $this->areaRecord(), new RecordActionInput([]), $this->context($table, true));
        } finally {
            if ($path !== false) {
                putenv('PATH=' . $path);
            }
        }
    }

    /** Počká na konec úlohy a uvolnění zámku zdroje; vrací úlohu, jak ji vidí evidence. */
    private function waitForJob(int $jobId): Job
    {
        $deadline = microtime(true) + 120.0;
        do {
            usleep(100_000);
            $job = $this->jobs()->get($jobId);
        } while ($job?->state === Job::STATE_RUNNING && microtime(true) < $deadline);
        $log = (string) @file_get_contents($this->dsPath . '/imports-jobs.log');
        $this->assertNotNull($job);
        $this->assertSame(Job::STATE_DONE, $job->state, (string) $job->message . "\n" . $log);
        $deadline = microtime(true) + 10.0;
        while ($this->lockHeld() && microtime(true) < $deadline) {
            usleep(50_000);
        }
        $this->assertFalse($this->lockHeld(), 'proces zámek zdroje po zápisu výsledku uvolní');
        return $job;
    }

    public function testCheckActionRunsInTheBackgroundUnderTheSourceLock(): void
    {
        // 300 generovaných dokladů navíc — běh trvá dost dlouho na to, aby byl vidět.
        $this->prepareDocuments(options: $this->generated(300));
        $spawner = $this->realSpawner();
        $check = fn (): CheckRecordsAction => $this->checkAction($spawner);
        $convert = fn (): ConvertAreaAction => $this->convertAction($spawner);

        $this->assertTrue($check()->available(AreaStore::TABLE, $this->areaRecord(), $this->context()));
        $this->assertTrue($convert()->available(AreaStore::TABLE, $this->areaRecord(), $this->context()));
        $descriptor = $check()->describe(AreaStore::TABLE, $this->areaRecord(), $this->context());
        $this->assertSame('Zkontrolovat', $descriptor->label);
        $confirm = (string) $descriptor->toArray()['confirm'];
        $this->assertStringStartsWith('Záznamy zdroje se zkontrolují bez zápisu do zdroje dat: ', $confirm);
        $this->assertStringEndsWith(' — k převodu 307, s nálezem 0. Kontrola běží na pozadí. Pokračovat?', $confirm);

        $result = $this->executeAction($check());
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame('Kontrola oblasti Doklady běží na pozadí. Průběh je ve stavovém řádku a na stránce Převod dat.', $result->message);
        $started = $this->lastJob();
        $this->assertSame(
            [Job::KIND_RECORDS, Job::MODE_CHECK, self::AREA_DOCUMENTS, Job::ORIGIN_APP, self::USER],
            [$started?->kind, $started->mode, $started->area, $started->origin, $started->user],
        );
        $this->assertTrue($started->isRecordsOf(self::AREA_DOCUMENTS));

        // Úloha běží: akce se nenabízejí a druhé spuštění se odmítne.
        $this->assertFalse($check()->available(AreaStore::TABLE, $this->areaRecord(), $this->context()));
        $this->assertFalse($convert()->available(AreaStore::TABLE, $this->areaRecord(), $this->context()));
        foreach ([$check(), $convert()] as $action) {
            try {
                $this->executeAction($action);
                $this->fail('akce během běhu úlohy měla být odmítnuta');
            } catch (RecordActionValidationException $e) {
                $this->assertSame([RecordActionValidationException::FORM => 'Na zdroji převodu běží úloha — počkej, až skončí.'], $e->fieldErrors());
            }
        }

        // Proces úlohu převezme, drží zámek zdroje a píše průběh počtem záznamů.
        $deadline = microtime(true) + 60.0;
        do {
            usleep(20_000);
            $running = $this->jobs()->get($started->id);
        } while ($running?->state === Job::STATE_RUNNING && $running->progress() === null && microtime(true) < $deadline);
        $log = (string) @file_get_contents($this->dsPath . '/imports-jobs.log');
        $this->assertSame(Job::STATE_RUNNING, $running?->state, 'úloha doběhla dřív, než ji test zahlédl: ' . (string) $running?->message . "\n" . $log);
        $this->assertNotNull($running->takenAt);
        $this->assertSame(Job::PHASE_RECORDS_CHECK, $running->phase);
        $this->assertSame([307, Job::UNIT_COUNT], [$running->progress()['total'], $running->progress()['unit']]);
        $this->assertTrue($this->lockHeld(), 'úloha drží zámek zdroje převodu');
        // Souběžné načtení snímku se odmítne.
        try {
            $this->jobs()->start(Job::KIND_FETCH, $this->sourceId(), Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: self::USER);
            $this->fail('expected JobConflict');
        } catch (JobConflict $e) {
            $this->assertSame($started->id, $e->running->id);
        }

        $job = $this->waitForJob($started->id);
        $this->assertStringStartsWith('Warning: Checked 307 records of 307 — ', (string) $job->message);
        $this->assertSame(['done' => 307, 'total' => 307, 'unit' => Job::UNIT_COUNT], $job->progress());
        $this->assertSame([], $this->heads());
        $this->assertCount(307, $this->results());
        $this->assertCount(1, $this->jobs()->recentOf($this->sourceId()));

        // Po kontrole se obě akce nabízejí znovu; počty v potvrzení jsou z kontroly.
        $this->assertTrue($check()->available(AreaStore::TABLE, $this->areaRecord(), $this->context()));
        $descriptor = $convert()->describe(AreaStore::TABLE, $this->areaRecord(), $this->context());
        $this->assertSame('Převést', $descriptor->label);
        $confirm = (string) $descriptor->toArray()['confirm'];
        $this->assertStringStartsWith('Ve zdroji dat vzniknou záznamy: ', $confirm);
        $this->assertStringEndsWith(' — k převodu 304, s nálezem 2. Převod běží na pozadí. Pokračovat?', $confirm);
    }

    public function testConvertActionCreatesTheDocumentsInTheBackground(): void
    {
        $this->prepareDocuments();
        $action = fn (): ConvertAreaAction => $this->convertAction($this->realSpawner());

        $result = $this->executeAction($action());
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame('Převod oblasti Doklady běží na pozadí. Průběh je ve stavovém řádku a na stránce Převod dat.', $result->message);
        $started = $this->lastJob();
        $this->assertSame([Job::KIND_RECORDS, Job::MODE_CONVERT, Job::ORIGIN_APP], [$started?->kind, $started->mode, $started->origin]);

        $job = $this->waitForJob($started->id);
        $this->assertStringStartsWith(self::WARNING_CONVERT, (string) $job->message);
        $this->assertSame(Job::PHASE_RECORDS, $job->phase);

        // Doklady založil a zaúčtoval jiný proces — s produkčním zapojením aplikátoru.
        $heads = $this->heads();
        $this->assertEqualsCanonicalizing(['R1', 'R2', 'R6', 'R7'], array_keys($heads));
        foreach ($heads as $key => $head) {
            $this->assertSame([40, 1], [(int) $head['docState'], (int) $head['accounting_state']], $key);
        }
        $log = (string) file_get_contents($this->dsPath . '/imports-jobs.log');
        $this->assertStringContainsString(self::WARNING_CONVERT, $log);
        $this->assertMatchesRegularExpression('/^\[\d\d:\d\d:\d\d\] 7 \/ 7$/m', $log);

        // Nálezy zůstaly — Převést se nabízí dál, další běh je přepíše.
        $this->assertTrue($action()->available(AreaStore::TABLE, $this->areaRecord(), $this->context()));
        $this->assertSame('Převést znovu', $action()->describe(AreaStore::TABLE, $this->areaRecord(), $this->context())->label);
    }

    public function testConvertAllStartsTheJobAndAFailedSpawnClosesIt(): void
    {
        $this->prepareDocuments();
        $source = $this->source();

        // Převést vše: tabulkové oblasti jsou hotové, zbývají doklady — úloha na pozadí.
        $all = $this->convertAllAction($this->recordingSpawner());
        $this->assertTrue($all->available(RawRegistry::SOURCES, $source, $this->context(RawRegistry::SOURCES)));
        $confirm = (string) $all->describe(RawRegistry::SOURCES, $source, $this->context(RawRegistry::SOURCES))->toArray()['confirm'];
        // Skupiny nesou název v jazyce uživatele.
        $this->assertStringContainsString('Doklady (Faktury přijaté 1, Faktury vydané 5, Účetní doklady 1 — k převodu 7, s nálezem 0)', $confirm);

        $result = $this->executeAction($this->convertAllAction($this->recordingSpawner()), $source, RawRegistry::SOURCES);
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertStringEndsWith('Převod oblasti Doklady běží na pozadí. Průběh je ve stavovém řádku a na stránce Převod dat.', $result->message);
        $job = $this->lastJob();
        $this->assertSame([Job::KIND_RECORDS, Job::MODE_CONVERT, self::AREA_DOCUMENTS, Job::STATE_RUNNING], [$job?->kind, $job->mode, $job->area, $job->state]);
        $this->assertSame(
            ["import-convert {$this->code} --area=documents --job={$job->id} --no-ansi"],
            $this->spawned(),
        );
        $this->assertSame([], $this->heads(), 'v požadavku se záznamy nepřevádějí');
        // Běží úloha — Převést vše se nenabízí.
        $this->assertFalse($this->convertAllAction($this->recordingSpawner())->available(RawRegistry::SOURCES, $source, $this->context(RawRegistry::SOURCES)));
        $this->jobs()->finish($job->id, Job::STATE_FAILED, message: 'test');

        // Proces se nespustil: úloha je uzavřená chybou a akce to řekne.
        $missing = new JobSpawner($this->dsPath . '/missing', ['true'], $this->dsPath . '/spawned.log');
        foreach ([$this->convertAction($missing), $this->checkAction($missing)] as $action) {
            try {
                $this->executeAction($action);
                $this->fail('akce se spouštěčem, který nic nespustí, měla selhat');
            } catch (RecordActionValidationException $e) {
                $this->assertSame(
                    [RecordActionValidationException::FORM => 'Úlohu na pozadí se nepodařilo spustit. Podrobnosti jsou v logu serveru.'],
                    $e->fieldErrors(),
                );
            }
            $failed = $this->lastJob();
            $this->assertSame([Job::STATE_FAILED, 'The background process could not be started.'], [$failed?->state, $failed->message]);
        }
        $this->assertNull($this->jobs()->runningOf($this->sourceId()));
    }

    // ── Přestavět z rozhodnutí ────────────────────────────────────────────────────────

    public function testRestartConvertsTheRecordsAsItsLastPhase(): void
    {
        $this->prepareDocuments();
        $this->assertSame(4, $this->runRecords()->created);

        // Reset: doklady i výsledky po záznamech jsou pryč (tabulka výsledků reset nepřežije).
        $this->dropDocuments();
        $this->db->deleteWhere(RecordStore::TABLE, '[source] = %i', $this->sourceId());
        $this->assertSame([], $this->heads());

        $this->sandboxConfig();
        MainConfigFile::patch($this->dsPath, static fn (array $raw): array => MainConfigPatcher::withOperatingMode($raw, OperatingMode::Conversion, '2026-12-27T10:00:00Z'));
        $config = new DataSourceConfig($this->dsPath);
        $sandboxPaths = new RawPaths($this->dsPath);
        $seen = [];
        $record = function (string $step) use (&$seen, $config, $sandboxPaths): void {
            $job = $this->jobs($config)->lastOf($this->sourceId());
            $seen[] = $step . ':' . ($job?->phase ?? '-') . ':' . (RawSourceLock::isHeldAt($sandboxPaths->lockFile($this->code)) ? 'locked' : 'free');
        };

        $command = new class ($config, $this->db, $this->refresher(), $this->converter(), $this->recordConverter(), $record, $this->dsPath . '/run') extends ImportRebuildCommand {
            public function __construct(
                DataSourceConfig $config,
                DataSourceConnection $db,
                private readonly MapRefresher $testRefresher,
                private readonly AreaConverter $testConverter,
                private readonly RecordConverter $testRecords,
                private readonly \Closure $record,
                private readonly string $runDir,
            ) {
                parent::__construct($config, $db);
            }

            protected function createReset(DataSourceConfig $config): DataSourceReset
            {
                return new DataSourceReset(RecordingResetConnection::create(['docs_core_heads'], null, static fn () => null), [], $config->getDataSourceDir());
            }

            protected function runUpgrade(OutputInterface $output): int
            {
                return Command::SUCCESS;
            }

            protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
            {
                return DataSourceUpgradeLock::forDataSource($dsDir, $this->runDir);
            }

            protected function lockTimeoutSeconds(): int
            {
                return 0;
            }

            protected function createMapRefresher(DataSourceConfig $config): MapRefresher
            {
                return $this->testRefresher;
            }

            protected function createConverter(DataSourceConfig $config, DataSourceConnection $db): AreaConverter
            {
                return $this->testConverter;
            }

            protected function createRecordConverter(DataSourceConfig $config, DataSourceConnection $db): RecordConverter
            {
                ($this->record)('records');
                return $this->testRecords;
            }

            protected function configureLogging(DataSourceConfig $config, string $context): void
            {
            }
        };
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));

        [$exit, $display] = $this->runCommand($command, ['code' => $this->code->code(), '--yes' => true]);
        $this->assertSame(Command::SUCCESS, $exit, $display);

        // Záznamy přišly na řadu po převodu oblastí, pod zámkem zdroje.
        $this->assertSame(['records:convert:locked'], $seen);
        $job = $this->jobs($config)->lastOf($this->sourceId());
        $this->assertSame([Job::KIND_REBUILD, Job::STATE_DONE, Job::PHASE_RECORDS], [$job?->kind, $job->state, $job->phase], (string) $job?->message);
        $this->assertNull($job->area);
        $this->assertStringContainsString(' Documents: ' . self::WARNING_CONVERT, (string) $job->message);
        $this->assertSame(['done' => 7, 'total' => 7, 'unit' => Job::UNIT_COUNT], $job->progress());
        $this->assertStringContainsString('Converting the records of the area documents...', $display);
        $this->assertStringContainsString('Rebuild complete.', $display);

        // Doklady stojí znovu — z rozhodnutí, jako po prvním převodu.
        $this->assertEqualsCanonicalizing(['R1', 'R2', 'R6', 'R7'], array_keys($this->heads()));
        $this->assertSame(
            ['R1' => 'converted', 'R2' => 'converted', 'R3' => 'skipped', 'R4' => 'blocked', 'R5' => 'unresolved', 'R6' => 'converted', 'R7' => 'converted'],
            $this->states(),
        );
    }
}
