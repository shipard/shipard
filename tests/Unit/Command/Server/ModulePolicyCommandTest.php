<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Command\Server;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Command\Server\ModulePolicyCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class TestableModulePolicyCommand extends ModulePolicyCommand
{
    public function __construct(private readonly string $dir)
    {
        parent::__construct();
    }

    protected function getServerConfigPath(): string
    {
        return $this->dir . '/etc/server.json';
    }

    protected function getDataSourcesDir(): string
    {
        return $this->dir . '/data-sources';
    }

    protected function getMainModulesPath(): string
    {
        return $this->dir . '/main';
    }
}

/** shpd-server module-policy (#201 D3, D6). */
class ModulePolicyCommandTest extends TestCase
{
    private const string DS_A = 'aaaa-aaaa-aaaa-aaaa';
    private const string DS_B = 'bbbb-bbbb-bbbb-bbbb';
    private const string DS_NONE = 'zzzz-zzzz-zzzz-zzzz';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shpd-module-policy-' . uniqid();
        mkdir($this->dir . '/etc', 0755, true);
        $this->module('main', 'install.base');
        $this->module('main', 'facility.core', ['kind' => 'addon', 'name' => 'Facility']);
        $this->module('main', 'hosting.legacy', ['kind' => 'addon', 'restricted' => true]);
        $this->module('extra', 'custacme.reporting', ['name' => 'Acme reporting']);
        $this->module('extra', 'install.acme');
        $this->dataSource(self::DS_A, ['install.base']);
        $this->dataSource(self::DS_B, ['install.base']);
        $this->serverJson();
    }

    protected function tearDown(): void
    {
        chmod($this->dir . '/etc', 0755);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @param array<string, mixed> $extra */
    private function module(string $root, string $id, array $extra = []): void
    {
        $dir = $this->dir . '/' . $root . '/' . str_replace('.', '/', $id);
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode(['id' => $id] + $extra + ['name' => $id]));
    }

    /** @param list<string> $modules */
    private function dataSource(string $id, array $modules): void
    {
        $dir = $this->dir . '/data-sources/' . $id . '/config';
        is_dir($dir) || mkdir($dir, 0755, true);
        file_put_contents($dir . '/main.json', json_encode([
            'id' => $id, 'name' => 'DS', 'database_name' => 'd', 'database_user' => 'u', 'created' => '2026-01-01',
            'modules' => $modules,
        ]));
    }

    private function serverJson(mixed $policy = null): string
    {
        $raw = (string) json_encode([
            'host' => 'localhost', 'port' => 3306, 'admin_user' => 'root', 'admin_password' => 'secret-value',
            'mode' => 'production', 'extraModulesPath' => [$this->dir . '/extra'],
        ] + ($policy === null ? [] : ['modulePolicy' => $policy]));
        file_put_contents($this->dir . '/etc/server.json', $raw);
        return $raw;
    }

    private function raw(): string
    {
        return (string) file_get_contents($this->dir . '/etc/server.json');
    }

    /** @return array{int, string} */
    private function runPolicy(string ...$args): array
    {
        $input = [];
        $positional = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '--')));
        foreach (['action', 'module'] as $i => $name) {
            if (isset($positional[$i])) {
                $input[$name] = $positional[$i];
            }
        }
        if (count($positional) > 2) {
            $input['data-sources'] = array_slice($positional, 2);
        }
        if (in_array('--json', $args, true)) {
            $input['--json'] = true;
        }
        $tester = new CommandTester(new TestableModulePolicyCommand($this->dir));
        $exit = $tester->execute($input);
        $this->assertStringNotContainsString('secret-value', $tester->getDisplay());
        return [$exit, $tester->getDisplay()];
    }

    /** @return array<string, list<string>> */
    private function allow(): array
    {
        return json_decode($this->raw(), true)['modulePolicy']['allow'];
    }

    // ── allow ───────────────────────────────────────────────────────────────

    public function testAllowStoresTheDataSourcesAndKeepsOtherKeys(): void
    {
        $before = json_decode($this->serverJson(), true);

        [$exit, $display] = $this->runPolicy('allow', 'custacme.reporting', self::DS_A);
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('✓ custacme.reporting: allowed for ' . self::DS_A, $display);

        $this->runPolicy('allow', 'custacme.reporting', self::DS_A, self::DS_B);
        $this->runPolicy('allow', 'hosting.legacy', self::DS_B);

        $this->assertSame(
            $before + ['modulePolicy' => ['allow' => ['custacme.reporting' => [self::DS_A, self::DS_B], 'hosting.legacy' => [self::DS_B]]]],
            json_decode($this->raw(), true),
        );
    }

    public function testAllowAsteriskReplacesTheListAndThenNothingChanges(): void
    {
        $this->serverJson(['allow' => ['custacme.reporting' => [self::DS_A]]]);

        $this->assertSame(Command::SUCCESS, $this->runPolicy('allow', 'custacme.reporting', '*')[0]);
        $this->assertSame(['custacme.reporting' => ['*']], $this->allow());

        $before = $this->raw();
        [$exit, $display] = $this->runPolicy('allow', 'custacme.reporting', self::DS_B);
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('already allowed for every data source', $display);
        $this->assertSame($before, $this->raw());
    }

    public function testAllowForADataSourceThatDoesNotExistOnlyWarns(): void
    {
        [$exit, $display] = $this->runPolicy('allow', 'custacme.reporting', self::DS_NONE);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('⚠ ' . self::DS_NONE . ': no such data source on this server', $display);
        $this->assertSame(['custacme.reporting' => [self::DS_NONE]], $this->allow());
    }

    /** @param list<string> $args */
    #[DataProvider('refusals')]
    public function testRefusalsWriteNothing(array $args, string $message): void
    {
        $before = $this->serverJson(['allow' => ['hosting.legacy' => ['*']]]);

        [$exit, $display] = $this->runPolicy(...$args);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString($message, $display);
        $this->assertSame($before, $this->raw());
    }

    /** @return array<string, array{list<string>, string}> */
    public static function refusals(): array
    {
        return [
            'neznámý modul'           => [['allow', 'custacme.gone', '*'], 'not found in any module root'],
            'běžný doplněk'           => [['allow', 'facility.core', '*'], 'not governed by the policy'],
            'instalační modul'        => [['allow', 'install.acme', '*'], 'is an install module'],
            'rozvinutá hvězdička'     => [['allow', 'custacme.reporting', 'README.md', 'src'], "write '*' in quotes"],
            'prefix ID'               => [['allow', 'custacme.reporting', 'aaaa-a'], 'is not a data source ID'],
            'hvězdička s ID'          => [['allow', 'custacme.reporting', '*', self::DS_A], "either '*' or a list"],
            'tvar ID modulu'          => [['allow', 'reporting', '*'], 'is not a module ID'],
            'bez zdroje dat'          => [['allow', 'custacme.reporting'], 'Give a module ID'],
            'jedno ID z hvězdičky'    => [['revoke', 'hosting.legacy', self::DS_A], 'a single one cannot be excluded'],
            'neznámá akce'            => [['deny', 'custacme.reporting', '*'], "Unknown action 'deny'"],
            'list s argumentem'       => [['list', 'custacme.reporting'], 'list takes no arguments'],
            '--json mimo list'        => [['allow', 'custacme.reporting', '*', '--json'], '--json is only for list'],
        ];
    }

    public function testInvalidSectionIsNotOverwritten(): void
    {
        $before = $this->serverJson(['allow' => ['custacme.reporting' => ['*'], 'hosting.legacy' => 'all']]);

        foreach (['allow', 'revoke'] as $action) {
            [$exit, $display] = $this->runPolicy($action, 'custacme.reporting', '*');
            $this->assertSame(Command::FAILURE, $exit);
            $this->assertStringContainsString('✗ modulePolicy.allow.hosting.legacy', $display);
            $this->assertStringContainsString('nothing was written', $display);
        }
        $this->assertSame($before, $this->raw());
    }

    public function testWriteFailureIsReportedAndKeepsTheFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root zapíše kamkoli');
        }
        $before = $this->raw();
        chmod($this->dir . '/etc', 0555);

        [$exit, $display] = $this->runPolicy('allow', 'custacme.reporting', '*');

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('was not changed', $display);
        $this->assertStringContainsString('run it with sudo', $display);
        $this->assertSame($before, $this->raw());
    }

    // ── revoke ──────────────────────────────────────────────────────────────

    public function testRevokeOfTheLastDataSourceRemovesTheModule(): void
    {
        $this->serverJson(['allow' => ['custacme.reporting' => [self::DS_A, self::DS_B], 'hosting.legacy' => ['*']]]);

        $this->runPolicy('revoke', 'custacme.reporting', self::DS_A);
        $this->assertSame(['custacme.reporting' => [self::DS_B], 'hosting.legacy' => ['*']], $this->allow());

        $this->runPolicy('revoke', 'custacme.reporting', self::DS_B);
        $this->assertSame(['hosting.legacy' => ['*']], $this->allow());

        $this->runPolicy('revoke', 'hosting.legacy', '*');
        $this->assertStringContainsString('"allow": {}', $this->raw(), 'prázdné allow zůstává objektem');
        $this->assertSame(Command::SUCCESS, $this->runPolicy('list')[0]);
    }

    public function testRevokeAsteriskClearsAListToo(): void
    {
        $this->serverJson(['allow' => ['custacme.reporting' => [self::DS_A, self::DS_B]]]);
        $this->assertSame(Command::SUCCESS, $this->runPolicy('revoke', 'custacme.reporting', '*')[0]);
        $this->assertSame([], $this->allow());
    }

    public function testRevokeOfWhatIsNotAllowedChangesNothing(): void
    {
        $before = $this->serverJson(['allow' => ['custacme.reporting' => [self::DS_A]]]);

        foreach ([['custacme.reporting', self::DS_B], ['hosting.legacy', self::DS_A]] as [$module, $dsId]) {
            [$exit, $display] = $this->runPolicy('revoke', $module, $dsId);
            $this->assertSame(Command::SUCCESS, $exit);
            $this->assertStringContainsString('unchanged', $display);
        }
        $this->assertSame($before, $this->raw());
    }

    public function testRevokeWorksForAModuleThatIsGone(): void
    {
        $this->serverJson(['allow' => ['custacme.gone' => [self::DS_A]]]);
        $this->assertSame(Command::SUCCESS, $this->runPolicy('revoke', 'custacme.gone', self::DS_A)[0]);
        $this->assertSame([], $this->allow());
    }

    /** D6: modul zůstane zapnutý a příkaz řekne kde. */
    public function testRevokeSaysWhereTheModuleStaysEnabled(): void
    {
        $this->serverJson(['allow' => ['custacme.reporting' => ['*']]]);
        $this->dataSource(self::DS_B, ['install.base', 'custacme.reporting']);

        $display = $this->runPolicy('revoke', 'custacme.reporting', '*')[1];

        $this->assertStringContainsString('⚠ ' . self::DS_B . ': the module stays enabled', $display);
        $this->assertStringNotContainsString('⚠ ' . self::DS_A, $display);
        $this->assertStringContainsString('"custacme.reporting"', (string) file_get_contents($this->dir . '/data-sources/' . self::DS_B . '/config/main.json'));
    }

    // ── list ────────────────────────────────────────────────────────────────

    public function testListShowsPermissionsAndFindings(): void
    {
        $this->serverJson(['allow' => ['custacme.reporting' => [self::DS_A], 'custacme.gone' => ['*']]]);
        $this->dataSource(self::DS_B, ['install.base', 'custacme.reporting']);

        [$exit, $display] = $this->runPolicy();

        $this->assertSame(Command::SUCCESS, $exit, 'varování exit nemění');
        $this->assertMatchesRegularExpression('/custacme\.reporting\s*\|\s*Acme reporting\s*\|\s*' . self::DS_A . '/', $display);
        $this->assertMatchesRegularExpression('/custacme\.gone\s*\|\s*\?\s*\|\s*\* \(every data source\)/', $display);
        $this->assertStringContainsString('⚠ custacme.gone: allowed, but no module root contains it', $display);
        $this->assertStringContainsString('⚠ ' . self::DS_B . ': module custacme.reporting is enabled without permission', $display);
    }

    public function testListWithoutASection(): void
    {
        [$exit, $display] = $this->runPolicy('list');
        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('nothing is allowed', $display);
    }

    public function testListJson(): void
    {
        $this->dataSource(self::DS_B, ['hosting.legacy']);
        [$exit, $display] = $this->runPolicy('list', '--json');

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertStringContainsString('"allow": {}', $display);
        $this->assertSame([
            'allow' => [],
            'problems' => [],
            'unknownModules' => [],
            'enabledWithoutPermission' => [['dataSource' => self::DS_B, 'module' => 'hosting.legacy']],
            'modulesError' => null,
        ], json_decode($display, true));
    }

    public function testListReportsAnInvalidSectionAndUnusableModules(): void
    {
        $this->serverJson('all');
        [$exit, $display] = $this->runPolicy('list');
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('✗ modulePolicy must be an object', $display);
        $this->assertStringContainsString('nothing is allowed', $display);

        $this->serverJson();
        exec('rm -rf ' . escapeshellarg($this->dir . '/extra'));
        [$exit, $display] = $this->runPolicy('list');
        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('✗ modules cannot be loaded', $display);
    }

    public function testMissingServerConfigIsAnError(): void
    {
        unlink($this->dir . '/etc/server.json');
        $this->assertSame(Command::FAILURE, $this->runPolicy('list')[0]);
    }
}
