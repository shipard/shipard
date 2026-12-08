<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Actions;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\CheckConnectionAction;
use Shipard\Module\Imports\Core\Actions\FetchSnapshotAction;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\TestTransport;
use Shipard\Tests\Fixtures\Module\Imports\Core\InMemoryJobsDb;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

/**
 * Akce **Načíst nový snímek** a **Ověřit spojení** (#185 D57, task U5):
 * kdy se nabízejí — spárovaný zdroj s použitelným párováním, nezamčený,
 * bez běžící úlohy — a kdy dialog nabídne jen přílohy. Celou cestu se
 * skutečným procesem na pozadí hlídá integrační `FetchJobTest`.
 */
class FetchActionsTest extends TestCase
{
    private const CODE = 'testSystem-a1';
    private const SOURCE_ID = 1;

    private string $dsDir;
    private InMemoryJobsDb $jobsDb;
    private \DateTimeImmutable $now;
    /** @var array<string, mixed>|null aktivní snímek zdroje */
    private ?array $activeSnapshot = null;
    private bool $spawnWorks = true;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 6);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));

        $this->dsDir = sys_get_temp_dir() . '/shpd_fetchactions_' . bin2hex(random_bytes(6));
        mkdir($this->dsDir . '/config', 0750, true);
        $this->pair(['transport' => TestTransport::TYPE, 'remote' => 'server']);

        $this->jobsDb = InMemoryJobsDb::create([self::SOURCE_ID => self::CODE]);
        $this->now = new \DateTimeImmutable('2026-12-01 10:00:00');
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 6) . '/modules']));
        RawPackageBuilder::removeDir($this->dsDir);
    }

    /** @param array<string, string>|null $pairing položka `importSources` zdroje; `null` = zdroj spárovaný není */
    private function pair(?array $pairing): void
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id' => 'abcd-efgh-ijkl-mnop',
            'name' => 'Test',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created' => '2026-01-01T00:00:00+00:00',
            'importSources' => $pairing === null ? new \stdClass() : [self::CODE => $pairing],
        ], JSON_THROW_ON_ERROR));
    }

    private function jobs(): JobLog
    {
        return new JobLog(
            $this->jobsDb,
            static fn (string $code): bool => false,
            fn (): \DateTimeImmutable => $this->now,
            static fn (callable $work): mixed => $work(),
        );
    }

    private function context(): RecordActionContext
    {
        // Evidence surové vrstvy: akce z ní čte jen aktivní snímek zdroje.
        $db = $this->createStub(DataSourceConnection::class);
        $db->method('fetchRow')->willReturnCallback(fn (): ?array => $this->activeSnapshot);

        return new RecordActionContext(
            RawRegistry::SOURCES,
            $db,
            null,
            new DataSourceConfig($this->dsDir),
            'en',
            userId: 7,
            isAdmin: true,
        );
    }

    /** @return array<string, mixed> řádek zdroje převodu */
    private function record(string $state = 'open'): array
    {
        return ['id' => self::SOURCE_ID, 'code' => self::CODE, 'source_kind' => 'testSystem', 'state' => $state];
    }

    private function fetchAction(?ImportConnectors $connectors = null): FetchSnapshotAction
    {
        return new class ($connectors ?? self::connectors(), $this->jobs(), $this->spawnWorks) extends FetchSnapshotAction {
            public function __construct(
                private readonly ImportConnectors $testConnectors,
                private readonly JobLog $testJobs,
                private readonly bool $spawnWorks,
            ) {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->testConnectors;
            }

            protected function transports(RecordActionContext $context): ImportTransports
            {
                return new ImportTransports([TestTransport::TYPE => new TestTransport()]);
            }

            protected function jobs(RecordActionContext $context): JobLog
            {
                return $this->testJobs;
            }

            protected function spawner(string $dataSourceDir): JobSpawner
            {
                // `true` místo `shpd-ds`; v adresáři, který není, proces spustit nejde.
                return new JobSpawner($this->spawnWorks ? $dataSourceDir : $dataSourceDir . '/missing', ['true'], '/dev/null');
            }
        };
    }

    private function checkAction(): CheckConnectionAction
    {
        return new class ($this->jobs()) extends CheckConnectionAction {
            public function __construct(private readonly JobLog $testJobs)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
            }

            protected function transports(RecordActionContext $context): ImportTransports
            {
                return new ImportTransports([TestTransport::TYPE => new TestTransport()]);
            }

            protected function jobs(RecordActionContext $context): JobLog
            {
                return $this->testJobs;
            }
        };
    }

    private static function connectors(): ImportConnectors
    {
        return new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
    }

    /** @return list<RecordAction> */
    private function both(): array
    {
        return [$this->fetchAction(), $this->checkAction()];
    }

    // ── Dostupnost ─────────────────────────────────────────────────────────

    public function testPairedOpenSourceOffersBothActions(): void
    {
        foreach ($this->both() as $action) {
            $this->assertTrue($action->available(RawRegistry::SOURCES, $this->record(), $this->context()), $action::class);
        }
    }

    public function testUnpairedSourceOffersNeither(): void
    {
        $this->pair(null);
        foreach ($this->both() as $action) {
            $this->assertFalse($action->available(RawRegistry::SOURCES, $this->record(), $this->context()), $action::class);
        }
    }

    public function testUnusablePairingOffersNeither(): void
    {
        // Přenos, který konektor nenabízí, a nastavení, které přenos odmítne.
        foreach ([
            ['transport' => 'carrierPigeon', 'remote' => 'server'],
            ['transport' => TestTransport::TYPE, 'remote' => 'NOT lower-case'],
            ['remote' => 'server'],
        ] as $pairing) {
            $this->pair($pairing);
            foreach ($this->both() as $action) {
                $this->assertFalse($action->available(RawRegistry::SOURCES, $this->record(), $this->context()), json_encode($pairing) . ' ' . $action::class);
            }
        }

        // Druh zdroje bez konektoru ve zdroji dat.
        $this->pair(['transport' => TestTransport::TYPE, 'remote' => 'server']);
        $this->assertFalse($this->fetchAction(new ImportConnectors([]))->available(RawRegistry::SOURCES, $this->record(), $this->context()));
    }

    public function testLockedSourceOffersNeither(): void
    {
        foreach ($this->both() as $action) {
            $this->assertFalse($action->available(RawRegistry::SOURCES, $this->record('locked'), $this->context()), $action::class);
        }
    }

    public function testDataSourceWithoutTheJobTableOffersNeither(): void
    {
        $this->jobsDb->tableExists = false;
        foreach ($this->both() as $action) {
            $this->assertFalse($action->available(RawRegistry::SOURCES, $this->record(), $this->context()), $action::class);
        }
    }

    public function testRunningJobHidesTheFetchButNotTheCheck(): void
    {
        $job = $this->jobs()->start(Job::KIND_FETCH, self::SOURCE_ID, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 7);

        $this->assertFalse($this->fetchAction()->available(RawRegistry::SOURCES, $this->record(), $this->context()));
        $this->assertTrue($this->checkAction()->available(RawRegistry::SOURCES, $this->record(), $this->context()));

        // Přerušená úloha (nikdo ji nepřevzal) nové načtení neblokuje.
        $this->now = $this->now->modify('+' . (Job::START_GRACE_SECONDS + 1) . ' seconds');
        $this->assertTrue($this->fetchAction()->available(RawRegistry::SOURCES, $this->record(), $this->context()));

        $this->jobs()->finish($job->id, Job::STATE_FAILED);
        $this->assertTrue($this->fetchAction()->available(RawRegistry::SOURCES, $this->record(), $this->context()));
    }

    // ── Dialog ─────────────────────────────────────────────────────────────

    /** @return list<string|int> hodnoty nabídky pole `mode` */
    private function modes(RecordActionDescriptor $descriptor): array
    {
        $field = $descriptor->fields()[0];
        $this->assertSame(FetchSnapshotAction::FIELD_MODE, $field->id);
        return array_column($field->toArray()['options'], 'value');
    }

    public function testWithoutASnapshotTheDialogOffersOnlyTheWholeSnapshot(): void
    {
        $descriptor = $this->fetchAction()->describe(RawRegistry::SOURCES, $this->record(), $this->context());

        $this->assertSame('Fetch a new snapshot', $descriptor->label);
        $this->assertSame(RecordActionDescriptor::PRIMARY, $descriptor->variant, 'načtení snímku je další krok');
        $this->assertSame([Job::MODE_SNAPSHOT], $this->modes($descriptor));
        $this->assertSame('notice', $descriptor->fields()[1]->toArray()['type']);
        $this->assertStringContainsString('runs in the background', (string) $descriptor->fields()[1]->toArray()['text']);
    }

    public function testAttachmentsOnlyIsOfferedJustWithAnActiveSnapshotThatListsThem(): void
    {
        // Aktivní snímek bez seznamu příloh.
        $this->activeSnapshot = ['id' => 5, 'att_state' => 'none', 'att_files' => 0];
        $descriptor = $this->fetchAction()->describe(RawRegistry::SOURCES, $this->record(), $this->context());
        $this->assertSame(RecordActionDescriptor::SECONDARY, $descriptor->variant);
        $this->assertSame([Job::MODE_SNAPSHOT], $this->modes($descriptor));

        foreach (['unchecked', 'incomplete', 'complete'] as $attState) {
            $this->activeSnapshot = ['id' => 5, 'att_state' => $attState, 'att_files' => 3];
            $descriptor = $this->fetchAction()->describe(RawRegistry::SOURCES, $this->record(), $this->context());
            $this->assertSame([Job::MODE_SNAPSHOT, Job::MODE_ATTACHMENTS], $this->modes($descriptor), $attState);
        }
    }

    // ── Provedení ──────────────────────────────────────────────────────────

    private function runAction(FetchSnapshotAction $action, string $mode, string $state = 'open'): string
    {
        return $action->execute(
            RawRegistry::SOURCES,
            $this->record($state),
            new RecordActionInput([FetchSnapshotAction::FIELD_MODE => $mode]),
            $this->context(),
        )->message;
    }

    public function testExecuteStartsTheJobAndSpawnsTheProcess(): void
    {
        $message = $this->runAction($this->fetchAction(), Job::MODE_SNAPSHOT);
        $this->assertStringContainsString('fetched in the background', $message);

        $job = $this->jobs()->lastOf(self::SOURCE_ID);
        $this->assertSame(Job::STATE_RUNNING, $job?->state);
        $this->assertSame(Job::ORIGIN_APP, $job->origin);
        $this->assertSame(7, $job->user);
        $this->assertSame(Job::MODE_SNAPSHOT, $job->mode);
        $this->assertNull($job->takenAt, 'úlohu převezme až proces');

        // Druhé spuštění během běhu se odmítne a nic dalšího nezaloží.
        try {
            $this->runAction($this->fetchAction(), Job::MODE_SNAPSHOT);
            $this->fail('expected RecordActionValidationException');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(
                [RecordActionValidationException::FORM => 'A job is already running for this source.'],
                $e->fieldErrors(),
            );
        }
        $this->assertCount(1, $this->jobs()->recentOf(self::SOURCE_ID));
    }

    public function testAttachmentsOnlyNeedsAnActiveSnapshotWithTheList(): void
    {
        try {
            $this->runAction($this->fetchAction(), Job::MODE_ATTACHMENTS);
            $this->fail('expected RecordActionValidationException');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([FetchSnapshotAction::FIELD_MODE], array_keys($e->fieldErrors()));
        }
        $this->assertNull($this->jobs()->lastOf(self::SOURCE_ID));

        $this->activeSnapshot = ['id' => 5, 'att_state' => 'incomplete', 'att_files' => 3];
        $this->runAction($this->fetchAction(), Job::MODE_ATTACHMENTS);
        $this->assertSame(Job::MODE_ATTACHMENTS, $this->jobs()->lastOf(self::SOURCE_ID)?->mode);
    }

    public function testConditionsAreCheckedAgainOnExecute(): void
    {
        // Zdroj mezitím někdo zamkl.
        try {
            $this->runAction($this->fetchAction(), Job::MODE_SNAPSHOT, 'locked');
            $this->fail('expected RecordActionValidationException');
        } catch (RecordActionValidationException $e) {
            $this->assertStringContainsString('cannot be fetched now', $e->fieldErrors()[RecordActionValidationException::FORM]);
        }
        $this->assertNull($this->jobs()->lastOf(self::SOURCE_ID));
    }

    public function testFailedSpawnClosesTheJobAndReportsAnError(): void
    {
        $this->spawnWorks = false;
        try {
            $this->runAction($this->fetchAction(), Job::MODE_SNAPSHOT);
            $this->fail('expected RecordActionValidationException');
        } catch (RecordActionValidationException $e) {
            $this->assertStringContainsString('could not be started', $e->fieldErrors()[RecordActionValidationException::FORM]);
        }

        $job = $this->jobs()->lastOf(self::SOURCE_ID);
        $this->assertSame(Job::STATE_FAILED, $job?->state);
        $this->assertSame('The background process could not be started.', $job->message);
        // Selhaná úloha nové načtení neblokuje.
        $this->assertTrue($this->fetchAction()->available(RawRegistry::SOURCES, $this->record(), $this->context()));
    }

    public function testSpawnerBuildsTheCommandOfTheConsole(): void
    {
        $log = $this->dsDir . '/spawn.log';
        $spawner = new JobSpawner($this->dsDir, ['sh', '-c', 'echo "$PWD|$*"', 'shpd-ds'], $log);

        $this->assertTrue($spawner->spawnFetch(SourceCode::parse(self::CODE), 12, false));
        $this->assertTrue($spawner->spawnFetch(SourceCode::parse(self::CODE), 13, true));
        $this->assertTrue($spawner->spawnRebuild(SourceCode::parse(self::CODE), 15));
        $this->assertTrue($spawner->spawnRecords(SourceCode::parse(self::CODE), 16, 'documents', false));
        $this->assertTrue($spawner->spawnRecords(SourceCode::parse(self::CODE), 17, 'documents', true));
        $this->assertTrue($spawner->spawnStartOver(SourceCode::parse(self::CODE), 18));

        // Proces je odpojený — výpis dorazí za okamžik.
        $deadline = microtime(true) + 5.0;
        do {
            usleep(50_000);
            $lines = array_filter(explode("\n", (string) @file_get_contents($log)));
        } while (count($lines) < 6 && microtime(true) < $deadline);
        sort($lines);

        $dir = (string) realpath($this->dsDir);
        $this->assertSame([
            "{$dir}|import-convert " . self::CODE . ' --area=documents --job=16 --no-ansi',
            "{$dir}|import-convert " . self::CODE . ' --area=documents --job=17 --dry-run --no-ansi',
            "{$dir}|import-rebuild " . self::CODE . ' --job=15 --no-ansi',
            "{$dir}|import-start-over " . self::CODE . ' --job=18 --no-ansi',
            "{$dir}|raw-fetch " . self::CODE . ' --job=12 --no-ansi',
            "{$dir}|raw-fetch " . self::CODE . ' --job=13 --att --no-ansi',
        ], array_values($lines));

        // Příkaz, který nejde spustit, je provozní stav, ne výjimka.
        $this->assertFalse((new JobSpawner($this->dsDir . '/missing', ['true'], $log))->spawnFetch(SourceCode::parse(self::CODE), 14, false));
    }
}
