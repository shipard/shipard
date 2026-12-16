<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsTimezoneCommand;
use Shipard\Core\Module\ModulePathResolver;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDsTimezoneCommand extends DsTimezoneCommand
{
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

    /** Data zemí z repozitáře — nikdy server.json stroje. */
    protected function getModulePathResolver(): ModulePathResolver
    {
        return new ModulePathResolver([dirname(__DIR__, 4) . '/modules']);
    }

    protected function stdinIsTerminal(): bool
    {
        return $this->terminal;
    }
}

/**
 * `shpd-ds ds-timezone` (#179 D2): show / set — změna zóny uložené časy
 * nepřevádí, proto se ptá; zafixování dosavadní výchozí zóny země se neptá.
 */
class DsTimezoneCommandTest extends TestCase
{
    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd-ds-timezone-cmd-' . uniqid();
        mkdir($this->dsDir . '/config', 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dsDir));
    }

    /** @param array<string, mixed> $extra */
    private function writeMainJson(array $extra = []): void
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'country'       => 'cz',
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

    private function makeTester(bool $terminal = true): CommandTester
    {
        $cmd = new TestableDsTimezoneCommand($this->dsDir);
        $cmd->terminal = $terminal;
        $cmd->setHelperSet(new HelperSet([new QuestionHelper()]));
        return new CommandTester($cmd);
    }

    // ── show ────────────────────────────────────────────────────────────────

    public function testShowTheCountryDefault(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Time zone:\s+Europe\/Prague/', $display);
        $this->assertStringContainsString("country (default time zone of country 'cz'; main.json has no timeZone)", $display);
        $this->assertMatchesRegularExpression('/Now:\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} \+0[12]:00/', $display);
    }

    public function testShowTheConfiguredZone(): void
    {
        $this->writeMainJson(['timeZone' => 'Europe/London']);
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'show']));
        $this->assertMatchesRegularExpression('/Time zone:\s+Europe\/London/', $tester->getDisplay());
        $this->assertStringContainsString('config (config/main.json timeZone)', $tester->getDisplay());
    }

    public function testShowAnInvalidZoneFailsWithTheWayOut(): void
    {
        $this->writeMainJson(['timeZone' => 'Nowhere/City']);
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString("timeZone 'Nowhere/City' in config/main.json is not a valid IANA time zone name", $tester->getDisplay());
        $this->assertStringContainsString('shpd-ds ds-timezone set', $tester->getDisplay());
    }

    // ── set ─────────────────────────────────────────────────────────────────

    public function testSetTheCountryDefaultPinsItWithoutAsking(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester(terminal: false);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'set', 'zone' => 'Europe/Prague'], ['interactive' => false]));
        $this->assertSame('Europe/Prague', $this->mainJson()['timeZone']);
        $this->assertStringContainsString('Time zone set to Europe/Prague (config).', $tester->getDisplay());
        $this->assertStringContainsString('nothing shifts', $tester->getDisplay());
        $this->assertSame('cz', $this->mainJson()['country'], 'ostatní klíče zůstávají');
    }

    public function testSetTheSameConfiguredZoneChangesNothing(): void
    {
        $this->writeMainJson(['timeZone' => 'Europe/Prague']);
        $before = $this->raw();
        $tester = $this->makeTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'set', 'zone' => 'Europe/Prague']));
        $this->assertStringContainsString('unchanged', $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    public function testChangeAsksAndDeclineAborts(): void
    {
        $this->writeMainJson();
        $before = $this->raw();
        $tester = $this->makeTester();
        $tester->setInputs(['n']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'set', 'zone' => 'Europe/London']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString("Data source 'Test DS' (abcd-efgh-ijkl-mnop): time zone Europe/Prague → Europe/London.", $display);
        $this->assertStringContainsString('Stored times are NOT converted', $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame($before, $this->raw());
    }

    public function testChangeConfirmedWritesTheZoneAndWarns(): void
    {
        $this->writeMainJson(['timeZone' => 'Europe/Prague']);
        $tester = $this->makeTester();
        $tester->setInputs(['y']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'set', 'zone' => 'Europe/London']));
        $this->assertSame('Europe/London', $this->mainJson()['timeZone']);
        $this->assertStringContainsString('Stored times were not converted', $tester->getDisplay());
    }

    public function testChangeWithoutATerminalNeedsYes(): void
    {
        $this->writeMainJson();
        $before = $this->raw();

        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'set', 'zone' => 'Europe/London'], ['interactive' => false]));
        $this->assertStringContainsString('needs a confirmation', $tester->getDisplay());
        $this->assertSame($before, $this->raw());

        // Přesměrovaný vstup dotaz zodpovědět nesmí.
        $tester = $this->makeTester(terminal: false);
        $tester->setInputs(['y']);
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'set', 'zone' => 'Europe/London']));
        $this->assertSame($before, $this->raw());

        $tester = $this->makeTester(terminal: false);
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'set', 'zone' => 'Europe/London', '--yes' => true], ['interactive' => false]));
        $this->assertSame('Europe/London', $this->mainJson()['timeZone']);
    }

    public function testSetRepairsAnInvalidZone(): void
    {
        $this->writeMainJson(['timeZone' => 'Nowhere/City']);
        $tester = $this->makeTester();
        $tester->setInputs(['y']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'set', 'zone' => 'Europe/Prague']));
        $this->assertStringContainsString('time zone (invalid) → Europe/Prague', $tester->getDisplay());
        $this->assertSame('Europe/Prague', $this->mainJson()['timeZone']);
    }

    public function testSetRejectsAnInvalidZone(): void
    {
        $this->writeMainJson();
        $before = $this->raw();

        foreach (['Nowhere/City', '+02:00', 'CET', 'europe/prague'] as $zone) {
            $tester = $this->makeTester();
            $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'set', 'zone' => $zone, '--yes' => true]), $zone);
            $this->assertStringContainsString('is not a valid IANA time zone name', $tester->getDisplay(), $zone);
        }
        $tester = $this->makeTester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'set']));
        $this->assertStringContainsString('Missing time zone', $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    public function testUnknownActionFails(): void
    {
        $this->writeMainJson();
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'convert']));
        $this->assertStringContainsString("Unknown action 'convert'", $tester->getDisplay());
    }

    public function testOutsideADataSourceDirectoryFails(): void
    {
        $tester = $this->makeTester();

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Not a Shipard data source directory', $tester->getDisplay());
    }
}
