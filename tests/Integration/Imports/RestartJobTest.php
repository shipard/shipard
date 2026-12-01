<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\RestartAction;
use Shipard\Module\Imports\Core\Command\ImportRestartCommand;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Tests\Fixtures\Module\Imports\Core\RecordingResetConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Začít znovu jako úloha převodu (#185 D72, task U6): příkaz `import-restart`
 * převezme nebo založí úlohu, drží zámek zdroje a projde fázemi reset →
 * upgrade → mapy.
 *
 * **Skutečný reset tu neběží** — smazal by sdílený zdroj dat testů. Příkaz
 * dostává švem `DataSourceReset` nad falešnou databází
 * ({@see RecordingResetConnection}) a `ds-upgrade` jen zaznamená; evidence
 * úloh, zámky a obnova map jsou skutečné.
 */
class RestartJobTest extends ImportMapsTestCase
{
    private const RUNNER = __DIR__ . '/../../Fixtures/raw/import-restart-job.php';

    private int $sourceId;
    private RawPaths $sandboxPaths;

    /** @var list<string> pořadí kroků s fází úlohy, jak ji v tu chvíli vidí evidence */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->tables[JobLog::TABLE])) {
            $this->markTestSkipped('Zdroj dat nemá evidenci úloh převodu — spusť ds-upgrade.');
        }
        $this->sandboxPaths = new RawPaths($this->dsPath);
        $this->sourceId = (int) $this->registry->createSource($this->code, null)['id'];
    }

    // ── Příprava ───────────────────────────────────────────────────────────

    /** Konfigurace nad dočasným adresářem testu, v režimu převodu nebo mimo něj. */
    private function config(bool $conversion = true): DataSourceConfig
    {
        $this->sandboxConfig();
        MainConfigFile::patch($this->dsPath, static fn (array $raw): array => MainConfigPatcher::withConversion($raw, $conversion));
        return new DataSourceConfig($this->dsPath);
    }

    private function jobs(DataSourceConfig $config): JobLog
    {
        return JobLog::forDataSource($this->db, $config);
    }

    private function lockHeld(): bool
    {
        return RawSourceLock::isHeldAt($this->sandboxPaths->lockFile($this->code));
    }

    /**
     * Příkaz s falešným resetem a upgradem. Každý krok si zapíše, v jaké
     * fázi úloha podle evidence právě je a jestli proces drží zámek zdroje.
     *
     * @param string|null $resetFails zpráva chyby při mazání tabulek
     * @param MapRefresher|\Throwable|null $refresher obnova map; výjimka = obnova selže
     */
    private function command(
        DataSourceConfig $config,
        ?string $resetFails = null,
        int $upgradeExit = Command::SUCCESS,
        MapRefresher|\Throwable|null $refresher = null,
    ): ImportRestartCommand {
        $record = function (string $step) use ($config): void {
            $job = $this->jobs($config)->lastOf($this->sourceId);
            $this->events[] = $step . ':' . ($job?->phase ?? '-') . ':' . ($this->lockHeld() ? 'locked' : 'free');
        };
        $resetDb = RecordingResetConnection::create(
            ['docs_core_heads', 'base_persons_persons'],
            $resetFails,
            static fn () => $record('reset'),
        );
        $refresher ??= $this->refresher();
        $runDir = $this->dsPath . '/run';

        $command = new class ($config, $this->db, $resetDb, $upgradeExit, $refresher, $record, $runDir) extends ImportRestartCommand {
            public function __construct(
                DataSourceConfig $config,
                DataSourceConnection $db,
                public readonly RecordingResetConnection $resetDb,
                private readonly int $upgradeExit,
                private readonly MapRefresher|\Throwable $testRefresher,
                private readonly \Closure $record,
                private readonly string $runDir,
            ) {
                parent::__construct($config, $db);
            }

            protected function createReset(DataSourceConfig $config): DataSourceReset
            {
                return new DataSourceReset($this->resetDb, [], $config->getDataSourceDir());
            }

            protected function runUpgrade(OutputInterface $output): int
            {
                ($this->record)('upgrade');
                $output->writeln($this->upgradeExit === Command::SUCCESS ? 'Upgrade complete.' : 'Upgrade step exploded.');
                return $this->upgradeExit;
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
                ($this->record)('maps');
                if ($this->testRefresher instanceof \Throwable) {
                    throw $this->testRefresher;
                }
                return $this->testRefresher;
            }

            protected function configureLogging(DataSourceConfig $config, string $context): void
            {
            }
        };
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));
        return $command;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $inputs odpovědi na dotaz
     * @return array{int, string}
     */
    private function restart(ImportRestartCommand $command, array $options = ['--yes' => true], array $inputs = []): array
    {
        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $exit = $tester->execute(['code' => $this->code->code()] + $options);
        return [$exit, $tester->getDisplay()];
    }

    /** @return list<mixed> `refreshed_at` map zdroje */
    private function refreshedAt(): array
    {
        return array_column($this->store->mapsOf($this->sourceId), 'refreshed_at');
    }

    // ── Testy ──────────────────────────────────────────────────────────────

    public function testConsoleRunGoesThroughThePhasesUnderTheSourceLock(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $config = $this->config();
        $command = $this->command($config);

        [$exit, $display] = $this->restart($command);
        $this->assertSame(Command::SUCCESS, $exit, $display);

        // Pořadí fází, jak je vidí evidence, a zámek zdroje po celý běh.
        $this->assertSame(['reset:reset:locked', 'upgrade:upgrade:locked', 'maps:maps:locked'], $this->events);
        $this->assertFalse($this->lockHeld(), 'zámek zdroje se po zápisu výsledku uvolní');
        $this->assertFalse(DataSourceUpgradeLock::forDataSource($this->dsPath, $this->dsPath . '/run')->isHeld());

        $this->assertSame(['DROP TABLE IF EXISTS `base_persons_persons`, `docs_core_heads`'], $command->resetDb->executed);

        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame(Job::KIND_RESTART, $job?->kind);
        $this->assertSame(Job::MODE_ALL, $job->mode);
        $this->assertSame(Job::ORIGIN_CLI, $job->origin);
        $this->assertSame(Job::STATE_DONE, $job->state, (string) $job->message);
        $this->assertNotNull($job->takenAt);
        $this->assertNotNull($job->finishedAt);
        $this->assertSame(Job::PHASE_MAPS, $job->phase);
        $this->assertStringStartsWith('Dropped 2 table(s). Maps refreshed: ', (string) $job->message);
        $this->assertNull($job->snapshot);

        // Mapy prošly obnovou znovu — po resetu byly označené jako neaktuální.
        $this->assertNotSame([], $this->refreshedAt());
        $this->assertNotContains(null, $this->refreshedAt());

        $this->assertStringContainsString("Start over from import source {$this->code}:", $display);
        $this->assertStringContainsString('drops 2 table(s)', $display);
        $this->assertStringContainsString('Start over complete.', $display);
    }

    public function testJobCreatedByTheApplicationIsTakenOverOnlyOnce(): void
    {
        $config = $this->config();
        $started = $this->jobs($config)->start(Job::KIND_RESTART, $this->sourceId, Job::MODE_ALL, Job::ORIGIN_APP, user: 1);

        // S --job se příkaz neptá — potvrdil dialog akce.
        [$exit, $display] = $this->restart($this->command($config), ['--job' => (string) $started->id]);
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringNotContainsString('[y/N]', $display);

        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame($started->id, $job?->id);
        $this->assertSame(Job::ORIGIN_APP, $job->origin);
        $this->assertSame(1, $job->user);
        $this->assertSame(Job::STATE_DONE, $job->state);
        // Zdroj bez snímku: mapy se přeskočí s poznámkou.
        $this->assertStringContainsString('The maps were not refreshed: the source has no active snapshot.', (string) $job->message);

        // Hotovou úlohu druhý proces nepřevezme a nic nesmaže.
        $second = $this->command($config);
        [$exit, $display] = $this->restart($second, ['--job' => (string) $started->id]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString("Cannot take over job {$started->id}", $display);
        $this->assertSame([], $second->resetDb->executed);
        $this->assertCount(1, $this->jobs($config)->recentOf($this->sourceId));
    }

    public function testFailureWhileDeletingFailsTheJobAndSkipsTheRest(): void
    {
        $config = $this->config();

        [$exit, $display] = $this->restart($this->command($config, resetFails: 'table is locked'));
        $this->assertSame(Command::FAILURE, $exit);

        $this->assertSame(['reset:reset:locked'], $this->events, 'upgrade ani mapy po chybě neběží');
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame(Job::STATE_FAILED, $job?->state);
        $this->assertSame(Job::PHASE_RESET, $job->phase);
        $this->assertStringContainsString('Deleting the data failed: table is locked', (string) $job->message);
        $this->assertStringContainsString('The data source may be incomplete — run Start over again, or shpd-ds ds-upgrade.', (string) $job->message);
        $this->assertStringContainsString('Error: Deleting the data failed', (string) $job->outputTail);
        $this->assertFalse($this->lockHeld());
        $this->assertFalse(DataSourceUpgradeLock::forDataSource($this->dsPath, $this->dsPath . '/run')->isHeld());
        $this->assertStringContainsString('Deleting the data failed', $display);
    }

    public function testFailedUpgradeFailsTheJobAndLeavesTheMapsStale(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $config = $this->config();

        [$exit] = $this->restart($this->command($config, upgradeExit: Command::FAILURE));
        $this->assertSame(Command::FAILURE, $exit);

        $this->assertSame(['reset:reset:locked', 'upgrade:upgrade:locked'], $this->events);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame(Job::STATE_FAILED, $job?->state);
        $this->assertSame(Job::PHASE_UPGRADE, $job->phase);
        $this->assertStringContainsString('ds-upgrade failed after the data were deleted.', (string) $job->message);
        $this->assertStringContainsString('Upgrade step exploded.', (string) $job->outputTail);
        // Data jsou pryč a mapy obnovou neprošly — zůstávají neaktuální.
        $this->assertSame([null], array_values(array_unique($this->refreshedAt())));
    }

    public function testFailedMapRefreshStillFinishesTheJobWithAWarning(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $config = $this->config();

        [$exit, $display] = $this->restart($this->command($config, refresher: new \RuntimeException('connector exploded')));
        $this->assertSame(Command::SUCCESS, $exit, $display);

        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame(Job::STATE_DONE, $job?->state);
        $this->assertStringContainsString('Dropped 2 table(s). Warning: the maps could not be refreshed: connector exploded', (string) $job->message);
        $this->assertStringContainsString("shpd-ds import-maps-refresh {$this->code}", (string) $job->message);
        // „Další krok“ tak nabídne obnovu map.
        $this->assertSame([null], array_values(array_unique($this->refreshedAt())));
    }

    public function testOutsideTheConversionModeNothingHappens(): void
    {
        $config = $this->config(conversion: false);
        $command = $this->command($config);

        [$exit, $display] = $this->restart($command);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('only in the conversion mode', $display);
        $this->assertSame([], $command->resetDb->executed);
        $this->assertSame([], $this->events);
        $this->assertNull($this->jobs($config)->lastOf($this->sourceId), 'úloha se nezaloží');

        // Ani úlohu z aplikace mimo režim nepřevezme.
        $started = $this->jobs($config)->start(Job::KIND_RESTART, $this->sourceId, Job::MODE_ALL, Job::ORIGIN_APP, user: 1);
        [$exit] = $this->restart($this->command($config), ['--job' => (string) $started->id]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertNull($this->jobs($config)->get($started->id)?->takenAt);
        // Úlohu po sobě uzavřít — jinak by zůstala „běžící“ do lhůty.
        $this->jobs($config)->finish($started->id, Job::STATE_FAILED, message: 'test');
    }

    public function testDeclinedConfirmationCreatesNoJob(): void
    {
        $config = $this->config();
        $command = $this->command($config);

        [$exit, $display] = $this->restart($command, [], ['n']);
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('Drop 2 table(s) and start the conversion over? [y/N]', $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame([], $command->resetDb->executed);
        $this->assertNull($this->jobs($config)->lastOf($this->sourceId));
    }

    // ── Akce z aplikace ────────────────────────────────────────────────────

    /** Akce se švem spouštěče: skutečný odpojený proces s falešným resetem. */
    private function action(string $marker): RestartAction
    {
        $params = $this->dsPath . '/restart-params.json';
        file_put_contents($params, json_encode([
            'dsPath' => $this->dsPath,
            'realDsPath' => $this->realDsPath,
            'marker' => $marker,
        ], JSON_THROW_ON_ERROR));
        $spawner = new JobSpawner($this->dsPath, [PHP_BINARY, (string) realpath(self::RUNNER), $params], $this->dsPath . '/imports-jobs.log');

        return new class ($spawner) extends RestartAction {
            public function __construct(private readonly JobSpawner $testSpawner)
            {
            }

            protected function resetCounts(RecordActionContext $context): ?array
            {
                return ['tables' => 2, 'rows' => 10];
            }

            protected function spawner(string $dataSourceDir): JobSpawner
            {
                return $this->testSpawner;
            }
        };
    }

    private function context(DataSourceConfig $config): RecordActionContext
    {
        return new RecordActionContext(RawRegistry::SOURCES, $this->db, null, $config, 'en', userId: 1, isAdmin: true);
    }

    public function testActionStartsABackgroundJobThatRestartsTheDataSource(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $config = $this->config();
        $marker = $this->dsPath . '/reset.marker';
        $action = $this->action($marker);
        $record = $this->sourceRow($this->code);

        $this->assertTrue($action->available(RawRegistry::SOURCES, $record, $this->context($config)));

        // Akce běží jako v requestu PHP-FPM — bez `PATH` (#185 D64).
        $path = getenv('PATH', true);
        putenv('PATH');
        try {
            $result = $action->execute(
                RawRegistry::SOURCES,
                $record,
                new RecordActionInput([RestartAction::FIELD_CONFIRM => true]),
                $this->context($config),
            );
        } finally {
            if ($path !== false) {
                putenv('PATH=' . $path);
            }
        }
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);

        // Úloha běží: akce se nenabízí a druhé spuštění se odmítne.
        $jobs = $this->jobs($config);
        $started = $jobs->lastOf($this->sourceId);
        $this->assertSame(Job::KIND_RESTART, $started?->kind);
        $this->assertSame(Job::ORIGIN_APP, $started->origin);
        $this->assertFalse($action->available(RawRegistry::SOURCES, $record, $this->context($config)));
        try {
            $action->execute(RawRegistry::SOURCES, $record, new RecordActionInput([RestartAction::FIELD_CONFIRM => true]), $this->context($config));
            $this->fail('druhá akce během běhu měla být odmítnuta');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([RecordActionValidationException::FORM => 'A job is already running for this source.'], $e->fieldErrors());
        }
        $this->assertCount(1, $jobs->recentOf($this->sourceId));

        // Počkat na konec úlohy — jak ji vidí evidence.
        $deadline = microtime(true) + 60.0;
        do {
            usleep(100_000);
            $job = $jobs->lastOf($this->sourceId);
        } while ($job?->state === Job::STATE_RUNNING && microtime(true) < $deadline);
        $log = (string) @file_get_contents($this->dsPath . '/imports-jobs.log');
        $this->assertSame(Job::STATE_DONE, $job?->state, (string) $job?->message . "\n" . $log);
        $deadline = microtime(true) + 10.0;
        while ($this->lockHeld() && microtime(true) < $deadline) {
            usleep(50_000);
        }
        $this->assertFalse($this->lockHeld(), 'proces zámek zdroje po zápisu výsledku uvolní');

        $this->assertSame($started->id, $job->id);
        $this->assertNotNull($job->takenAt);
        $this->assertSame(Job::PHASE_MAPS, $job->phase);
        $this->assertStringStartsWith('Dropped 2 table(s). Maps refreshed: ', (string) $job->message);
        $this->assertSame("DROP TABLE IF EXISTS `base_persons_persons`, `docs_core_heads`\n", (string) file_get_contents($marker));
        $this->assertNotContains(null, $this->refreshedAt());

        // Výpis procesu skončil v souboru vedle logu.
        $this->assertStringContainsString('Start over complete.', $log);
        // Po konci úlohy se akce nabízí znovu.
        $this->assertTrue($action->available(RawRegistry::SOURCES, $record, $this->context($config)));
    }

    public function testRunningJobOfTheSourceRefusesTheRestart(): void
    {
        $config = $this->config();
        $running = $this->jobs($config)->start(Job::KIND_FETCH, $this->sourceId, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 1);
        $command = $this->command($config);

        [$exit, $display] = $this->restart($command);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString("already has a running job ({$running->id})", $display);
        $this->assertSame([], $command->resetDb->executed);

        $this->jobs($config)->finish($running->id, Job::STATE_FAILED, message: 'test');
    }
}
