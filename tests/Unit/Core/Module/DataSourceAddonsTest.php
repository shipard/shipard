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
use Shipard\Core\Module\ModulePolicy;

/**
 * Pravidla zapnutí a vypnutí doplňku na jednom místě (#178 D3) — tatáž,
 * která dřív žila v `ds-module` (`DsModuleCommandTest` je dál hlídá přes
 * příkaz). Moduly jsou z dočasných kořenů: hlavní a další.
 */
class DataSourceAddonsTest extends TestCase
{
    private const string DS_ID = 'abcd-efgh-ijkl-mnop';
    private const string OTHER_DS_ID = 'zzzz-zzzz-zzzz-zzzz';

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
    private function makeModule(string $root, string $id, array $dependencies = [], bool $addon = false, ?string $name = null, bool $restricted = false): void
    {
        [$group, $module] = explode('.', $id);
        $dir = $root . '/' . $group . '/' . $module;
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode(
            ['id' => $id, 'name' => $name ?? $id, 'description' => "About {$id}", 'dependencies' => $dependencies]
            + ($addon ? ['kind' => 'addon'] : [])
            + ($restricted ? ['restricted' => true] : []),
        ));
    }

    /**
     * @param list<mixed> $direct
     * @param array<string, list<string>>|null $allow politika serveru; `null` =
     *     moduly z dalšího kořene povolené všem (testy ostatních pravidel)
     */
    private function addons(array $direct = ['install.base'], ?array $allow = null): DataSourceAddons
    {
        $resolver = new ModulePathResolver([$this->mainRoot, $this->extraRoot]);
        return new DataSourceAddons(
            ModuleLoader::loadAllModules($resolver),
            $direct,
            $resolver,
            ModulePolicy::fromArray(['allow' => $allow ?? ['custacme.reporting' => ['*'], 'custacme.addon' => ['*']]]),
            self::DS_ID,
        );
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
            'id' => self::DS_ID,
            'name' => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created' => '2026-03-12T10:00:00+01:00',
            'modules' => ['install.base', 'facility.rooms'],
        ]));

        $resolver = new ModulePathResolver([$this->mainRoot, $this->extraRoot]);
        $policy = ModulePolicy::fromArray(['allow' => ['custacme.reporting' => [self::DS_ID], 'custacme.addon' => [self::OTHER_DS_ID]]]);
        $addons = DataSourceAddons::forDataSource($dsDir, $resolver, $policy);

        $this->assertSame(['install.base', 'facility.rooms'], $addons->direct());
        $this->assertSame('Rooms', $addons->definition('facility.rooms')?->name);
        $this->assertNull($addons->definition('nope.nothing'));
        // Politika platí pro ID z main.json.
        $this->assertSame(['install.base', 'facility.rooms', 'custacme.reporting'], $addons->planEnable('custacme.reporting')->modules);
        $this->assertSame(AddonRuleException::NOT_ALLOWED, $this->rule(static fn () => $addons->planEnable('custacme.addon'))->rule);
    }

    // ── politika modulů serveru (#201) ──────────────────────────────────────

    /**
     * @param array<string, mixed> $snapshot
     * @return array{list<string>, list<string>, list<string>} dostupné doplňky, dostupné moduly, doplňky stránky
     */
    private static function offered(array $snapshot): array
    {
        $governed = ['custacme.addon', 'custacme.reporting', 'facility.limited'];
        return array_map(
            static fn (string $key): array => array_values(array_intersect(array_column($snapshot[$key], 'id'), $governed)),
            ['availableAddons', 'availableExtraModules', 'addons'],
        );
    }

    public function testModuleNotAllowedByThePolicyIsNotOffered(): void
    {
        $this->makeModule($this->mainRoot, 'facility.limited', ['core.system'], addon: true, restricted: true);

        $this->assertSame([[], [], []], self::offered($this->addons(allow: [])->snapshot()));
        $this->assertSame([[], [], []], self::offered($this->addons(allow: [
            'custacme.addon' => [self::OTHER_DS_ID],
            'custacme.reporting' => [self::OTHER_DS_ID],
            'facility.limited' => [self::OTHER_DS_ID],
        ])->snapshot()), 'povolení jiného zdroje dat nestačí');

        $snapshot = $this->addons(allow: [])->snapshot();
        $this->assertContains('facility.core', array_column($snapshot['addons'], 'id'), 'běžný doplněk se politikou neřídí');
        $this->assertContains('facility.core', array_column($snapshot['availableAddons'], 'id'));
    }

    public function testAllowedModuleIsOffered(): void
    {
        $this->makeModule($this->mainRoot, 'facility.limited', ['core.system'], addon: true, restricted: true);

        $this->assertSame(
            [['custacme.addon', 'facility.limited'], ['custacme.reporting'], ['custacme.addon', 'facility.limited']],
            self::offered($this->addons(allow: [
                'custacme.addon' => [self::DS_ID],
                'custacme.reporting' => [self::OTHER_DS_ID, self::DS_ID],
                'facility.limited' => ['*'],
            ])->snapshot()),
        );
    }

    public function testEnableOfAModuleNotAllowedIsRefused(): void
    {
        $this->makeModule($this->mainRoot, 'facility.limited', ['core.system'], addon: true, restricted: true);
        $addons = $this->addons(allow: ['custacme.addon' => [self::OTHER_DS_ID]]);

        foreach (['custacme.addon', 'custacme.reporting', 'facility.limited'] as $id) {
            $e = $this->rule(static fn () => $addons->planEnable($id));
            $this->assertSame(AddonRuleException::NOT_ALLOWED, $e->rule, $id);
            $this->assertSame($id, $e->moduleId);
        }
        // Dřívější pravidla mají přednost — instalační modul politice nepodléhá.
        $this->assertSame(AddonRuleException::INSTALL_MODULE, $this->rule(static fn () => $addons->planEnable('install.acme'))->rule);
        $this->assertSame(AddonRuleException::CORE_MODULE, $this->rule(static fn () => $addons->planEnable('core.mail'))->rule);
        $this->assertSame(['install.base', 'facility.core'], $addons->planEnable('facility.core')->modules);
    }

    public function testEnableOfAnAllowedModulePasses(): void
    {
        foreach ([[self::DS_ID], ['*']] as $dataSources) {
            $addons = $this->addons(allow: ['custacme.addon' => $dataSources]);
            $this->assertSame(['install.base', 'custacme.addon'], $addons->planEnable('custacme.addon')->modules);
        }
    }

    /** D6: odebrání povolení modul nevypne — zůstává vidět a vypnout jde. */
    public function testEnabledModuleWithoutPermissionStaysVisibleAndCanBeDisabled(): void
    {
        $addons = $this->addons(['install.base', 'custacme.addon'], allow: []);
        $snapshot = $addons->snapshot();

        $byId = array_column($snapshot['addons'], null, 'id');
        $this->assertSame(DataSourceAddons::STATE_ENABLED, $byId['custacme.addon']['state']);
        $this->assertContains('custacme.addon', array_column($snapshot['active'], 'id'));
        $this->assertSame(['install.base'], $addons->planDisable('custacme.addon')->modules);
        $this->assertSame(
            AddonRuleException::NOT_ALLOWED,
            $this->rule(static fn () => $addons->planEnable('custacme.addon'))->rule,
            'pravidlo se vyhodnotí dřív než „už je aktivní“',
        );
    }

    /** D5: povolení modulu kryje i moduly, které přinese jako závislosti. */
    public function testDependenciesOfAnAllowedModuleAreNotChecked(): void
    {
        $this->makeModule($this->extraRoot, 'custacme.suite', ['custacme.reporting', 'custacme.addon'], addon: true);
        $addons = $this->addons(allow: ['custacme.suite' => [self::DS_ID]]);

        $this->assertSame(['install.base', 'custacme.suite'], $addons->planEnable('custacme.suite')->modules);

        $active = array_column($this->addons(['install.base', 'custacme.suite'], allow: ['custacme.suite' => [self::DS_ID]])->snapshot()['addons'], null, 'id');
        $this->assertSame(DataSourceAddons::STATE_DEPENDENCY, $active['custacme.addon']['state']);
    }

    // ── předpoklad doplňku (#216 D1–D3) ─────────────────────────────────────

    /**
     * Jádro, které `install.base` fixtury nenese (`docs.core` → `docs.ledger`),
     * a doplňky nad ním: přímo a přes jiný doplněk.
     */
    private function makePrerequisiteModules(): void
    {
        $this->makeModule($this->mainRoot, 'docs.core', ['core.system', 'docs.ledger']);
        $this->makeModule($this->mainRoot, 'docs.ledger', ['core.system']);
        $this->makeModule($this->mainRoot, 'sales.register', ['core.system', 'docs.core'], addon: true);
        $this->makeModule($this->mainRoot, 'sales.suite', ['sales.register'], addon: true);
    }

    public function testAddonWithoutItsPrerequisiteIsNotOffered(): void
    {
        $this->makePrerequisiteModules();
        $snapshot = $this->addons()->snapshot();

        foreach (['sales.register', 'sales.suite'] as $id) {
            $this->assertNotContains($id, array_column($snapshot['availableAddons'], 'id'), $id);
            $this->assertNotContains($id, array_column($snapshot['addons'], 'id'), $id);
        }
        $this->assertContains('facility.core', array_column($snapshot['availableAddons'], 'id'), 'doplněk se splněným předpokladem se nabízí dál');
    }

    public function testEnableWithoutThePrerequisiteNamesTheBoundaryNotTheClosure(): void
    {
        $this->makePrerequisiteModules();

        $e = $this->rule(fn () => $this->addons()->planEnable('sales.register'));
        $this->assertSame(AddonRuleException::MISSING_PREREQUISITE, $e->rule);
        $this->assertSame('sales.register', $e->moduleId);
        $this->assertSame(['docs.core'], $e->prerequisites, 'jen modul, na kterém doplněk závisí přímo — ne docs.ledger pod ním');

        // Přes doplněk závislý na doplňku: hranice je jádro pod vnitřním doplňkem.
        $e = $this->rule(fn () => $this->addons()->planEnable('sales.suite'));
        $this->assertSame(AddonRuleException::MISSING_PREREQUISITE, $e->rule);
        $this->assertSame(['docs.core'], $e->prerequisites);
    }

    public function testPrerequisitesAreSortedAndCoverEveryAddedAddon(): void
    {
        $this->makePrerequisiteModules();
        $this->makeModule($this->mainRoot, 'sales.mailing', ['sales.register', 'core.mail'], addon: true);

        $e = $this->rule(fn () => $this->addons()->planEnable('sales.mailing'));
        $this->assertSame(['core.mail', 'docs.core'], $e->prerequisites);
    }

    public function testAddonIsOfferedOnceItsPrerequisiteIsActive(): void
    {
        $this->makePrerequisiteModules();
        $this->makeModule($this->mainRoot, 'install.docs', ['core.system', 'docs.core']);
        $addons = $this->addons(['install.docs']);

        $this->assertContains('sales.register', array_column($addons->snapshot()['availableAddons'], 'id'));
        $this->assertSame(['install.docs', 'sales.register'], $addons->planEnable('sales.register')->modules);
        $this->assertSame(['install.docs', 'sales.suite'], $addons->planEnable('sales.suite')->modules, 'doplněk smí přinést jiný doplněk');
    }

    public function testModuleFromAnExtraRootMayBringModulesFromExtraRoots(): void
    {
        $this->makePrerequisiteModules();
        $this->makeModule($this->extraRoot, 'custacme.base', ['core.system']);
        $this->makeModule($this->extraRoot, 'custacme.top', ['custacme.base']);
        $this->makeModule($this->extraRoot, 'custacme.docs', ['custacme.base', 'docs.core']);
        $addons = $this->addons(allow: ['custacme.top' => ['*'], 'custacme.docs' => ['*']]);

        $this->assertSame(['install.base', 'custacme.top'], $addons->planEnable('custacme.top')->modules);
        $this->assertContains('custacme.top', array_column($addons->snapshot()['availableExtraModules'], 'id'));

        // Jádro hlavního repozitáře nepřinese ani modul z dalšího kořene.
        $e = $this->rule(static fn () => $addons->planEnable('custacme.docs'));
        $this->assertSame(AddonRuleException::MISSING_PREREQUISITE, $e->rule);
        $this->assertSame(['docs.core'], $e->prerequisites);
        $this->assertNotContains('custacme.docs', array_column($addons->snapshot()['availableExtraModules'], 'id'));
    }

    /** D3: zapnutý doplněk s nesplněným předpokladem zůstává vidět a jde vypnout. */
    public function testEnabledAddonWithoutItsPrerequisiteStaysVisibleAndCanBeDisabled(): void
    {
        $this->makePrerequisiteModules();
        $addons = $this->addons(['install.base', 'sales.register']);

        $byId = array_column($addons->snapshot()['addons'], null, 'id');
        $this->assertSame(DataSourceAddons::STATE_ENABLED, $byId['sales.register']['state']);

        $plan = $addons->planDisable('sales.register');
        $this->assertSame(['install.base'], $plan->modules);
        $this->assertSame(
            ['docs.ledger', 'docs.core', 'sales.register'],
            array_map(static fn (ModuleDefinition $m): string => $m->id, $plan->deactivated),
            'vypnutí vypne i jádro, které si doplněk přitáhl',
        );
    }

    public function testEarlierRulesComeBeforeTheMissingPrerequisite(): void
    {
        $this->makePrerequisiteModules();
        $this->makeModule($this->mainRoot, 'sales.limited', ['docs.core'], addon: true, restricted: true);
        $this->makeModule($this->mainRoot, 'sales.broken', ['docs.core', 'nope.missing'], addon: true);

        $this->assertSame(
            AddonRuleException::NOT_ALLOWED,
            $this->rule(fn () => $this->addons(allow: [])->planEnable('sales.limited'))->rule,
        );
        $this->assertSame(
            AddonRuleException::MISSING_PREREQUISITE,
            $this->rule(fn () => $this->addons(allow: ['sales.limited' => ['*']])->planEnable('sales.limited'))->rule,
        );
        $this->assertSame(
            AddonRuleException::WOULD_NOT_RESOLVE,
            $this->rule(fn () => $this->addons()->planEnable('sales.broken'))->rule,
        );
        $this->assertSame(
            AddonRuleException::ALREADY_ACTIVE,
            $this->rule(fn () => $this->addons(['install.base', 'sales.register'])->planEnable('sales.register'))->rule,
        );
    }
}
