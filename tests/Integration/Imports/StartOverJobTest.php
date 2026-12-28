<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Imports\Core\Actions\StartOverAction;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionDiscard;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Command\ImportStartOverCommand;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Overview\NextStep;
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
 * Začít od začátku jako úloha převodu (#196 D146–D148): příkaz
 * `import-start-over` převezme nebo založí úlohu, drží zámek zdroje
 * a projde fázemi zahození rozhodnutí → reset → upgrade. Po běhu je zdroj
 * ve stavu hned po načtení snímku: bez map, oblastí se způsobem, prvního
 * roku a parametrů plánu; snímek, párování a historie úloh zůstávají
 * a Další krok je Úvodní nastavení.
 *
 * **Skutečný reset tu neběží** — smazal by sdílený zdroj dat testů. Příkaz
 * dostává švem `DataSourceReset` nad falešnou databází
 * ({@see RecordingResetConnection}) a `ds-upgrade` jen zaznamená; evidence
 * úloh, zámky i zahození rozhodnutí jsou skutečné. Co zahození dělá po
 * řádcích, hlídá `ConversionDiscardTest`.
 */
class StartOverJobTest extends ImportMapsTestCase
{
    private const RUNNER = __DIR__ . '/../../Fixtures/raw/import-start-over-job.php';
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';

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
        MainConfigFile::patch($this->dsPath, static fn (array $raw): array => MainConfigPatcher::withOperatingMode($raw, $conversion ? OperatingMode::Conversion : OperatingMode::Live, '2026-12-27T10:00:00Z'));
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
     * Snímek, první rok, mapy s rozhodnutími a návrhy AI, oblasti se
     * způsobem a Hotovo (ze `setUp` rodiče) a parametry Nastavení z plánu.
     */
    private function prepareDecisions(): void
    {
        $this->loadSnapshot();
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId);
        $this->refresher()->refresh($this->code);

        $cc = $this->entries(self::CC);
        $ba = $this->entries(self::BA);
        $this->store->updateEntry((int) $cc['A']['id'], ['state' => EntryState::Approved->value, 'action' => 'create', 'proposed_by' => EntryProposer::Ai->value]);
        $this->store->updateEntry((int) $cc['B']['id'], ['state' => EntryState::Approved->value, 'action' => 'skip']);
        $this->store->updateEntry((int) array_values($ba)[0]['id'], ['state' => EntryState::Proposed->value, 'proposed_by' => EntryProposer::Ai->value]);

        $this->openParameters(['economy.fiscalYearStartMonth' => 1, 'economy.homeCurrency' => 'czk']);
        (new SettingsStore($this->db))->set('economy.accountChart', 'default');
    }

    /** @return array{maps: int, entries: int} počty řádků map a položek zdroje */
    private function mapRows(): array
    {
        return [
            'maps' => (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [source] = %i', MapStore::MAPS, $this->sourceId),
            'entries' => (int) $this->db->fetchSingle(
                'SELECT COUNT(*) FROM %n WHERE [map] IN (SELECT [id] FROM %n WHERE [source] = %i)',
                MapStore::ENTRIES,
                MapStore::MAPS,
                $this->sourceId,
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function source(): array
    {
        return $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, $this->sourceId) ?? [];
    }

    /** Další krok převodu, jak ho spočítá stav zdroje z evidence. */
    private function nextStep(DataSourceConfig $config): NextStep
    {
        $status = ConversionStatus::load(
            $this->db,
            $this->connectors(),
            $this->source(),
            ConversionPlan::forDataSource(null, $this->dsConfig),
            $this->jobs($config),
        );
        return $status->nextStep(null);
    }

    /**
     * Příkaz s falešným resetem a upgradem. Každý krok si zapíše, v jaké
     * fázi úloha podle evidence právě je a jestli proces drží zámek zdroje;
     * první čtení plánu zahození (pro výpis) se zapíše jako `plan`.
     *
     * @param string|null $resetFails zpráva chyby při mazání tabulek
     * @param SettingsStore|null $settings úložiště Nastavení pro zahození — šev pro selhání
     */
    private function command(
        DataSourceConfig $config,
        ?string $resetFails = null,
        int $upgradeExit = Command::SUCCESS,
        ?SettingsStore $settings = null,
    ): ImportStartOverCommand {
        $record = function (string $step) use ($config): void {
            $job = $this->jobs($config)->lastOf($this->sourceId);
            $this->events[] = $step . ':' . ($job?->phase ?? '-') . ':' . ($this->lockHeld() ? 'locked' : 'free');
        };
        $resetDb = RecordingResetConnection::create(
            ['docs_core_heads', 'base_persons_persons'],
            $resetFails,
            static fn () => $record('reset'),
        );
        $plan = ConversionPlan::forDataSource(null, $this->dsConfig);
        $runDir = $this->dsPath . '/run';

        $command = new class ($config, $this->db, $resetDb, $upgradeExit, $record, $runDir, $plan, $settings) extends ImportStartOverCommand {
            private int $discards = 0;

            public function __construct(
                DataSourceConfig $config,
                DataSourceConnection $db,
                public readonly RecordingResetConnection $resetDb,
                private readonly int $upgradeExit,
                private readonly \Closure $record,
                private readonly string $runDir,
                private readonly ConversionPlan $plan,
                private readonly ?SettingsStore $settings,
            ) {
                parent::__construct($config, $db);
            }

            protected function createDiscard(DataSourceConfig $config): ConversionDiscard
            {
                ($this->record)($this->discards++ === 0 ? 'plan' : 'discard');
                return new ConversionDiscard($this->connection($config), $this->plan, $this->settings);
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

            /** Zavolá se těsně před převzetím zámku — zdroj dat mezitím změní režim. */
            public ?\Closure $beforeLock = null;

            protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
            {
                if ($this->beforeLock !== null) {
                    ($this->beforeLock)();
                }
                return DataSourceUpgradeLock::forDataSource($dsDir, $this->runDir);
            }

            protected function lockTimeoutSeconds(): int
            {
                return 0;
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
    private function startOver(ImportStartOverCommand $command, array $options = ['--yes' => true], array $inputs = []): array
    {
        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $exit = $tester->execute(['code' => $this->code->code()] + $options);
        return [$exit, $tester->getDisplay()];
    }

    // ── Běh z konzole ──────────────────────────────────────────────────────

    public function testConsoleRunDiscardsResetsAndUpgradesUnderTheSourceLock(): void
    {
        $this->prepareDecisions();
        $config = $this->config();
        $snapshot = $this->activeSnapshot($this->code);
        $before = $this->mapRows();
        $this->assertGreaterThan(0, $before['maps']);
        // Dřívější úloha v historii — zůstane.
        $earlier = $this->jobs($config)->start(Job::KIND_FETCH, $this->sourceId, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 1);
        $this->jobs($config)->finish($earlier->id, Job::STATE_DONE, message: 'earlier');
        $command = $this->command($config);

        [$exit, $display] = $this->startOver($command);
        $this->assertSame(Command::SUCCESS, $exit, $display);

        // Plán pro výpis bez úlohy a bez zámku; pak fáze pod zámkem zdroje v pořadí zahození → reset → upgrade.
        $this->assertSame(['plan:-:free', 'discard:discard:locked', 'reset:reset:locked', 'upgrade:upgrade:locked'], $this->events);
        $this->assertFalse($this->lockHeld(), 'zámek zdroje se po zápisu výsledku uvolní');
        $this->assertFalse(DataSourceUpgradeLock::forDataSource($this->dsPath, $this->dsPath . '/run')->isHeld());
        $this->assertSame(['DROP TABLE IF EXISTS `base_persons_persons`, `docs_core_heads`'], $command->resetDb->executed);

        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame(Job::KIND_START_OVER, $job?->kind);
        $this->assertSame([Job::MODE_ALL, Job::ORIGIN_CLI, Job::STATE_DONE, Job::PHASE_UPGRADE], [$job->mode, $job->origin, $job->state, $job->phase], (string) $job->message);
        $this->assertNotNull($job->takenAt);
        $this->assertNotNull($job->finishedAt);
        $this->assertStringStartsWith("Discarded: {$before['maps']} map(s) with {$before['entries']} entries (2 AI proposals), ", (string) $job->message);
        $this->assertStringEndsWith(' area(s) reset, first year cleared, 4 setting(s) cleared. Dropped 2 table(s).', (string) $job->message);

        // Zdroj jako hned po načtení snímku: bez map, oblastí se způsobem, prvního roku a parametrů plánu.
        $this->assertSame(['maps' => 0, 'entries' => 0], $this->mapRows());
        foreach ((new AreaStore($this->db))->rows() as $areaId => $row) {
            $this->assertSame(AreaMode::Undecided, AreaStore::modeOf($row), $areaId);
            $this->assertFalse(AreaStore::isLocked($row), $areaId);
        }
        $source = $this->source();
        $this->assertSame([null, null, 'open'], [$source['first_fiscal_year'], $source['convert_from'], $source['state']]);
        $this->assertSame(
            ['economy.fiscalYearStartMonth' => null, 'economy.homeCurrency' => null, 'economy.accountChart' => null, 'economy.accountChartSeed' => null],
            (new SettingsStore($this->db))->getMany(['economy.fiscalYearStartMonth', 'economy.homeCurrency', 'economy.accountChart', 'economy.accountChartSeed']),
        );
        // Snímek a historie úloh zůstaly.
        $this->assertSame($snapshot['id'], $this->activeSnapshot($this->code)['id']);
        $this->assertSame([$job->id, $earlier->id], array_map(static fn (Job $j): int => $j->id, $this->jobs($config)->recentOf($this->sourceId)));

        // Převod začíná znovu Úvodním nastavením.
        $this->assertSame(NextStep::Setup, $this->nextStep($config));

        $this->assertStringContainsString("Start the conversion of import source {$this->code} from the beginning:", $display);
        $this->assertStringContainsString("discards the decisions of the conversion: {$before['maps']} map(s) with {$before['entries']} entries (", $display);
        $this->assertStringContainsString('no scope of the conversion is chosen, the first converted year (2023), 4 setting(s) of the conversion plan', $display);
        $this->assertStringContainsString('drops 2 table(s)', $display);
        $this->assertStringContainsString('the conversion then starts with the initial setup', $display);
        $this->assertStringContainsString('Start from the beginning complete.', $display);

        // Úvodní nastavení pak mapy založí znovu — bez dřívějších rozhodnutí.
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2024', 'convert_from' => '2024-01-01'], '[id] = %i', $this->sourceId);
        $this->refresher()->refresh($this->code);
        $this->assertSame($before['maps'], $this->mapRows()['maps']);
        $this->assertNotContains(EntryState::Approved->value, array_column($this->entries(self::CC), 'state'));
    }

    public function testJobCreatedByTheApplicationIsTakenOverOnlyOnce(): void
    {
        $this->loadSnapshot();
        $config = $this->config();
        $started = $this->jobs($config)->start(Job::KIND_START_OVER, $this->sourceId, Job::MODE_ALL, Job::ORIGIN_APP, user: 1);

        // S --job se příkaz neptá — potvrdil dialog akce.
        [$exit, $display] = $this->startOver($this->command($config), ['--job' => (string) $started->id]);
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringNotContainsString('[y/N]', $display);

        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([$started->id, Job::ORIGIN_APP, 1, Job::STATE_DONE], [$job?->id, $job->origin, $job->user, $job->state]);
        $this->assertStringStartsWith('Discarded: 0 map(s) with 0 entries (0 AI proposals), ', (string) $job->message);

        // Hotovou úlohu druhý proces nepřevezme a nic nesmaže.
        $second = $this->command($config);
        [$exit, $display] = $this->startOver($second, ['--job' => (string) $started->id]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString("Cannot take over job {$started->id}", $display);
        $this->assertSame([], $second->resetDb->executed);
        $this->assertCount(1, $this->jobs($config)->recentOf($this->sourceId));
    }

    public function testFailureWhileDiscardingLeavesTheDecisionsAndTheData(): void
    {
        $this->prepareDecisions();
        $config = $this->config();
        $before = $this->mapRows();
        $throwing = new class ($this->db) extends SettingsStore {
            public function delete(string $key): void
            {
                throw new \RuntimeException('settings table is locked');
            }
        };
        $command = $this->command($config, settings: $throwing);

        [$exit, $display] = $this->startOver($command);
        $this->assertSame(Command::FAILURE, $exit);

        // Zahození běží už pod zámkem; reset ani upgrade po chybě neběží.
        $this->assertSame(['plan:-:free', 'discard:discard:locked'], $this->events);
        $this->assertSame([], $command->resetDb->executed);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_FAILED, Job::PHASE_DISCARD], [$job?->state, $job->phase]);
        $this->assertSame('Discarding the decisions failed: settings table is locked Nothing was deleted — the decisions and the data stay.', $job->message);
        $this->assertStringContainsString('Discarding the decisions failed', $display);
        $this->assertFalse($this->lockHeld());
        $this->assertFalse(DataSourceUpgradeLock::forDataSource($this->dsPath, $this->dsPath . '/run')->isHeld());

        // Transakce vrátila mapy, oblasti i první rok.
        $this->assertSame($before, $this->mapRows());
        $this->assertSame('2023', $this->source()['first_fiscal_year']);
        $this->assertContains(EntryState::Approved->value, array_column($this->entries(self::CC), 'state'));
        $this->assertGreaterThan(0, count(array_filter((new AreaStore($this->db))->rows(), AreaStore::isLocked(...))));
        // Nedokončené Začít od začátku je další krok.
        $this->assertSame(NextStep::StartOverFailed, $this->nextStep($config));
    }

    public function testFailureWhileDeletingFailsTheJobAfterTheDiscard(): void
    {
        $this->prepareDecisions();
        $config = $this->config();

        [$exit, $display] = $this->startOver($this->command($config, resetFails: 'table is locked'));
        $this->assertSame(Command::FAILURE, $exit);

        $this->assertSame(['plan:-:free', 'discard:discard:locked', 'reset:reset:locked'], $this->events, 'upgrade po chybě neběží');
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_FAILED, Job::PHASE_RESET], [$job?->state, $job->phase]);
        $this->assertStringContainsString('Deleting the data failed: table is locked', (string) $job->message);
        $this->assertStringContainsString('The data source may be incomplete — run Start from the beginning again, or shpd-ds ds-upgrade.', (string) $job->message);
        $this->assertStringContainsString('Error: Deleting the data failed', (string) $job->outputTail);
        $this->assertStringContainsString('Deleting the data failed', $display);
        // Rozhodnutí jsou pryč — opakované Začít od začátku doběhne bez ztráty.
        $this->assertSame(['maps' => 0, 'entries' => 0], $this->mapRows());
        $this->assertNull($this->source()['first_fiscal_year']);
        $this->assertSame(NextStep::StartOverFailed, $this->nextStep($config));
    }

    public function testFailedUpgradeFailsTheJob(): void
    {
        $this->prepareDecisions();
        $config = $this->config();

        [$exit] = $this->startOver($this->command($config, upgradeExit: Command::FAILURE));
        $this->assertSame(Command::FAILURE, $exit);

        $this->assertSame(['plan:-:free', 'discard:discard:locked', 'reset:reset:locked', 'upgrade:upgrade:locked'], $this->events);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_FAILED, Job::PHASE_UPGRADE], [$job?->state, $job->phase]);
        $this->assertStringContainsString('ds-upgrade failed after the data were deleted.', (string) $job->message);
        $this->assertStringContainsString('Upgrade step exploded.', (string) $job->outputTail);
    }

    public function testOutsideTheConversionModeNothingHappens(): void
    {
        $this->prepareDecisions();
        $config = $this->config(conversion: false);
        $before = $this->mapRows();
        $command = $this->command($config);

        [$exit, $display] = $this->startOver($command);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('Start from the beginning is possible only in the conversion mode', $display);
        $this->assertSame([], $command->resetDb->executed);
        $this->assertSame([], $this->events);
        $this->assertSame($before, $this->mapRows());
        $this->assertNull($this->jobs($config)->lastOf($this->sourceId), 'úloha se nezaloží');
    }

    public function testModeLeftWhileWaitingForTheLockKeepsTheDecisionsAndTheData(): void
    {
        // #56 D11, U8: režim se ověřuje znovu pod zámkem upgradu, dřív než
        // se zahodí rozhodnutí převodu.
        $this->prepareDecisions();
        $config = $this->config();
        $before = $this->mapRows();
        $command = $this->command($config);
        $command->beforeLock = fn () => $this->config(conversion: false);

        [$exit, $display] = $this->startOver($command);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('The data source is no longer in the conversion mode', $display);
        $this->assertSame(['plan:-:free'], $this->events, 'zahození, reset ani upgrade neběžely');
        $this->assertSame([], $command->resetDb->executed);
        $this->assertSame($before, $this->mapRows());
        $this->assertSame('2023', $this->source()['first_fiscal_year']);

        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame(Job::STATE_FAILED, $job?->state);
        $this->assertStringContainsString('Nothing was deleted.', (string) $job->message);
        $this->assertFalse($this->lockHeld());
        $this->assertFalse(DataSourceUpgradeLock::forDataSource($this->dsPath, $this->dsPath . '/run')->isHeld());
    }

    public function testDeclinedConfirmationCreatesNoJob(): void
    {
        $this->prepareDecisions();
        $config = $this->config();
        $before = $this->mapRows();
        $command = $this->command($config);

        [$exit, $display] = $this->startOver($command, [], ['n']);
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('Discard the decisions of the conversion, drop 2 table(s) and start from the beginning? [y/N]', $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame(['plan:-:free'], $this->events);
        $this->assertSame([], $command->resetDb->executed);
        $this->assertSame($before, $this->mapRows());
        $this->assertNull($this->jobs($config)->lastOf($this->sourceId));
    }

    public function testRunningJobOfTheSourceRefusesTheStartOver(): void
    {
        $config = $this->config();
        $running = $this->jobs($config)->start(Job::KIND_FETCH, $this->sourceId, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 1);
        $command = $this->command($config);

        [$exit, $display] = $this->startOver($command);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString("already has a running job ({$running->id})", $display);
        $this->assertSame([], $command->resetDb->executed);

        $this->jobs($config)->finish($running->id, Job::STATE_FAILED, message: 'test');
    }

    // ── Akce z aplikace ────────────────────────────────────────────────────

    /** Akce se švem spouštěče: skutečný odpojený proces s falešným resetem. */
    private function action(string $marker): StartOverAction
    {
        $params = $this->dsPath . '/start-over-params.json';
        file_put_contents($params, json_encode([
            'dsPath' => $this->dsPath,
            'realDsPath' => $this->realDsPath,
            'marker' => $marker,
        ], JSON_THROW_ON_ERROR));
        $spawner = new JobSpawner($this->dsPath, [PHP_BINARY, (string) realpath(self::RUNNER), $params], $this->dsPath . '/imports-jobs.log');

        return new class ($spawner) extends StartOverAction {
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

    public function testActionStartsABackgroundJobThatStartsOver(): void
    {
        $this->prepareDecisions();
        $config = $this->config();
        $before = $this->mapRows();
        $marker = $this->dsPath . '/reset.marker';
        $action = $this->action($marker);
        $record = $this->sourceRow($this->code);

        $this->assertTrue($action->available(RawRegistry::SOURCES, $record, $this->context($config)));
        // Dialog ukazuje počty z plánu zahození nad skutečnou evidencí.
        $fields = array_map(static fn ($field): array => $field->toArray(), $action->describe(RawRegistry::SOURCES, $record, $this->context($config))->fields());
        $this->assertSame(['discard', 'ai', 'delete', 'keeps', 'after', StartOverAction::FIELD_CONFIRM], array_column($fields, 'id'));
        $this->assertStringContainsString('AI proposals: 2,', $fields[0]['text']);
        $this->assertStringContainsString('parameters of Settings from the settings areas: 4.', $fields[0]['text']);

        // Akce běží jako v requestu PHP-FPM — bez `PATH` (#185 D64).
        $path = getenv('PATH', true);
        putenv('PATH');
        try {
            $result = $action->execute(
                RawRegistry::SOURCES,
                $record,
                new RecordActionInput([StartOverAction::FIELD_CONFIRM => true]),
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
        $this->assertSame([Job::KIND_START_OVER, Job::ORIGIN_APP], [$started?->kind, $started->origin]);
        $this->assertFalse($action->available(RawRegistry::SOURCES, $record, $this->context($config)));
        try {
            $action->execute(RawRegistry::SOURCES, $record, new RecordActionInput([StartOverAction::FIELD_CONFIRM => true]), $this->context($config));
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
        $this->assertSame(Job::PHASE_UPGRADE, $job->phase);
        $this->assertStringStartsWith("Discarded: {$before['maps']} map(s) with {$before['entries']} entries (2 AI proposals), ", (string) $job->message);
        $this->assertStringEndsWith(' Dropped 2 table(s).', (string) $job->message);
        $this->assertSame("DROP TABLE IF EXISTS `base_persons_persons`, `docs_core_heads`\n", (string) file_get_contents($marker));
        $this->assertSame(['maps' => 0, 'entries' => 0], $this->mapRows());
        $this->assertNull($this->source()['first_fiscal_year']);
        $this->assertSame(NextStep::Setup, $this->nextStep($config));

        // Výpis procesu skončil v souboru vedle logu — poslední řádek proces
        // píše až po zápisu výsledku úlohy, proto se na něj chvíli čeká.
        $deadline = microtime(true) + 10.0;
        while (!str_contains($log, 'Start from the beginning complete.') && microtime(true) < $deadline) {
            usleep(50_000);
            $log = (string) @file_get_contents($this->dsPath . '/imports-jobs.log');
        }
        $this->assertStringContainsString('Start from the beginning complete.', $log);
        // Po konci úlohy se akce nabízí znovu.
        $this->assertTrue($action->available(RawRegistry::SOURCES, $record, $this->context($config)));
    }
}
