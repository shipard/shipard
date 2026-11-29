<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\AddonPlan;
use Shipard\Core\Module\AddonRuleException;
use Shipard\Core\Module\DataSourceAddons;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;

/**
 * Pravidla zapnutí a vypnutí doplňku na jednom místě (#178 D3) — tatáž,
 * která dřív žila v `ds-module` (`DsModuleCommandTest` je dál hlídá přes
 * příkaz). Moduly jsou z dočasných kořenů: hlavní a další.
 */
class DataSourceAddonsTest extends TestCase
{
    private string $tmpDir;
    private string $mainRoot;
    private string $extraRoot;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd-ds-addons-' . uniqid();
        $this->mainRoot = $this->tmpDir . '/modules';
        $this->extraRoot = $this->tmpDir . '/extra';
        mkdir($this->mainRoot, 0755, true);
        mkdir($this->extraRoot, 0755, true);

        $this->makeModule($this->mainRoot, 'install.base', ['core.system'], name: 'Base installation');
        $this->makeModule($this->mainRoot, 'core.system');
        $this->makeModule($this->mainRoot, 'core.mail', ['core.system']);
        $this->makeModule($this->mainRoot, 'facility.core', ['core.system'], addon: true, name: 'Facility management');
        $this->makeModule($this->mainRoot, 'facility.rooms', ['facility.core'], addon: true, name: 'Rooms');
        $this->makeModule($this->mainRoot, 'facility.meters', ['facility.core', 'facility.shared'], addon: true);
        $this->makeModule($this->mainRoot, 'facility.shared', ['core.system'], addon: true);
        $this->makeModule($this->mainRoot, 'facility.broken', ['nope.missing'], addon: true);
        $this->makeModule($this->mainRoot, 'facility.cycleA', ['facility.cycleB'], addon: true);
        $this->makeModule($this->mainRoot, 'facility.cycleB', ['facility.cycleA'], addon: true);
        $this->makeModule($this->extraRoot, 'custacme.reporting', ['core.system'], name: 'Acme reporting');
        $this->makeModule($this->extraRoot, 'custacme.addon', [], addon: true, name: 'Acme add-on');
        $this->makeModule($this->extraRoot, 'install.acme', ['core.system']);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmpDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /** @param list<string> $dependencies */
    private function makeModule(string $root, string $id, array $dependencies = [], bool $addon = false, ?string $name = null): void
    {
        [$group, $module] = explode('.', $id);
        $dir = $root . '/' . $group . '/' . $module;
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode(
            ['id' => $id, 'name' => $name ?? $id, 'description' => "About {$id}", 'dependencies' => $dependencies]
            + ($addon ? ['kind' => 'addon'] : []),
        ));
    }

    /** @param list<mixed> $direct */
    private function addons(array $direct = ['install.base']): DataSourceAddons
    {
        $resolver = new ModulePathResolver([$this->mainRoot, $this->extraRoot]);
        return new DataSourceAddons(ModuleLoader::loadAllModules($resolver), $direct, $resolver);
    }

    private function rule(callable $call): AddonRuleException
    {
        try {
            $call();
        } catch (AddonRuleException $e) {
            return $e;
        }
        $this->fail('expected AddonRuleException');
    }

    // ── snapshot ────────────────────────────────────────────────────────────

    public function testSnapshotListsDirectActiveAndAvailableModules(): void
    {
        $snapshot = $this->addons(['install.base', 'facility.rooms'])->snapshot();

        $this->assertSame(['install.base', 'facility.rooms'], $snapshot['direct']);
        $this->assertSame(
            ['core.system', 'facility.core', 'facility.rooms', 'install.base'],
            array_column($snapshot['active'], 'id'),
        );
        $byId = array_column($snapshot['active'], null, 'id');
        $this->assertSame(
            ['id' => 'facility.core', 'name' => 'Facility management', 'kind' => 'addon', 'direct' => false, 'extraRoot' => false],
            $byId['facility.core'],
        );
        $this->assertTrue($byId['facility.rooms']['direct']);
        $this->assertSame('install', $byId['install.base']['kind']);

        // Dostupné: neaktivní doplňky (i z dalšího kořene) a neaktivní moduly
        // z dalších kořenů; jádro ani instalační moduly ne.
        $this->assertSame(
            ['custacme.addon', 'facility.broken', 'facility.cycleA', 'facility.cycleB', 'facility.meters', 'facility.shared'],
            array_column($snapshot['availableAddons'], 'id'),
        );
        $this->assertSame(
            ['id' => 'custacme.addon', 'name' => 'Acme add-on', 'description' => 'About custacme.addon', 'extraRoot' => true],
            $snapshot['availableAddons'][0],
        );
        $this->assertSame(
            [['id' => 'custacme.reporting', 'name' => 'Acme reporting', 'description' => 'About custacme.reporting']],
            $snapshot['availableExtraModules'],
        );
        $this->assertSame([], $snapshot['errors']);
    }

    public function testSnapshotAddonsCarryStateAndDependents(): void
    {
        $snapshot = $this->addons(['install.base', 'facility.rooms', 'custacme.addon'])->snapshot();
        $addons = array_column($snapshot['addons'], null, 'id');

        // Všechny doplňky ze všech kořenů, i zapnuté; jádro ne.
        $this->assertSame(
            ['custacme.addon', 'facility.broken', 'facility.core', 'facility.cycleA', 'facility.cycleB', 'facility.meters', 'facility.rooms', 'facility.shared'],
            array_keys($addons),
        );

        $this->assertSame(DataSourceAddons::STATE_ENABLED, $addons['facility.rooms']['state']);
        $this->assertSame([], $addons['facility.rooms']['requiredBy']);
        $this->assertSame(DataSourceAddons::STATE_DEPENDENCY, $addons['facility.core']['state']);
        $this->assertSame(['facility.rooms'], $addons['facility.core']['requiredBy']);
        $this->assertSame(DataSourceAddons::STATE_DISABLED, $addons['facility.meters']['state']);
        $this->assertSame([], $addons['facility.meters']['requiredBy']);
        $this->assertSame(DataSourceAddons::STATE_ENABLED, $addons['custacme.addon']['state']);
        $this->assertTrue($addons['custacme.addon']['extraRoot']);
        $this->assertFalse($addons['facility.core']['extraRoot']);
        $this->assertInstanceOf(ModuleDefinition::class, $addons['facility.core']['definition']);
    }

    public function testSnapshotReportsResolverErrorsAndIgnoresRepeatedOrInvalidDirectIds(): void
    {
        $snapshot = $this->addons(['install.base', 'gone.module', 'install.base', 42])->snapshot();

        $this->assertSame(['install.base', 'gone.module'], $snapshot['direct']);
        $this->assertSame(["Warning: module 'gone.module' not found, skipping"], $snapshot['errors']);
    }

    // ── enable ──────────────────────────────────────────────────────────────

    public function testEnableAddonAppendsIt(): void
    {
        $plan = $this->addons()->planEnable('facility.rooms');

        $this->assertSame(AddonPlan::ENABLE, $plan->action);
        $this->assertSame('facility.rooms', $plan->moduleId);
        $this->assertSame(['install.base', 'facility.rooms'], $plan->modules);
        $this->assertSame([], $plan->warnings);
        $this->assertSame([], $plan->deactivated);
    }

    public function testEnableModuleFromExtraRoot(): void
    {
        $this->assertSame(
            ['install.base', 'custacme.reporting'],
            $this->addons()->planEnable('custacme.reporting')->modules,
        );
    }

    public function testEnableUnknownModule(): void
    {
        $e = $this->rule(fn () => $this->addons()->planEnable('nope.nothing'));
        $this->assertSame(AddonRuleException::NOT_FOUND, $e->rule);
        $this->assertSame('nope.nothing', $e->moduleId);
    }

    /** @return array<string, array{string}> */
    public static function installModules(): array
    {
        return ['main root' => ['install.base'], 'extra root' => ['install.acme']];
    }

    #[DataProvider('installModules')]
    public function testEnableInstallModuleIsRefused(string $id): void
    {
        $this->assertSame(
            AddonRuleException::INSTALL_MODULE,
            $this->rule(fn () => $this->addons(['core.system'])->planEnable($id))->rule,
        );
    }

    public function testEnableCoreModuleIsRefusedEvenWhenActive(): void
    {
        $this->assertSame(
            AddonRuleException::CORE_MODULE,
            $this->rule(fn () => $this->addons()->planEnable('core.mail'))->rule,
        );
        // Aktivní modul jádra je odmítnutý, ne „už aktivní“.
        $this->assertSame(
            AddonRuleException::CORE_MODULE,
            $this->rule(fn () => $this->addons()->planEnable('core.system'))->rule,
        );
    }

    public function testEnableAlreadyActiveSaysWhetherDirect(): void
    {
        $addons = $this->addons(['install.base', 'facility.rooms']);

        $direct = $this->rule(fn () => $addons->planEnable('facility.rooms'));
        $this->assertSame(AddonRuleException::ALREADY_ACTIVE, $direct->rule);
        $this->assertTrue($direct->direct);

        $dependency = $this->rule(fn () => $addons->planEnable('facility.core'));
        $this->assertSame(AddonRuleException::ALREADY_ACTIVE, $dependency->rule);
        $this->assertFalse($dependency->direct);
    }

    public function testEnableWithMissingDependencyWouldNotResolve(): void
    {
        $e = $this->rule(fn () => $this->addons()->planEnable('facility.broken'));
        $this->assertSame(AddonRuleException::WOULD_NOT_RESOLVE, $e->rule);
        $this->assertSame(["Warning: module 'nope.missing' not found, skipping"], $e->messages);
    }

    public function testEnableWithDependencyCycleWouldNotResolve(): void
    {
        $e = $this->rule(fn () => $this->addons()->planEnable('facility.cycleA'));
        $this->assertSame(AddonRuleException::WOULD_NOT_RESOLVE, $e->rule);
        $this->assertCount(1, $e->messages);
        $this->assertStringContainsString('circular dependency', $e->messages[0]);
    }

    public function testEnableTreatsEarlierResolverErrorsAsWarnings(): void
    {
        // `gone.module` v main.json chybí už dnes — zapnutí doplňku nebrání.
        $plan = $this->addons(['install.base', 'gone.module'])->planEnable('facility.rooms');

        $this->assertSame(['install.base', 'gone.module', 'facility.rooms'], $plan->modules);
        $this->assertSame(["Warning: module 'gone.module' not found, skipping"], $plan->warnings);
    }

    public function testEnableWithNewMissingDependencyFailsDespiteEarlierErrors(): void
    {
        $e = $this->rule(fn () => $this->addons(['install.base', 'gone.module'])->planEnable('facility.broken'));
        $this->assertSame(AddonRuleException::WOULD_NOT_RESOLVE, $e->rule);
        $this->assertSame(["Warning: module 'nope.missing' not found, skipping"], $e->messages);
    }

    public function testEnableModuleDependingOnAlreadyMissingModuleFails(): void
    {
        // Stejná hláška podruhé je nová chyba: `nope.missing` chybí už dnes
        // a nový modul na něm závisí.
        $e = $this->rule(fn () => $this->addons(['install.base', 'nope.missing'])->planEnable('facility.broken'));
        $this->assertSame(AddonRuleException::WOULD_NOT_RESOLVE, $e->rule);
        $this->assertSame(["Warning: module 'nope.missing' not found, skipping"], $e->messages);
    }

    // ── disable ─────────────────────────────────────────────────────────────

    public function testDisableDirectModuleListsWhatStopsBeingActive(): void
    {
        $plan = $this->addons(['install.base', 'facility.rooms'])->planDisable('facility.rooms');

        $this->assertSame(AddonPlan::DISABLE, $plan->action);
        $this->assertSame(['install.base'], $plan->modules);
        // Závislost, kterou nikdo jiný nepotřebuje, zhasne s ním — v pořadí
        // resolveru (závislost před závislým).
        $this->assertSame(
            ['facility.core', 'facility.rooms'],
            array_map(static fn (ModuleDefinition $m): string => $m->id, $plan->deactivated),
        );
    }

    public function testDisableKeepsDependencyNeededElsewhere(): void
    {
        $plan = $this->addons(['install.base', 'facility.rooms', 'facility.meters'])->planDisable('facility.meters');

        $this->assertSame(['install.base', 'facility.rooms'], $plan->modules);
        $this->assertSame(
            ['facility.shared', 'facility.meters'],
            array_map(static fn (ModuleDefinition $m): string => $m->id, $plan->deactivated),
        );
    }

    public function testDisableInstallModuleIsRefused(): void
    {
        $this->assertSame(
            AddonRuleException::INSTALL_MODULE,
            $this->rule(fn () => $this->addons()->planDisable('install.base'))->rule,
        );
    }

    public function testDisableModuleThatIsNotEnabled(): void
    {
        $this->assertSame(
            AddonRuleException::NOT_ENABLED,
            $this->rule(fn () => $this->addons()->planDisable('facility.rooms'))->rule,
        );
    }

    public function testDisableTransitivelyActiveModuleIsRefused(): void
    {
        $e = $this->rule(fn () => $this->addons(['install.base', 'facility.rooms'])->planDisable('facility.core'));
        $this->assertSame(AddonRuleException::NOT_DIRECT, $e->rule);
        $this->assertSame(['facility.rooms'], $e->requiredBy);
    }

    public function testDisableModuleStillRequiredByAnotherDirectModuleIsRefused(): void
    {
        $e = $this->rule(
            fn () => $this->addons(['install.base', 'facility.core', 'facility.rooms', 'facility.meters'])->planDisable('facility.core'),
        );
        $this->assertSame(AddonRuleException::REQUIRED_BY, $e->rule);
        $this->assertSame(['facility.meters', 'facility.rooms'], $e->requiredBy);
    }

    public function testDisableDirectModuleWhoseDefinitionIsGone(): void
    {
        $plan = $this->addons(['install.base', 'gone.module'])->planDisable('gone.module');

        $this->assertSame(['install.base'], $plan->modules);
        $this->assertSame([], $plan->deactivated);
    }

    public function testForDataSourceReadsMainJson(): void
    {
        $dsDir = $this->tmpDir . '/ds';
        mkdir($dsDir . '/config', 0755, true);
        file_put_contents($dsDir . '/config/main.json', json_encode([
            'id' => 'abcd-efgh-ijkl-mnop',
            'name' => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created' => '2026-03-12T10:00:00+01:00',
            'modules' => ['install.base', 'facility.rooms'],
        ]));

        $addons = DataSourceAddons::forDataSource($dsDir, new ModulePathResolver([$this->mainRoot, $this->extraRoot]));

        $this->assertSame(['install.base', 'facility.rooms'], $addons->direct());
        $this->assertSame('Rooms', $addons->definition('facility.rooms')?->name);
        $this->assertNull($addons->definition('nope.nothing'));
    }
}
