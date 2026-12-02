<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Module\Imports\Core\Actions\CheckConnectionAction;
use Shipard\Module\Imports\Core\Actions\FetchSnapshotAction;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Status\ImportJobsStatusProvider;
use Shipard\Module\Imports\Core\Transport\ImportTransport;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\Ssh\SshGatewayTransport;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Načtení snímku z aplikace jako úloha na pozadí (#185 D57–D59, D62, task
 * U2, U5): akce záznamu založí úlohu a pustí **skutečný odpojený proces**
 * `raw-fetch --job=<id>` (šev spouštěče: `tests/Fixtures/raw/raw-fetch-job.php`
 * místo `shpd-ds`, kvůli konektoru z fixtur a obalu místo `ssh`). Test čeká
 * na konec úlohy v evidenci — tak, jak ji vidí aplikace.
 */
class FetchJobTest extends RawGatewayTestCase
{
    private const RUNNER = __DIR__ . '/../../Fixtures/raw/raw-fetch-job.php';

    private int $sourceId;
    private ?string $pidFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sourceId = $this->registerInTheRegistry();
    }

    protected function onTearDown(): void
    {
        // Proces, který test nechal čekat, po sobě nenechávat.
        if ($this->pidFile !== null && is_file($this->pidFile)) {
            $pid = (int) file_get_contents($this->pidFile);
            if ($pid > 0) {
                @posix_kill($pid, 9);
            }
        }
        parent::onTearDown();
    }

    // ── Příprava ───────────────────────────────────────────────────────────

    /** @param array<string, string> $extra `hangAt`, `pidFile` */
    private function spawner(array $extra = []): JobSpawner
    {
        $params = $this->work . '/job-params.json';
        file_put_contents($params, json_encode([
            'dsPath' => $this->dsPath,
            'realDsPath' => $this->realDsPath,
            'identityDir' => $this->identity->dir(),
            'wrapper' => $this->wrapper,
        ] + $extra, JSON_THROW_ON_ERROR));

        return new JobSpawner($this->dsPath, [PHP_BINARY, (string) realpath(self::RUNNER), $params], $this->work . '/imports-jobs.log');
    }

    /** @param array<string, string> $runnerParams */
    private function fetchAction(array $runnerParams = []): FetchSnapshotAction
    {
        return new class ($this->transport(), $this->spawner($runnerParams)) extends FetchSnapshotAction {
            public function __construct(
                private readonly ImportTransport $testTransport,
                private readonly JobSpawner $testSpawner,
            ) {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
            }

            protected function transports(RecordActionContext $context): ImportTransports
            {
                return new ImportTransports([SshGatewayTransport::TYPE => $this->testTransport]);
            }

            protected function spawner(string $dataSourceDir): JobSpawner
            {
                return $this->testSpawner;
            }
        };
    }

    private function checkAction(): CheckConnectionAction
    {
        return new class ($this->transport()) extends CheckConnectionAction {
            public function __construct(private readonly ImportTransport $testTransport)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
            }

            protected function transports(RecordActionContext $context): ImportTransports
            {
                return new ImportTransports([SshGatewayTransport::TYPE => $this->testTransport]);
            }
        };
    }

    private function context(): RecordActionContext
    {
        return new RecordActionContext(RawRegistry::SOURCES, $this->db, null, $this->sandbox, 'en', userId: 1, isAdmin: true);
    }

    /**
     * Akce běží jako v requestu PHP-FPM — **bez `PATH`** (`clear_env`, #185
     * D64). Odpojený proces úlohy si systémový `PATH` nese sám; s `PATH`
     * konzole by test chybějící klient databáze v úloze neodhalil.
     */
    private function execute(RecordAction $action, string $mode = Job::MODE_SNAPSHOT): RecordActionResult
    {
        $path = getenv('PATH', true);
        putenv('PATH');
        try {
            return $action->execute(
                RawRegistry::SOURCES,
                $this->sourceRow($this->code),
                new RecordActionInput([FetchSnapshotAction::FIELD_MODE => $mode]),
                $this->context(),
            );
        } finally {
            if ($path !== false) {
                putenv('PATH=' . $path);
            }
        }
    }

    private function available(RecordAction $action): bool
    {
        return $action->available(RawRegistry::SOURCES, $this->sourceRow($this->code), $this->context());
    }

    /** Počká, až poslední úloha zdroje skončí — jak ji vidí evidence. */
    private function waitForTheJob(float $timeout = 180.0): Job
    {
        $jobs = $this->jobs();
        $deadline = microtime(true) + $timeout;
        do {
            $job = $jobs->lastOf($this->sourceId);
            if ($job !== null && $job->state !== Job::STATE_RUNNING) {
                // Proces zámek uvolňuje hned po zápisu výsledku.
                $this->waitUntil(fn (): bool => !RawSourceLock::isHeldAt($this->paths->lockFile($this->code)), 10.0, 'zámek zdroje po konci úlohy');
                return $job;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        $this->fail('Úloha na pozadí neskončila: ' . (string) @file_get_contents($this->work . '/imports-jobs.log'));
    }

    private function waitUntil(\Closure $condition, float $timeout, string $what): void
    {
        $deadline = microtime(true) + $timeout;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                $this->fail("Nedočkal jsem se: {$what}. " . (string) @file_get_contents($this->work . '/imports-jobs.log'));
            }
            usleep(50_000);
        }
    }

    /** Evidence úloh s hodinami posunutými za lhůtu na start procesu. */
    private function jobsAfterTheGracePeriod(): JobLog
    {
        return new JobLog(
            $this->db,
            fn (string $code): bool => RawSourceLock::isHeldAt($this->paths->lockFile(SourceCode::parse($code))),
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('+1 hour'),
        );
    }

    // ── Testy ──────────────────────────────────────────────────────────────

    public function testActionStartsABackgroundJobThatLoadsTheSnapshot(): void
    {
        $action = $this->fetchAction();
        $this->assertTrue($this->available($action));
        $described = $action->describe(RawRegistry::SOURCES, $this->sourceRow($this->code), $this->context());
        $this->assertSame(RecordActionDescriptor::PRIMARY, $described->variant);

        $result = $this->execute($action);
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertStringContainsString('fetched in the background', $result->message);

        // Úloha běží: akce se nenabízí a druhé spuštění se odmítne.
        $started = $this->jobs()->lastOf($this->sourceId);
        $this->assertSame(Job::ORIGIN_APP, $started?->origin);
        $this->assertSame(1, $started->user);
        $this->assertFalse($this->available($action));
        try {
            $this->execute($action);
            $this->fail('druhá akce během běhu měla být odmítnuta');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([RecordActionValidationException::FORM => 'A job is already running for this source.'], $e->fieldErrors());
        }
        $this->assertCount(1, $this->jobs()->recentOf($this->sourceId));

        $job = $this->waitForTheJob();
        $log = (string) file_get_contents($this->work . '/imports-jobs.log');
        $this->assertSame(Job::STATE_DONE, $job->state, (string) $job->message . "\n" . $log);
        $this->assertSame($started->id, $job->id);
        $this->assertNotNull($job->takenAt);
        $this->assertNotNull($job->finishedAt);
        $this->assertSame(Job::PHASE_MAPS, $job->phase);

        // Snímek je aktivní, přílohy kompletní a mapy obnovené — bez konzole.
        $snapshot = $this->activeSnapshot($this->code);
        $this->assertSame((int) $snapshot['id'], $job->snapshot);
        $this->assertSame('complete', $snapshot['att_state']);
        $this->assertSame('complete', $job->attState);
        $this->assertSame(['2026/01/invoice.pdf', '2026/01/scan s mezerou.jpg', 'note.txt'], $this->localAttachments());
        $maps = (new MapStore($this->db))->mapsOf($this->sourceId);
        $this->assertCount(1, $maps);
        $this->assertGreaterThanOrEqual(strtotime((string) $snapshot['loaded_at']), strtotime((string) $maps[0]['refreshed_at']));
        $this->assertNoLocalPackage();
        $this->assertSame([], $this->remotePackages());

        // Výpis procesu skončil v souboru vedle logu.
        $this->assertStringContainsString("of {$this->code} is active", $log);
        $this->assertStringContainsString('Maps refreshed: 1', $log);

        // Po konci úlohy se akce nabízí znovu — už i s volbou „jen přílohy“.
        $this->assertTrue($this->available($action));
        $described = $action->describe(RawRegistry::SOURCES, $this->sourceRow($this->code), $this->context());
        $this->assertSame(RecordActionDescriptor::SECONDARY, $described->variant);
        $this->assertSame(
            [Job::MODE_SNAPSHOT, Job::MODE_ATTACHMENTS],
            array_column($described->fields()[0]->toArray()['options'], 'value'),
        );

        file_put_contents($this->sourceAtt . '/2026/01/new.pdf', 'new');
        $this->execute($action, Job::MODE_ATTACHMENTS);
        $second = $this->waitForTheJob();
        $this->assertGreaterThan($job->id, $second->id);
        $this->assertSame(Job::MODE_ATTACHMENTS, $second->mode);
        $this->assertSame(Job::STATE_DONE, $second->state, (string) $second->message);
        $this->assertSame((int) $snapshot['id'], $second->snapshot, '„jen přílohy“ snímek nemění');
        // Nový soubor ve zdroji v seznamu snímku není — stáhne se, ale úplnost se počítá proti seznamu.
        $this->assertContains('2026/01/new.pdf', $this->localAttachments());
        $this->assertSame('complete', $second->attState);
    }

    public function testFailedTransferFailsTheJobAndKeepsThePreviousSnapshot(): void
    {
        $action = $this->fetchAction();
        $this->execute($action);
        $this->assertSame(Job::STATE_DONE, $this->waitForTheJob()->state);
        $before = $this->activeSnapshot($this->code);

        $this->gateway('deny', $this->code->code(), self::CLIENT);
        $this->execute($action);
        $job = $this->waitForTheJob();

        $this->assertSame(Job::STATE_FAILED, $job->state);
        $this->assertStringContainsString("source {$this->code} is not allowed on 'test-remote'", (string) $job->message);
        $this->assertStringContainsString('Error: The transport', (string) $job->outputTail);
        $this->assertNull($job->snapshot);
        $this->assertSame(Job::PHASE_CHECK, $job->phase);
        $this->assertSame((int) $before['id'], (int) $this->activeSnapshot($this->code)['id'], 'předchozí snímek zůstává');

        // Selhaná úloha další pokus neblokuje.
        $this->assertTrue($this->available($action));
    }

    public function testKilledProcessLeavesAnInterruptedJob(): void
    {
        $pidFile = $this->pidFile = $this->work . '/job.pid';
        $this->execute($this->fetchAction(['hangAt' => 'package', 'pidFile' => $pidFile]));
        $this->waitUntil(static fn (): bool => is_file($pidFile) && (int) file_get_contents($pidFile) > 0, 60.0, 'proces úlohy ve fázi balíku');
        $pid = (int) file_get_contents($pidFile);

        // Proces žije a drží zámek zdroje: úloha běží i dlouho po lhůtě.
        $later = $this->jobsAfterTheGracePeriod();
        $running = $later->lastOf($this->sourceId);
        $this->assertNotNull($running?->takenAt);
        $this->assertSame(Job::PHASE_PACKAGE, $running->phase);
        $this->assertSame(Job::STATE_RUNNING, $later->effectiveState($running));
        $this->assertSame($running->id, $later->runningOf($this->sourceId)?->id);

        // Stavový řádek ji ukazuje správci — a jen jemu (D60).
        $statusItems = fn (bool $isAdmin): array => (new ImportJobsStatusProvider())->collect(new StatusContext(
            $this->db,
            null,
            $this->sandbox,
            null,
            'en',
            userId: 1,
            isAdmin: $isAdmin,
            tables: $this->tables,
        ));
        $items = $statusItems(true);
        $this->assertCount(1, $items);
        $this->assertSame([ImportJobsStatusProvider::ITEM_ID, StatusItem::GROUP_JOBS, 'Fetching a snapshot'], [$items[0]->id, $items[0]->group, $items[0]->label]);
        $this->assertStringContainsString("Source {$this->code} — package.", $items[0]->text);
        $this->assertSame($this->sourceId, $items[0]->actions[0]['target']['recordId']);
        $this->assertSame([], $statusItems(false));

        $this->assertTrue(posix_kill($pid, 9));
        $this->waitUntil(fn (): bool => !RawSourceLock::isHeldAt($this->paths->lockFile($this->code)), 30.0, 'uvolnění zámku po zabití procesu');

        // Řádek zůstal `running`, ale nikdo ho nedělá — Přerušeno se odvodí.
        $killed = $later->get($running->id);
        $this->assertSame(Job::STATE_RUNNING, $killed?->state);
        $this->assertNull($killed->finishedAt);
        $this->assertSame(Job::STATE_INTERRUPTED, $later->effectiveState($killed));
        $this->assertNull($later->runningOf($this->sourceId));
        $this->assertSame([], array_filter($later->runningAll(), fn (Job $job): bool => $job->sourceId === $this->sourceId));

        // Přerušená úloha nové nepřekáží.
        $next = $later->start(Job::KIND_FETCH, $this->sourceId, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 1);
        $this->assertGreaterThan($killed->id, $next->id);
        $later->finish($next->id, Job::STATE_FAILED, message: 'test');
    }

    public function testCheckConnectionReportsTheGatewayAndRecordsNothing(): void
    {
        $action = $this->checkAction();
        $this->assertTrue($this->available($action));

        $result = $this->execute($action);
        $this->assertSame(RecordActionResult::INFO, $result->level);
        $this->assertStringContainsString('The connection to the source works.', $result->message);
        $this->assertStringContainsString("Gateway on 'test-remote': version " . SshGatewayTransport::SHIPPED_GATEWAY . ", this server is its client 'shpd-test'", $result->message);

        // Zdroj, který brána klientovi nepovoluje.
        $this->gateway('deny', $this->code->code(), self::CLIENT);
        try {
            $this->execute($action);
            $this->fail('odmítnutý zdroj měl kontrolu spojení shodit');
        } catch (RecordActionValidationException $e) {
            $message = $e->fieldErrors()[RecordActionValidationException::FORM];
            $this->assertStringStartsWith('The connection to the source could not be verified:', $message);
            $this->assertStringContainsString("source {$this->code} is not allowed on 'test-remote'", $message);
        }

        // Kontrola nic nezakládá: žádná úloha, žádný snímek, nic na zdroji.
        $this->assertSame([], $this->jobs()->recentOf($this->sourceId));
        $this->assertNull($this->registry->activeSnapshot($this->sourceId));
        $this->assertSame([], $this->remotePackages());
        $this->assertDirectoryDoesNotExist($this->dsPath . '/tmp');
    }
}
