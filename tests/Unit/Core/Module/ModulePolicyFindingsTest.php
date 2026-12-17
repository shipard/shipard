<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModulePolicy;
use Shipard\Core\Module\ModulePolicyFindings;

/** Nesoulad politiky modulů serveru se zdroji dat (#201 D5, D6). */
class ModulePolicyFindingsTest extends TestCase
{
    private const string DS_A = 'aaaa-aaaa-aaaa-aaaa';
    private const string DS_B = 'bbbb-bbbb-bbbb-bbbb';

    private string $tmpDir;
    private ModulePathResolver $resolver;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd-policy-findings-' . uniqid();
        $this->module('main', 'install.base');
        $this->module('main', 'facility.core', ['kind' => 'addon']);
        $this->module('main', 'hosting.legacy', ['kind' => 'addon', 'restricted' => true]);
        $this->module('extra', 'custacme.reporting');
        $this->module('extra', 'custacme.suite', ['dependencies' => ['custacme.reporting']]);
        $this->module('extra', 'install.acme');
        $this->resolver = new ModulePathResolver([$this->tmpDir . '/main', $this->tmpDir . '/extra']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    /** @param array<string, mixed> $extra */
    private function module(string $root, string $id, array $extra = []): void
    {
        $dir = $this->tmpDir . '/' . $root . '/' . str_replace('.', '/', $id);
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode(['id' => $id, 'name' => $id] + $extra));
    }

    /** @param array<string, list<string>> $direct */
    private function compute(mixed $section, array $direct): ModulePolicyFindings
    {
        return ModulePolicyFindings::compute(
            ModulePolicy::fromArray($section),
            ModuleLoader::loadAllModules($this->resolver),
            $this->resolver,
            $direct,
        );
    }

    public function testReportsGovernedDirectModulesWithoutPermission(): void
    {
        $findings = $this->compute(
            ['allow' => ['custacme.reporting' => [self::DS_A]]],
            [
                self::DS_A => ['install.base', 'custacme.reporting', 'hosting.legacy'],
                self::DS_B => ['install.acme', 'facility.core', 'custacme.reporting', 'custacme.reporting', 'gone.module'],
            ],
        );

        $this->assertSame([
            ['dataSource' => self::DS_A, 'module' => 'hosting.legacy'],
            ['dataSource' => self::DS_B, 'module' => 'custacme.reporting'],
        ], $findings->enabledWithoutPermission);
        $this->assertSame([], $findings->problems);
        $this->assertSame([], $findings->unknownModules);
    }

    /** D5: povolený modul kryje i svou závislost; nezapnutý a nepovolený modul se nehlásí. */
    public function testAllowedModulesAndTheirDependenciesAreFine(): void
    {
        $findings = $this->compute(
            ['allow' => ['custacme.suite' => ['*'], 'hosting.legacy' => [self::DS_A]]],
            [self::DS_A => ['custacme.suite', 'hosting.legacy'], self::DS_B => ['custacme.suite']],
        );

        $this->assertSame([], $findings->enabledWithoutPermission);
        $this->assertSame([], $findings->unknownModules);
    }

    public function testReportsPermissionForAModuleOutsideTheRoots(): void
    {
        $findings = $this->compute(['allow' => ['custacme.gone' => ['*'], 'custacme.suite' => ['*']]], []);
        $this->assertSame(['custacme.gone'], $findings->unknownModules);
    }

    public function testInvalidSectionReportsOnlyItsProblems(): void
    {
        $findings = $this->compute(['allow' => '*'], [self::DS_A => ['custacme.reporting']]);

        $this->assertCount(1, $findings->problems);
        $this->assertSame([], $findings->enabledWithoutPermission);
    }

    public function testDirectModulesSkipUnusableConfigs(): void
    {
        foreach (['ok' => self::DS_A, 'broken' => null] as $name => $id) {
            mkdir("{$this->tmpDir}/ds/{$name}/config", 0755, true);
            file_put_contents("{$this->tmpDir}/ds/{$name}/config/main.json", $id === null ? '{' : json_encode([
                'id' => $id, 'name' => 'DS', 'database_name' => 'd', 'database_user' => 'u', 'created' => '2026-01-01',
                'modules' => ['install.base', 42],
            ]));
        }

        $this->assertSame(
            [self::DS_A => ['install.base']],
            ModulePolicyFindings::directModules(["{$this->tmpDir}/ds/ok", "{$this->tmpDir}/ds/broken", "{$this->tmpDir}/ds/none"]),
        );
    }
}
