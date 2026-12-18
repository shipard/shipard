<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Command\DataSource\DsMailSafetyCommand;
use Shipard\Core\Mail\MailSafetyConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class TestableDsMailSafetyCommand extends DsMailSafetyCommand
{
    /** @param array<string, mixed> $serverData Dekódovaný `server.json`. */
    public function __construct(private readonly string $dsDir, private readonly array $serverData)
    {
        parent::__construct();
    }

    protected function getDataSourceDir(): string
    {
        return $this->dsDir;
    }

    protected function serverSafety(): MailSafetyConfig
    {
        return MailSafetyConfig::fromServerData($this->serverData);
    }
}

/**
 * `shpd-ds ds-mail-safety` (#191 D32, D33): show / set / unset — jediný zápis
 * sekce `mail.safety` zdroje dat. Zdroj dat pojistku serveru jen zpřísňuje.
 */
class DsMailSafetyCommandTest extends TestCase
{
    private const RELAY = ['host' => 'smtp.example.com', 'port' => 587, 'username' => 'relay-user'];

    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd-ds-mail-safety-cmd-' . uniqid();
        mkdir($this->dsDir . '/config', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dsDir . '/config/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dsDir . '/config');
        @rmdir($this->dsDir);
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

    /** @param array<string, mixed> $serverData Výchozí: produkční server bez pojistky (`off`). */
    private function tester(array $serverData = ['mode' => 'production']): CommandTester
    {
        return new CommandTester(new TestableDsMailSafetyCommand($this->dsDir, $serverData));
    }

    // ── show ────────────────────────────────────────────────────────────────

    public function testShowWithoutSectionOnAnOffServer(): void
    {
        $this->writeMainJson();
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Server:\s+off \(default, no mail\.safety in server\.json\)/', $display);
        $this->assertMatchesRegularExpression('/Data source:\s+no mail\.safety in main\.json/', $display);
        $this->assertMatchesRegularExpression('/Effective:\s+off — from the server/', $display);
        $this->assertStringNotContainsString('[WARN]', $display);
    }

    public function testShowSaysTheSectionApplies(): void
    {
        $this->writeMainJson(['mail' => ['safety' => ['mode' => 'redirect', 'redirectTo' => 'testy@example.com']]]);
        $tester = $this->tester();

        $tester->execute(['action' => 'show']);
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Data source:\s+redirect → testy@example\.com \(configured in main\.json\)/', $display);
        $this->assertMatchesRegularExpression('/Effective:\s+redirect → testy@example\.com — from the mail\.safety section of the data source/', $display);
    }

    public function testShowWarnsAboutAnIgnoredSection(): void
    {
        $this->writeMainJson(['mail' => ['safety' => ['mode' => 'redirect', 'redirectTo' => 'testy@example.com']]]);
        $tester = $this->tester(['mode' => 'development']);

        $tester->execute([]);
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Effective:\s+drop — nothing is sent — from the server/', $display);
        $this->assertStringContainsString('[WARN] the mail.safety section of the data source is ignored', $display);
    }

    public function testShowInTheConversionMode(): void
    {
        $this->writeMainJson(['conversion' => true]);
        $tester = $this->tester();

        $tester->execute([]);
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Conversion mode:\s+on/', $display);
        $this->assertMatchesRegularExpression('/Effective:\s+drop — nothing is sent — from the conversion mode of the data source/', $display);
    }

    public function testShowJson(): void
    {
        $this->writeMainJson(['conversion' => true, 'mail' => ['safety' => ['mode' => 'allowlist', 'allow' => ['@example.com']]]]);
        $tester = $this->tester(['mode' => 'development', 'mail' => ['safety' => ['mode' => 'redirect', 'redirectTo' => 'dev@example.com']]]);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('redirect', $data['server']['mode']);
        $this->assertSame('allowlist', $data['dataSource']['mode']);
        $this->assertSame(['@example.com'], $data['dataSource']['allow']);
        $this->assertTrue($data['conversion']);
        $this->assertSame('redirect', $data['effective']['mode']);
        $this->assertSame('server', $data['effective']['scope']);
        $this->assertSame('overridden', $data['unused']);
    }

    public function testShowReportsAnInvalidSection(): void
    {
        $this->writeMainJson(['mail' => ['safety' => ['mode' => 'redirect']]]);
        $tester = $this->tester();

        $tester->execute([]);
        $display = $tester->getDisplay();
        $this->assertStringContainsString("(invalid) — 'mail.safety.redirectTo' is required for mode 'redirect'", $display);
        $this->assertMatchesRegularExpression('/Effective:\s+drop — nothing is sent — the mail\.safety section of the data source is invalid/', $display);
    }

    // ── set ─────────────────────────────────────────────────────────────────

    public function testSetWritesTheSectionAndKeepsTheRelay(): void
    {
        $this->writeMainJson(['purpose' => 'Cíl převodu', 'mail' => ['relay' => self::RELAY]]);
        $tester = $this->tester();

        $exit = $tester->execute(['action' => 'set', 'mode' => 'redirect', '--redirect-to' => ' Testy@Example.com ']);

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $config = $this->mainJson();
        $this->assertSame(['mode' => 'redirect', 'redirectTo' => 'Testy@Example.com'], $config['mail']['safety']);
        $this->assertSame(self::RELAY, $config['mail']['relay']);
        $this->assertSame('Cíl převodu', $config['purpose']);
        $this->assertStringContainsString('Effective: redirect → Testy@Example.com — from the mail.safety section of the data source', $tester->getDisplay());
    }

    public function testSetAllowlistNormalizesEntries(): void
    {
        $this->writeMainJson();
        $tester = $this->tester();

        $exit = $tester->execute([
            'action' => 'set', 'mode' => 'allowlist',
            '--allow' => ['@Example.com', 'Jan@example.org'], '--redirect-to' => 'testy@example.com',
        ]);

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertSame(
            ['mode' => 'allowlist', 'redirectTo' => 'testy@example.com', 'allow' => ['@example.com', 'jan@example.org']],
            $this->mainJson()['mail']['safety'],
        );
    }

    public function testSetOnAServerWithSafetyWarnsThatTheSectionIsIgnored(): void
    {
        $this->writeMainJson();
        $tester = $this->tester(['mode' => 'development']);

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'set', 'mode' => 'drop']));
        $this->assertSame(['mode' => 'drop'], $this->mainJson()['mail']['safety']);
        $this->assertStringContainsString('[WARN] the mail.safety section of the data source is ignored', $tester->getDisplay());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidSets(): iterable
    {
        yield 'unknown mode'            => [['mode' => 'loose'], "'mail.safety.mode' must be one of"];
        yield 'redirect without target' => [['mode' => 'redirect'], "'mail.safety.redirectTo' is required"];
        yield 'invalid redirect target' => [['mode' => 'redirect', '--redirect-to' => 'not-an-address'], 'is not a valid e-mail address'];
        yield 'allowlist without allow' => [['mode' => 'allowlist'], "'mail.safety.allow' is required"];
        yield 'invalid allow entry'     => [['mode' => 'allowlist', '--allow' => ['example.com']], 'is neither an e-mail address nor an @domain'];
    }

    /** @param array<string, mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSets')]
    public function testInvalidSetWritesNothing(array $args, string $problem): void
    {
        $this->writeMainJson(['mail' => ['relay' => self::RELAY]]);
        $before = $this->raw();
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'set'] + $args));
        $this->assertStringContainsString($problem, $tester->getDisplay());
        $this->assertStringContainsString('nothing was written', $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    public function testSetOffIsRefused(): void
    {
        $this->writeMainJson(['mail' => ['safety' => ['mode' => 'drop']]]);
        $before = $this->raw();
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'set', 'mode' => 'off']));
        $this->assertStringContainsString("Mode 'off' cannot be written", $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    public function testSetWithoutModeFails(): void
    {
        $this->writeMainJson();
        $before = $this->raw();
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'set']));
        $this->assertSame($before, $this->raw());
    }

    // ── unset ───────────────────────────────────────────────────────────────

    public function testUnsetRemovesTheSectionAndKeepsTheRelay(): void
    {
        $this->writeMainJson(['mail' => ['relay' => self::RELAY, 'safety' => ['mode' => 'drop']]]);
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'unset']));
        $this->assertSame(['relay' => self::RELAY], $this->mainJson()['mail']);
        $this->assertStringContainsString('Effective: off — from the server', $tester->getDisplay());
    }

    public function testUnsetRemovesAnEmptyMailSection(): void
    {
        $this->writeMainJson(['mail' => ['safety' => ['mode' => 'drop']]]);

        $this->tester()->execute(['action' => 'unset']);

        $this->assertArrayNotHasKey('mail', $this->mainJson());
    }

    public function testUnsetInTheConversionModeSaysDropStays(): void
    {
        $this->writeMainJson(['conversion' => true, 'mail' => ['safety' => ['mode' => 'redirect', 'redirectTo' => 'testy@example.com']]]);
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'unset']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Effective: drop — nothing is sent — from the conversion mode of the data source', $display);
        $this->assertStringContainsString('The conversion mode keeps mail held (drop)', $display);
    }

    public function testUnsetWithoutSectionChangesNothing(): void
    {
        $this->writeMainJson();
        $before = $this->raw();
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'unset']));
        $this->assertStringContainsString('unchanged', $tester->getDisplay());
        $this->assertSame($before, $this->raw());
    }

    // ── ostatní ─────────────────────────────────────────────────────────────

    public function testUnknownActionFails(): void
    {
        $this->writeMainJson();
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'loosen']));
        $this->assertStringContainsString("Unknown action 'loosen'", $tester->getDisplay());
    }

    public function testOutsideADataSourceDirectoryFails(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Not a Shipard data source directory', $tester->getDisplay());
    }
}
