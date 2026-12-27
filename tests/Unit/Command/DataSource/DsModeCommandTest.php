<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsModeCommand;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDsModeCommand extends DsModeCommand
{
    public string $serverMode = 'development';
    /** Stdin je terminál — v testech napevno, aby nezáleželo na tom, odkud PHPUnit běží. */
    public bool $terminal = true;
    /** Zavolá se těsně před převzetím zámku — „jiný proces“ mezitím změní režim. */
    public ?\Closure $beforeLock = null;

    public function __construct(private readonly string $dsDir)
    {
        parent::__construct();
    }

    protected function getDataSourceDir(): string
    {
        return $this->dsDir;
    }

    protected function getServerMode(): string
    {
        return $this->serverMode;
    }

    protected function stdinIsTerminal(): bool
    {
        return $this->terminal;
    }

    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-27T10:00:00+00:00');
    }

    protected function serverSafety(): MailSafetyConfig
    {
        return MailSafetyConfig::off();
    }

    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        if ($this->beforeLock !== null) {
            ($this->beforeLock)();
        }
        return DataSourceUpgradeLock::forDataSource($dsDir, dirname($this->dsDir) . '/run');
    }

    protected function lockTimeoutSeconds(): int
    {
        return 0;
    }
}

/**
 * `shpd-ds ds-mode` (#56 D11, U5): show a přechody do zkušebního režimu
 * a do převodu. Z ostrého režimu se na produkci ptá — od té chvíle jdou data
 * smazat.
 */
class DsModeCommandTest extends TestCase
{
    private string $baseDir;
    private string $dsDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/shpd-ds-mode-cmd-' . uniqid();
        $this->dsDir = $this->baseDir . '/abcd-efgh-ijkl-mnop';
        mkdir($this->dsDir . '/config', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->dsDir . '/config', $this->baseDir . '/run'] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($dir);
        }
        @rmdir($this->dsDir);
        @rmdir($this->baseDir);
    }

    /** @param array<string, mixed> $extra */
    private function writeMainJson(array $extra = []): void
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created'       => '2026-03-12T10:00:00+01:00',
        ] + $extra, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private function raw(): string
    {
        return (string) file_get_contents($this->dsDir . '/config/main.json');
    }

    /** @return array<string, mixed> */
    private function mainJson(): array
    {
        return json_decode($this->raw(), true);
    }

    private function makeCommand(string $serverMode = 'development', bool $terminal = true): TestableDsModeCommand
    {
        $cmd = new TestableDsModeCommand($this->dsDir);
        $cmd->serverMode = $serverMode;
        $cmd->terminal = $terminal;
        $cmd->setHelperSet(new HelperSet([new QuestionHelper()]));
        return $cmd;
    }

    private function makeTester(string $serverMode = 'development', bool $terminal = true): CommandTester
    {
        return new CommandTester($this->makeCommand($serverMode, $terminal));
    }

    // ── show ────────────────────────────────────────────────────────────────

    public function testShowLiveOnAProductionServer(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester('production');

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Operating mode:        live', $display);
        $this->assertStringContainsString('Since:                 unknown', $display);
        $this->assertStringContainsString('ds-upgrade:            standard provisioning', $display);
        $this->assertStringContainsString('ds-reset:              refused (production server)', $display);
        $this->assertStringContainsString('Reset from the app:    not possible (only in the conversion mode)', $display);
        $this->assertStringContainsString('Outbound mail:         goes out (no mail safety)', $display);
    }

    public function testShowTrial(): void
    {
        $this->writeMainJson(['operatingMode' => 'trial', 'operatingModeChanged' => '2026-12-20T08:00:00Z']);
        $tester = $this->makeTester('production');

        $this->assertSame(Command::SUCCESS, $tester->execute(['mode' => 'show']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Operating mode:        trial', $display);
        $this->assertStringContainsString('Since:                 2026-12-20T08:00:00Z', $display);
        $this->assertStringContainsString('ds-reset:              allowed on this production server (trial mode)', $display);
        // U4: zkušební režim poštu nezadržuje.
        $this->assertStringContainsString('Outbound mail:         goes out (no mail safety)', $display);
    }

    public function testShowConversionHoldsMailAndAllowsResetFromTheApp(): void
    {
        $this->writeMainJson(['operatingMode' => 'conversion', 'skipProvisioning' => true]);
        $tester = $this->makeTester('production');

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Operating mode:        conversion', $display);
        $this->assertStringContainsString('ds-upgrade:            schema and system things only', $display);
        $this->assertStringContainsString('ds-reset:              allowed on this production server (conversion mode)', $display);
        $this->assertStringContainsString('Reset from the app:    possible', $display);
        $this->assertStringContainsString('Outbound mail:         drop — nothing is sent — held by the conversion mode', $display);
        $this->assertStringContainsString('[WARN] main.json has both the conversion mode and skipProvisioning', $display);
    }

    public function testShowOnADevelopmentServerAllowsReset(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('ds-reset:              allowed (development server)', $tester->getDisplay());
    }

    public function testShowReportsTheLegacyConversionKey(): void
    {
        $this->writeMainJson(['conversion' => true]);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Operating mode:        conversion', $display);
        $this->assertStringContainsString('[WARN] main.json holds the conversion mode in the older key', $display);
    }

    public function testShowReportsTheEnableResetFlagThatIsNoLongerRead(): void
    {
        // U7: samotné enableReset reset na produkci nepovolí.
        $this->writeMainJson(['enableReset' => true]);
        $tester = $this->makeTester('production');

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Operating mode:        live', $display);
        $this->assertStringContainsString('ds-reset:              refused (production server)', $display);
        $this->assertStringContainsString('[WARN] main.json still has "enableReset" — it is no longer read.', $display);
        $this->assertStringContainsString('shpd-ds ds-mode trial', $display);
    }

    public function testShowFailsOnAnInvalidValue(): void
    {
        // U2: překlep = ostrý režim a chyba.
        $this->writeMainJson(['operatingMode' => 'trail']);
        $tester = $this->makeTester('production');

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Operating mode:        live (invalid value "trail" in main.json — counts as live)', $display);
        $this->assertStringContainsString('ds-reset:              refused (production server)', $display);
        $this->assertStringContainsString('operatingMode in config/main.json is invalid', $display);
    }

    // ── přechody ────────────────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function targets(): array
    {
        return ['trial' => ['trial'], 'conversion' => ['conversion']];
    }

    #[DataProvider('targets')]
    public function testFromLiveOnADevelopmentServerNeedsNoQuestion(string $target): void
    {
        $this->writeMainJson(['purpose' => 'Zkoušení', 'enableReset' => true]);
        $tester = $this->makeTester(terminal: false);

        $this->assertSame(Command::SUCCESS, $tester->execute(['mode' => $target], ['interactive' => false]));
        $this->assertStringContainsString("Operating mode switched to {$target}. Nothing else was run.", $tester->getDisplay());

        $config = $this->mainJson();
        $this->assertSame($target, $config['operatingMode']);
        $this->assertSame('2026-12-27T10:00:00Z', $config['operatingModeChanged']);
        $this->assertSame('Zkoušení', $config['purpose'], 'ostatní klíče zůstávají');
        $this->assertArrayNotHasKey('enableReset', $config, 'zápis režimu starý klíč odebírá');
    }

    #[DataProvider('targets')]
    public function testFromLiveOnAProductionServerAsks(string $target): void
    {
        $this->writeMainJson();
        $before = $this->raw();

        $tester = $this->makeTester('production');
        $tester->setInputs(['n']);
        $this->assertSame(Command::SUCCESS, $tester->execute(['mode' => $target]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('is on a PRODUCTION server', $display);
        $this->assertStringContainsString('its data can be deleted', $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame($before, $this->raw());

        $tester = $this->makeTester('production');
        $tester->setInputs(['y']);
        $this->assertSame(Command::SUCCESS, $tester->execute(['mode' => $target]));
        $this->assertSame($target, $this->mainJson()['operatingMode']);
    }

    public function testFromLiveWithoutATerminalFailsOnAProductionServer(): void
    {
        $this->writeMainJson();
        $before = $this->raw();
        $tester = $this->makeTester('production', terminal: false);

        $this->assertSame(Command::FAILURE, $tester->execute(['mode' => 'trial'], ['interactive' => false]));
        $this->assertStringContainsString('needs a confirmation on a production server', $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    public function testFromLiveWithYesNeedsNoTerminalOnAProductionServer(): void
    {
        // Agent hostingu: `ds-mode conversion --yes` nad existujícím adresářem.
        $this->writeMainJson();
        $tester = $this->makeTester('production', terminal: false);

        $this->assertSame(Command::SUCCESS, $tester->execute(['mode' => 'conversion', '--yes' => true], ['interactive' => false]));
        $this->assertSame('conversion', $this->mainJson()['operatingMode']);
    }

    public function testFromTrialToConversionNeedsNoQuestionEvenOnProduction(): void
    {
        $this->writeMainJson(['operatingMode' => 'trial']);
        $tester = $this->makeTester('production', terminal: false);

        $this->assertSame(Command::SUCCESS, $tester->execute(['mode' => 'conversion'], ['interactive' => false]));
        $display = $tester->getDisplay();
        $this->assertStringNotContainsString('PRODUCTION', $display);
        $this->assertStringContainsString('Outbound mail and sales registration messages are held', $display);
        $this->assertSame('conversion', $this->mainJson()['operatingMode']);
    }

    public function testFromConversionToTrialIsRefused(): void
    {
        $this->writeMainJson(['operatingMode' => 'conversion']);
        $before = $this->raw();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['mode' => 'trial', '--yes' => true]));
        $this->assertStringContainsString('cannot go to the trial mode — it has no default data of Shipard', $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    #[DataProvider('targets')]
    public function testSameModeIsUnchanged(string $target): void
    {
        $this->writeMainJson(['operatingMode' => $target, 'operatingModeChanged' => '2026-12-01T00:00:00Z']);
        $before = $this->raw();
        $tester = $this->makeTester('production', terminal: false);

        $this->assertSame(Command::SUCCESS, $tester->execute(['mode' => $target], ['interactive' => false]));
        $this->assertStringContainsString("unchanged — the data source is already in the {$target} mode.", $tester->getDisplay());
        $this->assertSame($before, $this->raw(), 'ani čas změny se nepřepisuje');
    }

    public function testLegacyConversionKeyCountsAsTheConversionMode(): void
    {
        $this->writeMainJson(['conversion' => true]);
        $before = $this->raw();

        $tester = $this->makeTester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['mode' => 'conversion']));
        $this->assertStringContainsString('unchanged', $tester->getDisplay());
        $this->assertSame($before, $this->raw());

        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['mode' => 'trial']));
    }

    public function testModeChangedBeforeTheLockIsNotOverwritten(): void
    {
        // Zdroj dat mezi kontrolou a zámkem přešel jinam — nic se nezapíše.
        $this->writeMainJson();
        $cmd = $this->makeCommand();
        $cmd->beforeLock = fn () => $this->writeMainJson(['operatingMode' => 'conversion']);
        $tester = new CommandTester($cmd);

        $this->assertSame(Command::FAILURE, $tester->execute(['mode' => 'trial']));
        $this->assertStringContainsString('changed meanwhile (it is conversion now) — nothing was written', $tester->getDisplay());
        $this->assertSame('conversion', $this->mainJson()['operatingMode']);
    }

    public function testHeldLockRefusesTheSwitch(): void
    {
        $this->writeMainJson();
        $before = $this->raw();
        $lockPath = $this->baseDir . '/run/' . DataSourceUpgradeLock::FILE_PREFIX . 'abcd-efgh-ijkl-mnop.lock';
        mkdir(dirname($lockPath), 0755, true);
        $other = fopen($lockPath, 'c');
        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));

        try {
            $tester = $this->makeTester();
            $this->assertSame(Command::FAILURE, $tester->execute(['mode' => 'trial']));
            $this->assertStringContainsString('Another upgrade or module change of this data source is still running', $tester->getDisplay());
            $this->assertSame($before, $this->raw());
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
    }

    public function testLiveIsNotAPlainSwitch(): void
    {
        $this->writeMainJson(['operatingMode' => 'trial']);
        $before = $this->raw();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['mode' => 'live']));
        $this->assertStringContainsString('Going live is not a plain switch', $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    public function testUnknownModeAndMissingDataSource(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['mode' => 'demo']));
        $this->assertStringContainsString("Unknown mode 'demo'", $tester->getDisplay());

        unlink($this->dsDir . '/config/main.json');
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Not a Shipard data source directory', $tester->getDisplay());
    }
}
