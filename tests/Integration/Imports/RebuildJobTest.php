<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\RebuildAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaModes;
use Shipard\Module\Imports\Core\Areas\AreaReset;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Areas\Standard\AccountChartFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Command\ImportRebuildCommand;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Tests\Fixtures\Module\Imports\Core\RecordingResetConnection;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Přestavět z rozhodnutí jako úloha převodu (#185 D72, #196 D146): příkaz `import-rebuild`
 * převezme nebo založí úlohu, drží zámek zdroje a projde fázemi reset →
 * upgrade → mapy → převod oblastí.
 *
 * **Skutečný reset tu neběží** — smazal by sdílený zdroj dat testů. Příkaz
 * dostává švem `DataSourceReset` nad falešnou databází
 * ({@see RecordingResetConnection}) a `ds-upgrade` jen zaznamená; evidence
 * úloh, zámky, obnova map i převod oblastí jsou skutečné. Smazání cíle
 * resetem test nahrazuje smazáním řádků s původem z převodu.
 */
class RebuildJobTest extends ImportMapsTestCase
{
    private const RUNNER = __DIR__ . '/../../Fixtures/raw/import-rebuild-job.php';
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const ACC = 'accounts';
    private const USER = 7;

    private int $sourceId;
    private RawPaths $sandboxPaths;
    private ConfigRuntime $runtime;
    private DocumentRegistry $documents;

    /** @var list<string> pořadí kroků s fází úlohy, jak ji v tu chvíli vidí evidence */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->tables[JobLog::TABLE])) {
            $this->markTestSkipped('Zdroj dat nemá evidenci úloh převodu — spusť ds-upgrade.');
        }
        $this->sandboxPaths = new RawPaths($this->dsPath);
        $this->runtime = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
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
        ?AreaConverter $converter = null,
    ): ImportRebuildCommand {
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

        $converter ??= $this->converter();

        $command = new class ($config, $this->db, $resetDb, $upgradeExit, $refresher, $record, $runDir, $converter) extends ImportRebuildCommand {
            public function __construct(
                DataSourceConfig $config,
                DataSourceConnection $db,
                public readonly RecordingResetConnection $resetDb,
                private readonly int $upgradeExit,
                private readonly MapRefresher|\Throwable $testRefresher,
                private readonly \Closure $record,
                private readonly string $runDir,
                private readonly AreaConverter $testConverter,
            ) {
                parent::__construct($config, $db);
            }

            protected function createConverter(DataSourceConfig $config, DataSourceConnection $db): AreaConverter
            {
                ($this->record)('convert');
                return $this->testConverter;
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
    private function restart(ImportRebuildCommand $command, array $options = ['--yes' => true], array $inputs = []): array
    {
        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $exit = $tester->execute(['code' => $this->code->code()] + $options);
        return [$exit, $tester->getDisplay()];
    }

    private function converter(?StandardFills $fills = null): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->runtime, $this->dsConfig, $this->tables, ConversionPlan::fromConfig($this->runtime), $this->connectors(), null, $fills);
    }

    /**
     * Plán převedený a zamčený až po účty a střediska: roky ručně, účty
     * a střediska ze zdroje podle návrhů, bankovní účty ručně.
     *
     * @param string|null $bankAccount bankovní účet, který se založí ze zdroje
     *                                 (ostatní se nepřevádějí); `null` = oblast ručně
     */
    private function convertedAndLocked(?string $bankAccount = null): void
    {
        $areas = new AreaStore($this->db);
        $areas->ensure(ConversionPlan::fromConfig($this->runtime));
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId);
        $modes = $this->areaModes();
        $bankMode = $bankAccount === null ? AreaMode::Manual : AreaMode::Source;
        foreach (['fiscalYears' => AreaMode::Manual, self::ACC => AreaMode::Source, self::CC => AreaMode::Source, self::BA => $bankMode] as $areaId => $mode) {
            $modes->change($areaId, $mode, self::USER);
        }
        $this->refresher()->refresh($this->code);
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->runtime, null, $this->connectors());
        foreach ([self::ACC, self::CC] as $mapId) {
            $map = $this->map($mapId);
            foreach ($this->entries($mapId) as $entry) {
                if ((string) $entry['state'] === 'proposed') {
                    $decisions->approve($entry, $map, self::USER);
                }
            }
        }
        if ($bankAccount !== null) {
            // Hodnoty k založení — i odkaz na účet v účetnictví — jsou od konektoru.
            foreach ($this->entries(self::BA) as $letter => $entry) {
                if ((string) $letter === $bankAccount) {
                    $this->store->updateEntry((int) $entry['id'], ['state' => 'approved', 'action' => 'create']);
                } else {
                    $decisions->skip($entry, self::USER);
                }
            }
        }
        $areas->setLocked('fiscalYears', true, self::USER);
        $converter = $this->converter();
        $converter->convertAll($this->sourceRow($this->code));
        $areas->setLocked(self::ACC, true, self::USER);
        $converter->convertAll($this->sourceRow($this->code));
        $areas->setLocked(self::CC, true, self::USER);
        $areas->setLocked(self::BA, true, self::USER);
        $this->assertTrue(self::doneUpToRecords($converter->status($this->sourceRow($this->code))));
    }

    /** Řádky cíle s původem z převodu — to, co po sobě reset nenechá. */
    private function dropConverted(): void
    {
        foreach ([self::ACCOUNTS, self::COST_CENTERS] as $table) {
            $this->db->deleteWhere($table, '[source_kind] = %s AND [source_ref] LIKE %s', 'import.testSystem', '%' . $this->prefix . '%');
        }
    }

    /** @return array{int, int} počet převedených účtů a středisek tohoto testu */
    private function convertedCounts(): array
    {
        return [
            (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [number] LIKE %s AND [source_kind] IS NOT NULL', self::ACCOUNTS, '___' . $this->prefix . '%'),
            (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [code] LIKE %s AND [source_kind] IS NOT NULL', self::COST_CENTERS, $this->prefix . '_'),
        ];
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
        $this->assertSame(['reset:reset:locked', 'upgrade:upgrade:locked', 'maps:maps:locked', 'convert:convert:locked'], $this->events);
        $this->assertFalse($this->lockHeld(), 'zámek zdroje se po zápisu výsledku uvolní');
        $this->assertFalse(DataSourceUpgradeLock::forDataSource($this->dsPath, $this->dsPath . '/run')->isHeld());

        $this->assertSame(['DROP TABLE IF EXISTS `base_persons_persons`, `docs_core_heads`'], $command->resetDb->executed);

        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame(Job::KIND_REBUILD, $job?->kind);
        $this->assertSame(Job::MODE_ALL, $job->mode);
        $this->assertSame(Job::ORIGIN_CLI, $job->origin);
        $this->assertSame(Job::STATE_DONE, $job->state, (string) $job->message);
        $this->assertNotNull($job->takenAt);
        $this->assertNotNull($job->finishedAt);
        $this->assertSame(Job::PHASE_CONVERT, $job->phase);
        $this->assertStringStartsWith('Dropped 2 table(s). Maps refreshed: ', (string) $job->message);
        // Žádná oblast nemá zvolený způsob — není co převádět.
        $this->assertStringEndsWith(' Converted: no area is filled from the source in an open step.', (string) $job->message);
        $this->assertNull($job->snapshot);

        // Mapy prošly obnovou znovu — po resetu byly označené jako neaktuální.
        $this->assertNotSame([], $this->refreshedAt());
        $this->assertNotContains(null, $this->refreshedAt());

        $this->assertStringContainsString("Rebuild from decisions of import source {$this->code}:", $display);
        $this->assertStringContainsString('drops 2 table(s)', $display);
        $this->assertStringContainsString('Rebuild complete.', $display);
    }

    public function testJobCreatedByTheApplicationIsTakenOverOnlyOnce(): void
    {
        $config = $this->config();
        $started = $this->jobs($config)->start(Job::KIND_REBUILD, $this->sourceId, Job::MODE_ALL, Job::ORIGIN_APP, user: 1);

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
        $this->assertStringContainsString('The data source may be incomplete — run Rebuild from decisions again, or shpd-ds ds-upgrade.', (string) $job->message);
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
        // Bez aktuálních map se oblasti nepřevádějí — fáze `convert` vůbec nezačne.
        $this->assertSame(Job::PHASE_MAPS, $job->phase);
        $this->assertStringEndsWith(' The areas were not converted: the maps are not refreshed.', (string) $job->message);
        $this->assertNotContains('convert:convert:locked', $this->events);
        // „Další krok“ tak nabídne obnovu map.
        $this->assertSame([null], array_values(array_unique($this->refreshedAt())));
    }

    public function testRestartRebuildsTheLockedAreasFromTheirDecisions(): void
    {
        $this->loadSnapshot();
        $this->convertedAndLocked();
        $this->assertSame([4, 2], $this->convertedCounts());
        $config = $this->config();
        // Rozsah převodu a používané období jsou rozhodnutí — přestavba je nechává (#225 D6).
        $this->registry->setScope($this->sourceId, ['documents', 'costCenters']);
        $this->registry->setUsageFrom($this->sourceId, '2023-01-01');

        // `--no-convert`: fáze se vynechá, cíl zůstane prázdný a oblasti čekají na Převést.
        $this->dropConverted();
        [$exit, $display] = $this->restart($this->command($config), ['--yes' => true, '--no-convert' => true]);
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_DONE, Job::PHASE_MAPS], [$job?->state, $job?->phase]);
        $this->assertStringNotContainsString('onvert', (string) $job->message);
        $this->assertStringContainsString('the areas are left unconverted (--no-convert)', $display);
        $this->assertSame(['reset:reset:locked', 'upgrade:upgrade:locked', 'maps:maps:locked'], $this->events);
        $this->assertSame([0, 0], $this->convertedCounts());
        $status = $this->converter()->status($this->sourceRow($this->code));
        $this->assertSame([AreaState::LockedToConvert, AreaState::LockedToConvert], [$status->area(self::ACC)?->state, $status->area(self::CC)?->state]);
        $this->assertSame(StepState::Locked, $status->stepOf(self::CC)?->state);

        // Přestavět z rozhodnutí: po obnově map se z rozhodnutí postaví celý plán.
        $this->events = [];
        [$exit, $display] = $this->restart($this->command($config));
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertSame(['reset:reset:locked', 'upgrade:upgrade:locked', 'maps:maps:locked', 'convert:convert:locked'], $this->events);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_DONE, Job::PHASE_CONVERT], [$job?->state, $job?->phase]);
        $this->assertStringEndsWith(
            ' Converted — accounts: created 4, updated 0, archived 0, restored 0, findings 0;'
            . ' costCenters: created 2, updated 0, archived 0, restored 0, findings 0.',
            (string) $job->message,
        );
        $this->assertStringContainsString('and converts the areas filled from the source again', $display);
        $this->assertStringContainsString('Converting the areas of source', $display);
        $this->assertSame([4, 2], $this->convertedCounts());
        $this->assertTrue(self::doneUpToRecords($this->converter()->status($this->sourceRow($this->code))));
        $scope = SourceScope::ofSource($this->sourceRow($this->code));
        $this->assertSame([['documents', 'costCenters'], '2023-01-01', '2023-01-01'], [$scope->choices, $scope->usageFrom, $scope->convertFrom]);
    }

    /**
     * Bankovní účet nese účet v účetnictví odkazem do mapy účtů (#185 D102,
     * D107): po přestavbě vznikne znovu i s id nově založeného účtu —
     * v rozhodnutích žádné id není.
     */
    public function testRestartRebuildsTheBankAccountWithItsAccountingAccount(): void
    {
        $this->loadSnapshot();
        $this->convertedAndLocked(bankAccount: 'Y');
        $linked = fn (): array => [
            (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s AND [source_kind] IS NOT NULL', self::ACCOUNTS, $this->account('221')),
            (int) $this->db->fetchSingle('SELECT [accounting_account] FROM %n WHERE [code] = %s AND [source_kind] IS NOT NULL', self::BANK_ACCOUNTS, $this->prefix . 'Y'),
        ];
        [$account, $ofBankAccount] = $linked();
        $this->assertGreaterThan(0, $account);
        $this->assertSame($account, $ofBankAccount);

        // Reset cíl smaže; rozhodnutí, způsoby a zámky zůstávají.
        $this->dropConverted();
        $this->db->deleteWhere(self::BANK_ACCOUNTS, '[source_kind] = %s AND [source_ref] LIKE %s', 'import.testSystem', $this->prefix . '%');
        $this->assertSame([0, 0], $linked());

        $config = $this->config();
        [$exit, $display] = $this->restart($this->command($config));
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_DONE, Job::PHASE_CONVERT], [$job?->state, $job?->phase]);
        $this->assertStringContainsString('bankAccounts: created 1, updated 0, archived 0, restored 0, findings 0', (string) $job->message);
        [$rebuilt, $ofBankAccount] = $linked();
        $this->assertGreaterThan($account, $rebuilt);
        $this->assertSame($rebuilt, $ofBankAccount);
        $this->assertTrue(self::doneUpToRecords($this->converter()->status($this->sourceRow($this->code))));
    }

    /**
     * Změna způsobu oblasti, která už má převedené záznamy, se do dat
     * promítne až Přestavět z rozhodnutí (#185 D84, D88, D89, D91): Reset oblasti,
     * způsob „výchozí Shipardu“ → účet, který mají i výchozí data, jsou data
     * z jiného způsobu → po přestavbě výchozí osnova a k ní vlastní účty
     * ze schválených „založit“.
     */
    public function testRestartSettlesTheDataOfAnotherModeAndFillsTheDefaults(): void
    {
        $this->loadSnapshot();
        $this->convertedAndLocked();
        $this->assertSame([4, 2], $this->convertedCounts());
        $plan = ConversionPlan::fromConfig($this->runtime);
        // Výchozí osnova testu: účet, který má i zdroj (501), a dva, které zdroj nemá.
        $seed = sys_get_temp_dir() . '/shpd_restart_' . $this->prefix . '.jsonc';
        file_put_contents($seed, (string) json_encode([
            ['number' => $this->account('501'), 'name' => 'Výchozí spotřeba materiálu'],
            ['number' => $this->account('601'), 'name' => 'Výchozí tržby'],
            ['number' => $this->account('602'), 'name' => 'Výchozí tržby za služby'],
        ]));
        $fills = StandardFills::default()->with(StandardFills::ACCOUNT_CHART, new AccountChartFill($seed));
        $settings = new SettingsStore($this->db);
        $settings->set('economy.accountChart', 'default');
        $settings->set('economy.accountChartSeed', null);

        try {
            // Reset vrátí Účty i hotové oblasti navazujícího kroku. Vstup do způsobu vrací na
            // návrh jen „založit“ s klíčem výchozích dat (D91) — jeho řádek se s novým
            // způsobem rozchází, ostatní převedené účty zůstávají vlastními záznamy.
            $modes = new AreaModes($this->db, $this->dsConfig, $this->connectors(), $this->targets(), $plan, $fills);
            $reset = (new AreaReset($this->db, $plan, $modes))->reset(self::ACC, self::USER);
            $this->assertSame([self::ACC, self::BA, self::AREA_CASH_DESKS, self::CC, self::AREA_UNITS, self::AREA_ITEM_KINDS, self::AREA_VAT_GROUPS, self::AREA_ITEMS, self::AREA_DOC_KINDS, self::AREA_NUMBER_SERIES, self::AREA_VAT_REGISTRATIONS], array_map(static fn ($area): string => $area->id, $reset));
            $modes->change(self::ACC, AreaMode::Standard, self::USER);
            $status = $this->converter($fills)->status($this->sourceRow($this->code));
            $this->assertSame([AreaState::Mismatch, 1], [$status->area(self::ACC)?->state, $status->area(self::ACC)?->lineageRows]);
            $this->assertSame([4, 2], $this->convertedCounts(), 'Reset ani změna způsobu data nemění');
            // Převést vše takovou oblast vynechá.
            $this->assertSame([], array_filter(
                $this->converter($fills)->convertAll($this->sourceRow($this->code)),
                static fn ($result): bool => $result->area->id === self::ACC,
            ));

            // Přestavět z rozhodnutí: reset cíl vyprázdní, Převést vše doplní výchozí osnovu a parametr způsobu.
            $config = $this->config();
            $this->dropConverted();
            [$exit, $display] = $this->restart($this->command($config, converter: $this->converter($fills)));
            $this->assertSame(Command::SUCCESS, $exit, $display);
            $this->assertSame(Job::STATE_DONE, $this->jobs($config)->lastOf($this->sourceId)?->state);

            $area = $this->converter($fills)->status($this->sourceRow($this->code))->area(self::ACC);
            $this->assertSame([0, true], [$area?->lineageRows, $area?->standard?->isSettled()]);
            // Výchozí řádky jsou doplněné — hodnota zdroje s jejich klíčem čeká na zmapování.
            $this->assertSame(AreaState::ToDecide, $area?->state);
            $this->assertSame('proposed/map/@501/sameCode', $this->decisions(self::ACC)['501']);
            $this->assertTrue((new SettingsStore($this->db))->get('economy.accountChartSeed'));
            $this->assertSame(
                [null, null, null],
                array_column($this->db->fetchAll('SELECT [source_kind] FROM %n WHERE [number] IN %in', self::ACCOUNTS, [$this->account('501'), $this->account('601'), $this->account('602')]), 'source_kind'),
            );
            $this->assertSame(3, $this->convertedCounts()[0], 'vlastní účty se ze schválených „založit“ postaví znovu (D91)');
        } finally {
            @unlink($seed);
        }
    }

    /**
     * Vlastní firma (s adresami a bankovním účtem) a registrace DPH se
     * z rozhodnutí postaví znovu (#185 D78, D80, D94). Registrace jsou
     * v Přípravě dokladů a správce daně berou z mapy osob (D112) — Převést
     * vše proto jde po krocích: nejdřív osoby, pak registrace, která na
     * založenou osobu odkazuje.
     */
    public function testRestartRebuildsTheOwnCompanyAndTheVatRegistrations(): void
    {
        // Správcem daně registrace je osoba A zdroje.
        $this->loadSnapshot('converter.sql', ["'CZ52654150',NULL,1," => "'CZ52654150',2,1,"]);
        $this->releaseOwnPerson();
        $this->openAreas(self::AREA_OWN_PERSON, self::AREA_PERSONS, self::AREA_VAT_REGISTRATIONS);
        $areas = new AreaStore($this->db);
        $areas->ensure(ConversionPlan::fromConfig($this->runtime));
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId);
        $modes = $this->areaModes();
        $manual = ['fiscalYears', self::ACC, self::BA, self::CC];
        $fromSource = [self::AREA_OWN_PERSON, self::AREA_PERSONS, self::AREA_VAT_REGISTRATIONS];
        foreach ($manual as $areaId) {
            $modes->change($areaId, AreaMode::Manual, self::USER);
            $areas->setLocked($areaId, true, self::USER);
        }
        foreach ($fromSource as $areaId) {
            $modes->change($areaId, AreaMode::Source, self::USER);
        }
        $this->refresher()->refresh($this->code);
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->runtime, null, $this->connectors());
        foreach ([TestSystemConnector::MAP_OWN_PERSON, TestSystemConnector::MAP_PERSONS, TestSystemConnector::MAP_VAT_REGISTRATIONS] as $mapId) {
            $map = $this->map($mapId);
            foreach ($this->entries($mapId) as $entry) {
                if ((string) $entry['state'] === 'proposed') {
                    $decisions->approve($entry, $map, self::USER);
                } else {
                    // Osobu s příliš dlouhým kódem konektor založit neumí.
                    $decisions->skip($entry, self::USER);
                }
            }
        }
        // Krok za krokem: Příprava dokladů se otevře, až jsou Osoby hotové.
        foreach ($fromSource as $areaId) {
            $result = $this->converter()->convert($this->sourceRow($this->code), $areaId);
            $this->assertTrue($result->written && $result->isClean(), $areaId . ': ' . (json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: ''));
            $areas->setLocked($areaId, true, self::USER);
        }
        $built = function (): array {
            $steps = [];
            foreach ($this->converter()->status($this->sourceRow($this->code))->steps as $step) {
                $steps[$step->step->id] = $step->state;
            }
            return [
                [$steps['setup'], $steps['persons'], $steps['docsPrep']],
                (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [person_id] LIKE %s AND [is_own] = 1 AND [source_kind] IS NOT NULL', self::PERSONS, $this->prefix . '%'),
                (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [person_id] LIKE %s AND [is_own] = 0 AND [source_kind] IS NOT NULL', self::PERSONS, $this->prefix . '%'),
                (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [source_ref] LIKE %s', self::ADDRESSES, $this->prefix . '%'),
                (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [source_ref] LIKE %s', self::PERSON_BANK_ACCOUNTS, $this->prefix . '%'),
                (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [code] LIKE %s AND [source_kind] IS NOT NULL', self::VAT_REGISTRATIONS, $this->prefix . '%'),
                // Správce daně registrace: původ osoby, na kterou registrace odkazuje.
                $this->db->fetchSingle(
                    'SELECT p.[source_ref] FROM %n r JOIN %n p ON p.[id] = r.[tax_office_person] WHERE r.[code] = %s',
                    self::VAT_REGISTRATIONS, self::PERSONS, $this->prefix . '-cz',
                ),
            ];
        };
        $done = [StepState::Done, StepState::Done, StepState::Done];
        // Vlastní firma a osoby A a B: 4 adresy a 4 bankovní účty.
        $this->assertSame([$done, 1, 2, 4, 4, 1, $this->prefix . 'A'], $built());

        // Reset cíl smaže; rozhodnutí, způsoby a zámky zůstávají.
        foreach ([self::ADDRESSES, self::PERSON_BANK_ACCOUNTS, self::PERSONS, self::VAT_REGISTRATIONS] as $table) {
            $this->db->deleteWhere($table, '[source_kind] = %s AND [source_ref] LIKE %s', 'import.testSystem', $this->prefix . '%');
        }
        // Úvodní nastavení čeká na převod; kroky za ním se otevřou, až bude zase hotové.
        $toConvert = [StepState::LockedToConvert, StepState::Locked, StepState::Locked];
        $this->assertSame([$toConvert, 0, 0, 0, 0, 0, null], $built());

        $config = $this->config();
        [$exit, $display] = $this->restart($this->command($config));
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_DONE, Job::PHASE_CONVERT], [$job?->state, $job?->phase]);
        $this->assertStringContainsString('ownPerson: created 1, updated 0, archived 0, restored 0, findings 0', (string) $job->message);
        $this->assertStringContainsString('persons: created 2, updated 0, archived 0, restored 0, findings 0', (string) $job->message);
        $this->assertStringContainsString('vatRegistrations: created 1, updated 0, archived 0, restored 0, findings 0', (string) $job->message);
        // Vlastní firma a osoby A a B: 4 adresy a 4 bankovní účty.
        $this->assertSame([$done, 1, 2, 4, 4, 1, $this->prefix . 'A'], $built());
    }

    /**
     * Krok Osoby se z rozhodnutí postaví znovu — osoby s adresami
     * a bankovními účty (#185 D94).
     */
    public function testRestartRebuildsThePersonsWithAddressesAndBankAccounts(): void
    {
        $this->loadSnapshot();
        $this->openAreas(self::AREA_PERSONS);
        $areas = new AreaStore($this->db);
        $areas->ensure(ConversionPlan::fromConfig($this->runtime));
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId);
        $modes = $this->areaModes();
        foreach (['fiscalYears' => AreaMode::Manual, self::ACC => AreaMode::Manual, self::AREA_PERSONS => AreaMode::Source] as $areaId => $mode) {
            $modes->change($areaId, $mode, self::USER);
        }
        $this->refresher()->refresh($this->code);
        // Návrhy schválené, osoba, kterou konektor založit neumí, se nepřevádí.
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->runtime, null, $this->connectors());
        $map = $this->map(TestSystemConnector::MAP_PERSONS);
        foreach ($this->entries(TestSystemConnector::MAP_PERSONS) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            } else {
                $decisions->skip($entry, self::USER);
            }
        }
        foreach (['fiscalYears', self::ACC] as $areaId) {
            $areas->setLocked($areaId, true, self::USER);
        }
        $this->converter()->convertAll($this->sourceRow($this->code));
        $areas->setLocked(self::AREA_PERSONS, true, self::USER);
        $persons = function (): array {
            $state = null;
            foreach ($this->converter()->status($this->sourceRow($this->code))->steps as $step) {
                if ($step->step->id === 'persons') {
                    $state = $step->state;
                }
            }
            return [
                $state,
                (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [person_id] LIKE %s AND [source_kind] IS NOT NULL', self::PERSONS, $this->prefix . '%'),
                (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [source_ref] LIKE %s', self::ADDRESSES, $this->prefix . '%'),
                (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [source_ref] LIKE %s', self::PERSON_BANK_ACCOUNTS, $this->prefix . '%'),
            ];
        };
        // Dvě osoby, dvě sídla a tři bankovní účty.
        $this->assertSame([StepState::Done, 2, 2, 3], $persons());

        // Reset cíl smaže; rozhodnutí, způsoby a zámky zůstávají.
        foreach ([self::ADDRESSES, self::PERSON_BANK_ACCOUNTS, self::PERSONS] as $table) {
            $this->db->deleteWhere($table, '[source_kind] = %s AND [source_ref] LIKE %s', 'import.testSystem', $this->prefix . '%');
        }
        $this->assertSame([StepState::LockedToConvert, 0, 0, 0], $persons());

        $config = $this->config();
        [$exit, $display] = $this->restart($this->command($config));
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_DONE, Job::PHASE_CONVERT], [$job?->state, $job?->phase]);
        $this->assertStringContainsString('persons: created 2, updated 0, archived 0, restored 0, findings 0', (string) $job->message);
        $this->assertSame([StepState::Done, 2, 2, 3], $persons());
    }

    /** Parametry zdroje dat reset nemaže — oblast bez tabulky zůstane po přestavbě vyrovnaná (D73). */
    public function testRestartKeepsTheParametersOfTheDataSource(): void
    {
        $this->loadSnapshot(configFiles: [
            TestSystemConnector::OPTIONS_FILE => '{"firstFiscalYearMonth": 4, "currency": "eur", "vatPayer": true}',
        ]);
        $this->openParameters();
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Source, self::USER);
        $this->assertTrue($this->converter()->convert($this->sourceRow($this->code), self::AREA_PARAMETERS)->isClean());
        (new AreaStore($this->db))->setLocked(self::AREA_PARAMETERS, true, self::USER);
        $this->convertedAndLocked();
        $parameters = $this->parameters();
        $this->assertSame([4, 'eur', true], array_values($parameters));
        $this->dropConverted();
        $config = $this->config();

        [$exit, $display] = $this->restart($this->command($config));
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_DONE, Job::PHASE_CONVERT], [$job?->state, $job?->phase]);
        $this->assertStringEndsWith(
            ' Converted — parameters: set 0, unchanged 3, findings 0;'
            . ' accounts: created 4, updated 0, archived 0, restored 0, findings 0;'
            . ' costCenters: created 2, updated 0, archived 0, restored 0, findings 0.',
            (string) $job->message,
        );
        $this->assertStringContainsString(': set 0, unchanged 3.', $display);
        $this->assertSame($parameters, $this->parameters());
        $this->assertTrue(self::doneUpToRecords($this->converter()->status($this->sourceRow($this->code))));
    }

    public function testFindingOfTheConversionFinishesTheJobWithAWarning(): void
    {
        $this->loadSnapshot();
        $this->convertedAndLocked();
        $this->dropConverted();
        // Klíč účtu 501 mezitím drží řádek lidí — konflikt, který zamčená oblast sama nevyřeší.
        $this->targetAccount($this->account('501'));
        $config = $this->config();

        [$exit, $display] = $this->restart($this->command($config));
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_DONE, Job::PHASE_CONVERT], [$job?->state, $job?->phase]);
        $this->assertStringContainsString(
            ' Warning: the conversion has findings — accounts: created 3, updated 0, archived 0, restored 0, findings 1.',
            (string) $job->message,
        );
        $this->assertStringContainsString("shpd-ds import-convert {$this->code} --dry-run", (string) $job->message);
        $this->assertStringContainsString('conflict', $display);
        $this->assertStringContainsString('unlock the area and change the decisions', $display);
        // Účty nejsou celé převedené, takže se krok číselníků neodemkl.
        $this->assertSame([3, 0], $this->convertedCounts());
        $status = $this->converter()->status($this->sourceRow($this->code));
        $this->assertSame(AreaState::LockedToConvert, $status->area(self::ACC)?->state);
        $this->assertSame(StepState::Locked, $status->stepOf(self::CC)?->state);
    }

    /**
     * Scénář #195 (D151–D153): schválené „stejný kód“ na záznam, který po
     * resetu nevznikne (středisko založené člověkem). Fáze `maps` přestavby
     * schválení nevrací — cíl by po resetu chyběl každé položce —, fáze
     * `convert` ho hlásí jako nález „cíl neexistuje“ a oblast nechá
     * zamčenou k převedení; Převést vše ji nepočítá (Převést ji nezmění),
     * rada vede na Odemknout a obnova map po odemčení položku vrátí
     * k rozhodnutí.
     */
    public function testApprovedSameCodeOnARowTheResetRemovesIsAFindingUntilDecidedAgain(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->convertedAndLocked();
        $this->assertSame('approved/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $this->assertSame([4, 1], $this->convertedCounts(), 'A je zmapované na řádek lidí, založilo se jen B');
        $config = $this->config();

        // Reset smaže i řádek lidí, na který položka mířila.
        $this->dropConverted();
        $this->db->deleteWhere(self::COST_CENTERS, '[code] = %s', $this->prefix . 'A');
        [$exit, $display] = $this->restart($this->command($config));
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame([Job::STATE_DONE, Job::PHASE_CONVERT], [$job?->state, $job?->phase]);
        $this->assertStringContainsString(
            ' Warning: the conversion has findings — accounts: created 4, updated 0, archived 0, restored 0, findings 0;'
            . ' costCenters: created 1, updated 0, archived 0, restored 0, findings 1.',
            (string) $job->message,
        );
        $this->assertStringContainsString('@' . $this->prefix . 'A', $display, 'nález jmenuje cíl, který chybí');
        $this->assertSame('approved/map/@A/sameCode', $this->decisions(self::CC)['A'], 'fáze maps schválení nevrací (D153)');
        $this->assertSame([4, 1], $this->convertedCounts());

        $status = $this->converter()->status($this->sourceRow($this->code));
        $area = $status->area(self::CC);
        $this->assertSame([AreaState::LockedToConvert, 1, 1], [$area?->state, $area?->findings(), $area?->targetMissingToDecide()]);
        $this->assertSame([], $status->lockedToConvert(), 'oblast držená jen položkami bez cíle se do Převést vše nepočítá');
        $this->assertSame(StepState::LockedToConvert, $status->stepOf(self::CC)?->state);
        $this->assertSame(
            NextStep::TargetMissingLocked,
            ConversionStatus::load($this->db, $this->connectors(), $this->sourceRow($this->code), ConversionPlan::fromConfig($this->runtime))->nextStep($status->focus()),
        );

        // Po odemčení obnova map schválení vrátí a položka dostane nový návrh — konektor hodnoty dává, tedy „založit“.
        (new AreaStore($this->db))->setLocked(self::CC, false, self::USER);
        $result = $this->refresher()->refresh($this->code);
        $this->assertSame(1, $result->revertedSameCode());
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['A']);
        $this->assertSame(AreaState::ToDecide, $this->converter()->status($this->sourceRow($this->code))->area(self::CC)?->state);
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
        $started = $this->jobs($config)->start(Job::KIND_REBUILD, $this->sourceId, Job::MODE_ALL, Job::ORIGIN_APP, user: 1);
        [$exit] = $this->restart($this->command($config), ['--job' => (string) $started->id]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertNull($this->jobs($config)->get($started->id)?->takenAt);
        // Úlohu po sobě uzavřít — jinak by zůstala „běžící“ do lhůty.
        $this->jobs($config)->finish($started->id, Job::STATE_FAILED, message: 'test');
    }

    public function testModeLeftWhileWaitingForTheLockDeletesNothing(): void
    {
        // #56 D11, U8: režim se ověřuje znovu pod zámkem upgradu — zdroj
        // dat, který mezitím přešel do ostrého provozu, se nemaže.
        $config = $this->config();
        $command = $this->command($config);
        $command->beforeLock = fn () => $this->config(conversion: false);

        [$exit, $display] = $this->restart($command);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('The data source is no longer in the conversion mode', $display);
        $this->assertSame([], $command->resetDb->executed);
        $this->assertSame([], $this->events, 'reset, upgrade ani mapy neběžely');

        $job = $this->jobs($config)->lastOf($this->sourceId);
        $this->assertSame(Job::STATE_FAILED, $job?->state);
        $this->assertStringContainsString('Nothing was deleted.', (string) $job->message);
        $this->assertFalse($this->lockHeld());
        $this->assertFalse(DataSourceUpgradeLock::forDataSource($this->dsPath, $this->dsPath . '/run')->isHeld());
    }

    public function testDeclinedConfirmationCreatesNoJob(): void
    {
        $config = $this->config();
        $command = $this->command($config);

        [$exit, $display] = $this->restart($command, [], ['n']);
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('Drop 2 table(s) and rebuild the conversion from the decisions? [y/N]', $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame([], $command->resetDb->executed);
        $this->assertNull($this->jobs($config)->lastOf($this->sourceId));
    }

    // ── Akce z aplikace ────────────────────────────────────────────────────

    /** Akce se švem spouštěče: skutečný odpojený proces s falešným resetem. */
    private function action(string $marker): RebuildAction
    {
        $params = $this->dsPath . '/restart-params.json';
        file_put_contents($params, json_encode([
            'dsPath' => $this->dsPath,
            'realDsPath' => $this->realDsPath,
            'marker' => $marker,
        ], JSON_THROW_ON_ERROR));
        $spawner = new JobSpawner($this->dsPath, [PHP_BINARY, (string) realpath(self::RUNNER), $params], $this->dsPath . '/imports-jobs.log');

        return new class ($spawner) extends RebuildAction {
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
                new RecordActionInput([RebuildAction::FIELD_CONFIRM => true]),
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
        $this->assertSame(Job::KIND_REBUILD, $started?->kind);
        $this->assertSame(Job::ORIGIN_APP, $started->origin);
        $this->assertFalse($action->available(RawRegistry::SOURCES, $record, $this->context($config)));
        try {
            $action->execute(RawRegistry::SOURCES, $record, new RecordActionInput([RebuildAction::FIELD_CONFIRM => true]), $this->context($config));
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
        $this->assertSame(Job::PHASE_CONVERT, $job->phase);
        $this->assertStringStartsWith('Dropped 2 table(s). Maps refreshed: ', (string) $job->message);
        $this->assertSame("DROP TABLE IF EXISTS `base_persons_persons`, `docs_core_heads`\n", (string) file_get_contents($marker));
        $this->assertNotContains(null, $this->refreshedAt());

        // Výpis procesu skončil v souboru vedle logu — poslední řádek proces
        // píše až po zápisu výsledku úlohy, proto se na něj chvíli čeká.
        $deadline = microtime(true) + 10.0;
        while (!str_contains($log, 'Rebuild complete.') && microtime(true) < $deadline) {
            usleep(50_000);
            $log = (string) @file_get_contents($this->dsPath . '/imports-jobs.log');
        }
        $this->assertStringContainsString('Rebuild complete.', $log);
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
