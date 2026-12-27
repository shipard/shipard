<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsModeCommand;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\DataSource\GoLive;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Module\Test\GoLiveHandlers\ScriptedHandler;
use Shipard\Tests\Unit\Core\DataSource\FakeGoLiveEnvironment;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDsModeLiveCommand extends DsModeCommand
{
    public bool $terminal = true;
    public int $upgradeExit = 0;
    public int $upgradeRuns = 0;

    public function __construct(private readonly string $dsDir, private readonly FakeGoLiveEnvironment $env)
    {
        parent::__construct();
    }

    protected function getDataSourceDir(): string
    {
        return $this->dsDir;
    }

    protected function stdinIsTerminal(): bool
    {
        return $this->terminal;
    }

    protected function lockTimeoutSeconds(): int
    {
        return 0;
    }

    protected function createGoLive(string $dsDir): GoLive
    {
        return new GoLive($dsDir, $this->env);
    }

    protected function runUpgrade(OutputInterface $output): int
    {
        $this->upgradeRuns++;
        $output->writeln('(ds-upgrade output)');
        return $this->upgradeExit;
    }
}

/**
 * `shpd-ds ds-mode live` (#56 D13, U10, U11, U16, U17, U19): volby dat, výpis
 * plánu, potvrzení a věty po výsledku. Postup sám hlídá `GoLiveTest` — tady
 * je příkaz nad skutečnou službou s okolím z testu.
 */
class DsModeLiveCommandTest extends TestCase
{
    private const DS_ID = 'abcd-efgh-ijkl-mnop';

    private string $tmp;
    private string $dsDir;
    private string $logPath;
    private FakeGoLiveEnvironment $env;
    private TestableDsModeLiveCommand $command;
    /** @var list<string> co provedl reset nad databází */
    private array $dbEvents = [];

    protected function setUp(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            dirname(__DIR__, 4) . '/modules',
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        ScriptedHandler::reset();
        ErrorLogger::resetForTesting();
        $this->logPath = sys_get_temp_dir() . '/shpd-ds-mode-live-' . uniqid() . '.log';
        ErrorLogger::setLogPath($this->logPath);

        $this->tmp = sys_get_temp_dir() . '/shpd_ds_mode_live_' . uniqid();
        $this->dsDir = $this->tmp . '/data-sources/' . self::DS_ID;
        mkdir($this->dsDir . '/config', 0755, true);

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getAllTableNames')->willReturn(['core_system_settings', 'core_system_users', 'docs_core_heads', 'base_persons_persons']);
        $db->method('fetchAll')->willReturnCallback(static fn (mixed ...$args): array => str_contains((string) $args[0], 'information_schema')
            ? [['table_name' => 'docs_core_heads', 'table_rows' => 120], ['table_name' => 'base_persons_persons', 'table_rows' => 30]]
            : [['key' => 'app.name'], ['key' => 'app.theme'], ['key' => 'economy.accountChart']]);
        $db->method('executeSQL')->willReturnCallback(function (string $sql): void {
            $this->dbEvents[] = $sql;
        });
        $keep = ModuleDefinition::fromArray([
            'id' => 'test.keep', 'name' => 'x',
            'tables' => ['core_system_settings', 'core_system_users'],
            'keepOnReset' => ['core_system_settings', 'core_system_users'],
        ]);

        $this->env = new FakeGoLiveEnvironment($this->dsDir, $this->tmp . '/run', $db, new DataSourceReset($db, [$keep], $this->dsDir));
        $this->env->modules = [ModuleDefinition::fromArray([
            'id' => 'test.goLiveHandlers',
            'name' => 'Scripted',
            'goLiveHandlers' => [['class' => ScriptedHandler::class]],
        ])];
        $this->command = new TestableDsModeLiveCommand($this->dsDir, $this->env);
        $this->command->setHelperSet(new HelperSet([new QuestionHelper()]));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
        ErrorLogger::resetForTesting();
        @unlink($this->logPath);
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** @param array<string, mixed> $extra */
    private function writeMain(array $extra): void
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode($extra + [
            'id' => self::DS_ID, 'name' => 'Test DS', 'database_name' => 'd', 'database_user' => 'u', 'created' => '2026-12-01',
        ]));
    }

    /** @return array<string, mixed> */
    private function main(): array
    {
        return json_decode((string) file_get_contents($this->dsDir . '/config/main.json'), true);
    }

    /** @param array<string, mixed> $state */
    private function writeState(array $state): void
    {
        file_put_contents($this->dsDir . '/config/state.json', json_encode($state + ['version' => 1, 'state' => 'active']));
    }

    private function state(): DataSourceState
    {
        return DataSourceState::load($this->dsDir);
    }

    private function conversion(array $extra = []): void
    {
        $this->writeMain(['operatingMode' => 'conversion'] + $extra);
        $this->writeState(['cron' => false]);
    }

    private function files(): string
    {
        return file_get_contents($this->dsDir . '/config/main.json') . '|' . @file_get_contents($this->dsDir . '/config/state.json');
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $inputs odpovědi na dotazy
     * @return array{int, string}
     */
    private function live(array $options = [], array $inputs = [], bool $terminal = true): array
    {
        $this->command->terminal = $terminal;
        $tester = new CommandTester($this->command);
        $tester->setInputs($inputs);
        $exit = $tester->execute(['mode' => 'live'] + $options, ['interactive' => $terminal]);
        return [$exit, $tester->getDisplay()];
    }

    // ── plán a --dry-run (U11) ──────────────────────────────────────────────

    public function testDryRunShowsThePlanAndChangesNothing(): void
    {
        $this->conversion();
        ScriptedHandler::$check = [GoLiveFinding::info('Messages waiting: 3', 3), GoLiveFinding::warning('Rebuild ends')];
        $before = $this->files();

        [$exit, $display] = $this->live(['--dry-run' => true], terminal: false);

        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('Data source: Test DS (' . self::DS_ID . ')', $display);
        $this->assertStringContainsString('conversion → live', $display);
        $this->assertStringContainsString('Data:            stay as they are', $display);
        $this->assertStringContainsString('adds the default data of Shipard that the conversion did not create', $display);
        $this->assertStringContainsString('Periodic jobs:   switched on', $display);
        $this->assertStringContainsString('Outbound mail:   goes out to real recipients (no mail safety)', $display);
        $this->assertStringContainsString('[INFO]  test.goLiveHandlers: Messages waiting: 3', $display);
        $this->assertStringContainsString('[WARN]  test.goLiveHandlers: Rebuild ends', $display);
        $this->assertStringContainsString('Dry run — nothing was changed.', $display);
        $this->assertStringNotContainsString('PRODUCTION', $display);
        $this->assertSame($before, $this->files());
        $this->assertSame(0, $this->command->upgradeRuns);
    }

    public function testDryRunWithABlockFails(): void
    {
        $this->conversion();
        ScriptedHandler::$check = [GoLiveFinding::block('Conversion job running', 1)];
        $before = $this->files();

        [$exit, $display] = $this->live(['--dry-run' => true]);

        $this->assertSame(Command::FAILURE, $exit, 'skript pozná, že přechod teď nejde');
        $this->assertStringContainsString('[BLOCK] test.goLiveHandlers: Conversion job running', $display);
        $this->assertStringContainsString('Dry run — nothing was changed.', $display);
        $this->assertSame($before, $this->files());
    }

    public function testPlanWarnsLoudlyAboutTheOwnMailSafetyThatStays(): void
    {
        $this->conversion(['mail' => ['safety' => ['mode' => 'redirect', 'redirectTo' => 'testy@firma.cz']]]);

        [, $display] = $this->live(['--dry-run' => true]);

        $this->assertStringContainsString('redirect → testy@firma.cz — mail.safety of the data source stays', $display);
        $this->assertStringContainsString('after going live mail still does NOT reach real recipients', $display);
        $this->assertStringContainsString('shpd-ds ds-mail-safety unset', $display);
    }

    public function testPlanNamesTheMailSafetyOfTheServer(): void
    {
        $this->conversion();
        $this->env->serverSafety = MailSafetyConfig::fromServerData(['mode' => 'development']);

        [, $display] = $this->live(['--dry-run' => true]);

        $this->assertStringContainsString('drop — nothing is sent — mail safety of the server', $display);
        $this->assertStringNotContainsString('ds-mail-safety unset', $display, 'sekce zdroje dat by nepomohla');
    }

    public function testPlanOfAnEmptyStartSaysWhatIsDeletedAndWhatStays(): void
    {
        $this->writeMain(['operatingMode' => 'trial', 'origin' => 'dataset-seed it-servis']);
        $this->env->production = true;

        [$exit, $display] = $this->live(['--empty' => true, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('PRODUCTION server', $display);
        $this->assertStringContainsString('trial → live', $display);
        $this->assertStringContainsString('deleted — 2 tables (about 150 rows) and 2 company settings; users, sign-in, API keys, AI, mail senders, print texts and the look stay', $display);
        $this->assertStringContainsString("sample dataset 'it-servis'", $display);
        $this->assertStringContainsString('Periodic jobs:   stay on', $display);
        $this->assertSame([], $this->dbEvents);
    }

    // ── volby dat (U10) ─────────────────────────────────────────────────────

    public function testBothDataOptionsAreAnError(): void
    {
        $this->conversion();

        [$exit, $display] = $this->live(['--keep-data' => true, '--empty' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('either --keep-data or --empty', $display);
    }

    public function testConversionCannotStartEmpty(): void
    {
        $this->conversion();
        $before = $this->files();

        [$exit, $display] = $this->live(['--empty' => true, '--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('goes live with its data', $display);
        $this->assertStringContainsString('import-start-over', $display);
        $this->assertSame($before, $this->files());
    }

    /** @return array<string, array{array<string, bool>}> */
    public static function withoutEmpty(): array
    {
        return ['--keep-data' => [['--keep-data' => true]], 'no option' => [[]]];
    }

    /** @param array<string, bool> $options */
    #[DataProvider('withoutEmpty')]
    public function testSampleDatasetGoesLiveOnlyEmpty(array $options): void
    {
        $this->writeMain(['operatingMode' => 'trial', 'origin' => 'dataset-seed it-servis']);
        $before = $this->files();

        [$exit, $display] = $this->live($options + ['--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString("holds the sample dataset 'it-servis'", $display);
        $this->assertStringContainsString('--empty', $display);
        $this->assertSame($before, $this->files());
    }

    public function testTrialWithoutSampleDataAsksWhatHappensToTheData(): void
    {
        $this->writeMain(['operatingMode' => 'trial']);

        // Volba „keep“, pak potvrzení přechodu.
        [$exit, $display] = $this->live([], ['keep', 'y']);

        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('What happens to the data of this trial data source?', $display);
        $this->assertStringContainsString('Data:            stay as they are', $display);
        $this->assertStringContainsString('The data source is live', $display);
        $this->assertArrayNotHasKey('operatingMode', $this->main());
        $this->assertSame([], $this->dbEvents);
    }

    public function testTrialWithoutSampleDataCanStartEmptyFromTheQuestion(): void
    {
        $this->writeMain(['operatingMode' => 'trial']);

        [$exit, $display] = $this->live([], ['empty', 'y']);

        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('Delete all the data and take the data source into live operation?', $display);
        $this->assertStringContainsString('It starts empty', $display);
        $this->assertNotSame([], $this->dbEvents);
    }

    public function testTrialWithoutSampleDataNeedsAnOptionWithoutATerminal(): void
    {
        $this->writeMain(['operatingMode' => 'trial']);
        $before = $this->files();

        // Ani --yes volbu dat nenahradí.
        [$exit, $display] = $this->live(['--yes' => true], terminal: false);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('--keep-data (the data stay) or --empty', $display);
        $this->assertSame($before, $this->files());

        [$exit, $display] = $this->live(['--keep-data' => true, '--yes' => true], terminal: false);
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertArrayNotHasKey('operatingMode', $this->main());
    }

    public function testDryRunOfAnUndecidedTrialShowsThePlanWithoutAsking(): void
    {
        $this->writeMain(['operatingMode' => 'trial']);

        [$exit, $display] = $this->live(['--dry-run' => true], terminal: false);

        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('not decided — choose --keep-data or --empty', $display);
        $this->assertStringNotContainsString('What happens to the data', $display);
    }

    // ── potvrzení ───────────────────────────────────────────────────────────

    public function testGoingLiveAsksAndDeclineChangesNothing(): void
    {
        $this->conversion();
        $before = $this->files();

        [$exit, $display] = $this->live([], ['n']);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('Take the data source into live operation? [y/N]', $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame($before, $this->files());
        $this->assertSame(0, $this->command->upgradeRuns);
    }

    public function testConfirmedConversionGoesLive(): void
    {
        $this->conversion();
        ScriptedHandler::$check = [GoLiveFinding::info('Messages waiting: 3', 3)];

        [$exit, $display] = $this->live([], ['y']);

        $this->assertSame(Command::SUCCESS, $exit, $display);
        // Kroky v pořadí, jak je služba provádí.
        $order = [
            '→ Maintenance on — the data source is closed',
            '→ Closing what belongs to the conversion mode',
            '→ Writing the live mode to config/main.json',
            '→ Running ds-upgrade',
            '(ds-upgrade output)',
            '→ Periodic jobs on, maintenance off',
            'The data source is live: periodic jobs are on and the maintenance is over.',
            'The way back leads only through: shpd-ds ds-mode trial',
        ];
        $position = 0;
        foreach ($order as $line) {
            $found = strpos($display, $line, $position);
            $this->assertNotFalse($found, "chybí nebo je mimo pořadí: {$line}\n{$display}");
            $position = $found;
        }
        $this->assertStringNotContainsString('Deleting the data', $display);
        $this->assertArrayNotHasKey('operatingMode', $this->main());
        $this->assertTrue($this->state()->isCronEnabled());
        $this->assertFalse($this->state()->isMaintenanceActive());
        $this->assertSame(1, $this->command->upgradeRuns);
    }

    public function testYesSkipsTheQuestionButNotTheChecks(): void
    {
        $this->conversion();
        [$exit, $display] = $this->live(['--yes' => true], terminal: false);
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringNotContainsString('[y/N]', $display);

        // Blok nepřebije ani --yes.
        $this->conversion();
        ScriptedHandler::$check = [GoLiveFinding::block('Conversion job running', 1)];
        $before = $this->files();
        [$exit, $display] = $this->live(['--yes' => true], terminal: false);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('cannot go live', $display);
        $this->assertSame($before, $this->files());
    }

    public function testWithoutATerminalGoingLiveNeedsYes(): void
    {
        $this->conversion();
        $before = $this->files();

        [$exit, $display] = $this->live([], terminal: false);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('needs a confirmation — run the command in a terminal, or pass --yes', $display);
        $this->assertSame($before, $this->files());
    }

    public function testEmptyStartOnProductionWantsTheIdTyped(): void
    {
        $this->writeMain(['operatingMode' => 'trial', 'origin' => 'dataset-seed it-servis']);
        $this->env->production = true;
        $before = $this->files();

        // „y“ nestačí.
        [$exit, $display] = $this->live(['--empty' => true], ['y']);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('Type the data source ID (' . self::DS_ID . ')', $display);
        $this->assertStringContainsString('the ID does not match, nothing was changed', $display);
        $this->assertSame($before, $this->files());
        $this->assertSame([], $this->dbEvents);

        [$exit, $display] = $this->live(['--empty' => true], [self::DS_ID]);
        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('→ Deleting the data and the company settings', $display);
        $this->assertStringContainsString('It starts empty — the setup guide asks for the company settings again.', $display);
        $this->assertNotSame([], $this->dbEvents);
        $this->assertSame('realCopy', $this->main()['dataClass']);
    }

    public function testEmptyStartOnADevelopmentServerAsksYesNo(): void
    {
        $this->writeMain(['operatingMode' => 'trial', 'origin' => 'dataset-seed it-servis']);

        [$exit, $display] = $this->live(['--empty' => true], ['y']);

        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('Delete all the data and take the data source into live operation? [y/N]', $display);
        $this->assertStringNotContainsString('Type the data source ID', $display);
    }

    // ── ostrý zdroj dat (U17, U19) ──────────────────────────────────────────

    public function testLiveDataSourceIsUnchanged(): void
    {
        $this->writeMain([]);
        $before = $this->files();

        [$exit, $display] = $this->live(['--empty' => true, '--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('unchanged — the data source is already live.', $display);
        $this->assertStringNotContainsString('[WARN]', $display);
        $this->assertSame($before, $this->files());
        $this->assertSame([], $this->dbEvents, 'ostrému zdroji dat --empty nic nesmaže');
    }

    public function testLiveDataSourceWithCronOffIsToldHowToSwitchItOn(): void
    {
        $this->writeMain([]);
        $this->writeState(['cron' => false, 'changedBy' => 'cli']);
        $before = $this->files();

        [$exit, $display] = $this->live(['--yes' => true]);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('Periodic jobs are off', $display);
        $this->assertStringContainsString('shpd-ds ds-state cron --on', $display);
        $this->assertSame($before, $this->files(), 'cron mohl vypnout správce schválně — příkaz ho nezapíná');
    }

    public function testFailedUpgradeSaysHowToFinishAndTheNextRunFinishesWithoutAsking(): void
    {
        $this->conversion();
        $this->command->upgradeExit = 1;

        [$exit, $display] = $this->live(['--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString("The step 'upgrade' failed: ds-upgrade ended with exit code 1", $display);
        $this->assertStringContainsString('already live but NOT finished: it stays in maintenance', $display);
        $this->assertStringContainsString('finish the transition with: shpd-ds ds-mode live', $display);
        $this->assertTrue($this->state()->isMaintenanceActive());
        $this->assertFalse($this->state()->isCronEnabled());

        // Druhé spuštění: bez dotazu (ani bez --yes a bez terminálu) dokončí ds-upgrade a otevře zdroj dat.
        $this->command->upgradeExit = 0;
        [$exit, $display] = $this->live([], terminal: false);

        $this->assertSame(Command::SUCCESS, $exit, $display);
        $this->assertStringContainsString('an interrupted transition is finished', $display);
        $this->assertStringNotContainsString('[y/N]', $display);
        $this->assertStringNotContainsString('Closing what belongs', $display);
        $this->assertStringContainsString('The data source is live', $display);
        $this->assertFalse($this->state()->isMaintenanceActive());
        $this->assertTrue($this->state()->isCronEnabled());
        $this->assertSame(2, $this->command->upgradeRuns);
    }

    // ── selhání před změnou režimu (U14, U16) ───────────────────────────────

    public function testUnsettledQueueSaysTheModeWasNotChanged(): void
    {
        $this->conversion();
        ScriptedHandler::$finish = [[GoLiveFinding::block('Unsettled messages: 1', 1)]];

        [$exit, $display] = $this->live(['--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('[BLOCK] test.goLiveHandlers: Unsettled messages: 1', $display);
        $this->assertStringContainsString('Something of the conversion mode could not be closed — the mode was NOT changed.', $display);
        $this->assertStringContainsString('The maintenance is off again.', $display);
        $this->assertSame('conversion', $this->main()['operatingMode']);
        $this->assertFalse($this->state()->isMaintenanceActive());
        $this->assertSame(0, $this->command->upgradeRuns);
    }

    public function testFailureAfterTheResetSaysTheDataSourceIsEmpty(): void
    {
        $this->writeMain(['operatingMode' => 'trial', 'origin' => 'dataset-seed it-servis']);
        // Zápis `main.json` selže až po resetu.
        ScriptedHandler::$observer = function (string $phase): void {
            if ($phase === 'finish' && !is_dir($this->dsDir . '/config/main.json.tmp')) {
                mkdir($this->dsDir . '/config/main.json.tmp');
            }
        };

        [$exit, $display] = $this->live(['--empty' => true, '--yes' => true]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString("The step 'config' failed", $display);
        $this->assertStringContainsString('The mode was NOT changed — the data source stays in the trial mode.', $display);
        $this->assertStringContainsString('The reset already ran: the data source is EMPTY', $display);
        $this->assertStringContainsString('shpd-ds ds-upgrade', $display);
        $this->assertStringContainsString('shpd-ds ds-mode live --empty', $display);
        $this->assertStringContainsString('The maintenance is off again.', $display);
        $this->assertSame('trial', $this->main()['operatingMode']);
    }

    public function testChangeSinceThePlanAndHeldLockChangeNothing(): void
    {
        // Jiný proces mezi plánem a zámkem přepne režim.
        $this->writeMain(['operatingMode' => 'trial']);
        ScriptedHandler::$observer = function (): void {
            ScriptedHandler::$observer = null;
            $this->writeMain(['operatingMode' => 'conversion']);
        };
        [$exit, $display] = $this->live(['--keep-data' => true, '--yes' => true]);
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('changed since the plan was shown — nothing was changed. Run the command again.', $display);
        $this->assertSame('conversion', $this->main()['operatingMode']);
        $this->assertSame(0, $this->command->upgradeRuns);

        // Zámek drží jiný proces.
        @mkdir($this->tmp . '/run', 0755, true);
        $other = fopen($this->tmp . '/run/' . DataSourceUpgradeLock::FILE_PREFIX . self::DS_ID . '.lock', 'c');
        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));
        $before = $this->files();
        try {
            [$exit, $display] = $this->live(['--yes' => true]);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('Another upgrade or module change of this data source is still running', $display);
        $this->assertSame($before, $this->files());
    }

    // ── nápověda (U19) ──────────────────────────────────────────────────────

    public function testHelpSaysTheWayBackLeadsOnlyThroughTrial(): void
    {
        $definition = $this->command->getDefinition();

        $this->assertStringContainsString('live [--keep-data | --empty] [--dry-run] [--yes]', $this->command->getDescription());
        $this->assertStringContainsString('the way back from live is only ds-mode trial', $this->command->getDescription());
        foreach (['keep-data', 'empty', 'dry-run', 'yes'] as $option) {
            $this->assertTrue($definition->hasOption($option), $option);
        }
    }
}
