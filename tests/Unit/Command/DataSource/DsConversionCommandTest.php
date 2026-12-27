<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsConversionCommand;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDsConversionCommand extends DsConversionCommand
{
    public string $serverMode = 'development';
    /** Stdin je terminál — v testech napevno, aby nezáleželo na tom, odkud PHPUnit běží. */
    public bool $terminal = true;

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

    protected function serverSafety(): MailSafetyConfig
    {
        return MailSafetyConfig::off();
    }

    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($dsDir, dirname($this->dsDir) . '/run');
    }

    protected function lockTimeoutSeconds(): int
    {
        return 0;
    }
}

/**
 * `shpd-ds ds-conversion` — zastaralý alias `ds-mode` na jedno vydání
 * (#56 D11, U5): `show` a `on` dělají totéž co `ds-mode` a `ds-mode
 * conversion` a vypíšou náhradu; `off` už nic nemění a končí chybou, která
 * odkáže na `ds-mode live` (#56 D13).
 */
class DsConversionCommandTest extends TestCase
{
    private string $baseDir;
    private string $dsDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/shpd-ds-conversion-cmd-' . uniqid();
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

    private function makeTester(string $serverMode = 'development', bool $terminal = true): CommandTester
    {
        $cmd = new TestableDsConversionCommand($this->dsDir);
        $cmd->serverMode = $serverMode;
        $cmd->terminal = $terminal;
        $cmd->setHelperSet(new HelperSet([new QuestionHelper()]));
        return new CommandTester($cmd);
    }

    // ── show ────────────────────────────────────────────────────────────────

    public function testShowOffOnADevelopmentServer(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('ds-conversion is deprecated — use: shpd-ds ds-mode', $display);
        $this->assertStringContainsString('Operating mode:        live', $display);
        $this->assertStringContainsString('ds-upgrade:            standard provisioning', $display);
        $this->assertStringContainsString('ds-reset:              allowed (development server)', $display);
        $this->assertStringContainsString('Reset from the app:    not possible (only in the conversion mode)', $display);
    }

    public function testShowOnAProductionServer(): void
    {
        $this->writeMainJson(['conversion' => true]);
        $tester = $this->makeTester('production');

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'show']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Operating mode:        conversion', $display);
        $this->assertStringContainsString('ds-upgrade:            schema and system things only', $display);
        $this->assertStringContainsString('ds-reset:              allowed on this production server (conversion mode)', $display);
        $this->assertStringContainsString('Reset from the app:    possible', $display);
    }

    public function testShowOffOnAProductionServerRefusesTheReset(): void
    {
        $this->writeMainJson(['skipProvisioning' => true]);
        $tester = $this->makeTester('production');

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('ds-upgrade:            provisioning off (skipProvisioning — 1:1 import)', $display);
        $this->assertStringContainsString('ds-reset:              refused (production server)', $display);
    }

    public function testShowWarnsAboutBothFlags(): void
    {
        $this->writeMainJson(['conversion' => true, 'skipProvisioning' => true]);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('[WARN] main.json has both the conversion mode and skipProvisioning', $tester->getDisplay());
    }

    // ── on ──────────────────────────────────────────────────────────────────

    public function testOnWritesTheFlagWithoutAskingOnADevelopmentServer(): void
    {
        $this->writeMainJson(['purpose' => 'Cíl převodu']);
        $tester = $this->makeTester(terminal: false);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'on'], ['interactive' => false]));
        $this->assertStringContainsString('Operating mode switched to conversion. Nothing else was run.', $tester->getDisplay());

        $config = $this->mainJson();
        $this->assertSame('conversion', $config['operatingMode']);
        $this->assertSame('Cíl převodu', $config['purpose'], 'ostatní klíče zůstávají');
    }

    public function testOnWhenAlreadyOnChangesNothing(): void
    {
        $this->writeMainJson(['conversion' => true]);
        $before = $this->raw();
        $tester = $this->makeTester('production', terminal: false);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'on'], ['interactive' => false]));
        $this->assertStringContainsString('unchanged', $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    public function testOnAsksOnAProductionServerAndDeclineAborts(): void
    {
        $this->writeMainJson();
        $before = $this->raw();
        $tester = $this->makeTester('production');
        $tester->setInputs(['n']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'on']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString("Data source 'Test DS' (abcd-efgh-ijkl-mnop) is on a PRODUCTION server.", $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame($before, $this->raw());
    }

    public function testOnConfirmedOnAProductionServerWritesTheFlag(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester('production');
        $tester->setInputs(['y']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'on']));
        $this->assertSame('conversion', $this->mainJson()['operatingMode']);
    }

    public function testOnWithoutATerminalFailsOnAProductionServer(): void
    {
        $this->writeMainJson();
        $before = $this->raw();

        $tester = $this->makeTester('production');
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'on'], ['interactive' => false]));
        $this->assertStringContainsString('needs a confirmation on a production server', $tester->getDisplay());
        $this->assertSame($before, $this->raw());

        // Přesměrovaný stdin (`echo y |`) dotaz nezodpoví.
        $tester = $this->makeTester('production', terminal: false);
        $tester->setInputs(['y']);
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'on']));
        $this->assertStringNotContainsString('Switch to the conversion mode?', $tester->getDisplay(), 'dotaz se vůbec nepoloží');
        $this->assertSame($before, $this->raw());
    }

    public function testOnWithYesNeedsNoTerminalOnAProductionServer(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester('production', terminal: false);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'on', '--yes' => true], ['interactive' => false]));
        $this->assertSame('conversion', $this->mainJson()['operatingMode']);
    }

    // ── off ─────────────────────────────────────────────────────────────────

    /** @return array<string, array{array<string, mixed>}> */
    public static function modesForOff(): array
    {
        return [
            'conversion' => [['operatingMode' => 'conversion']],
            'legacy conversion key' => [['conversion' => true]],
            'trial' => [['operatingMode' => 'trial']],
            'live' => [[]],
        ];
    }

    /**
     * `off` už režim převodu neukončí (#56 D13, U10): fronty z doby převodu by
     * po zapnutí cronu odešly ven. Nic nemění a odkáže na `ds-mode live`.
     *
     * @param array<string, mixed> $main
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('modesForOff')]
    public function testOffChangesNothingAndPointsToDsModeLive(array $main): void
    {
        $this->writeMainJson($main + ['purpose' => 'Cíl převodu']);
        $before = $this->raw();
        $tester = $this->makeTester('production', terminal: false);

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'off'], ['interactive' => false]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('ds-conversion off no longer ends the conversion mode — nothing was changed', $display);
        $this->assertStringContainsString('shpd-ds ds-mode live', $display);
        $this->assertSame($before, $this->raw());
        $this->assertFileDoesNotExist($this->dsDir . '/config/state.json');
    }

    public function testUnknownActionFails(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'toggle']));
        $this->assertStringContainsString("Unknown action 'toggle'", $tester->getDisplay());
    }

    public function testOutsideADataSourceDirectoryFails(): void
    {
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Not a Shipard data source directory', $tester->getDisplay());
    }
}
