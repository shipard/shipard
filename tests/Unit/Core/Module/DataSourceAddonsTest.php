<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\AddonChannel;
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
    private function makeModule(string $root, string $id, array $dependencies = [], bool $addon = false, ?string $name = null, bool $restricted = false, ?string $offer = null): void
    {
        [$group, $module] = explode('.', $id);
        $dir = $root . '/' . $group . '/' . $module;
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode(
            ['id' => $id, 'name' => $name ?? $id, 'description' => "About {$id}", 'dependencies' => $dependencies]
            + ($addon ? ['kind' => 'addon'] : [])
            + ($restricted ? ['restricted' => true] : [])
            + ($offer === null ? [] : ['offer' => $offer]),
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

    public function testSeveralEnablesArePlannedOneAfterAnother(): void
    {
        // #224 U2: seznam po jednom zapnutí je výchozí stav dalšího — nic se nezapisuje.
        $addons = $this->addons();
        $this->assertEqualsCanonicalizing(['install.base', 'core.system'], $addons->activeIds());

        $first = $addons->planEnable('facility.rooms', AddonChannel::Console);
        $next = $addons->withDirect($first->modules);

        $this->assertContains('facility.core', $next->activeIds(), 'závislost přišla s doplňkem');
        $this->assertLessThan(
            array_search('facility.rooms', $next->activeIds(), true),
            array_search('facility.core', $next->activeIds(), true),
            'pořadí resolveru: závislost před závislým',
        );
        $this->assertSame(AddonRuleException::ALREADY_ACTIVE, $this->rule(
            static fn () => $next->planEnable('facility.core', AddonChannel::Console),
        )->rule);
        $this->assertSame(
            ['install.base', 'facility.rooms', 'facility.shared'],
            $next->planEnable('facility.shared', AddonChannel::Console)->modules,
        );
        // Původní služba se nezměnila.
        $this->assertSame(['install.base'], $addons->direct());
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
        $snapshot = $this->addons(['install.base', 'facility.rooms'])->snapshot(AddonChannel::Console);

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
            ['id' => 'custacme.addon', 'name' => 'Acme add-on', 'description' => 'About custacme.addon', 'offer' => 'enable', 'extraRoot' => true],
            $snapshot['availableAddons'][0],
        );
        $this->assertSame(
            [['id' => 'custacme.reporting', 'name' => 'Acme reporting', 'description' => 'About custacme.reporting', 'offer' => 'enable']],
            $snapshot['availableExtraModules'],
        );
        $this->assertSame([], $snapshot['errors']);
    }

    public function testSnapshotAddonsCarryStateAndDependents(): void
    {
        $snapshot = $this->addons(['install.base', 'facility.rooms', 'custacme.addon'])->snapshot(AddonChannel::Console);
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
        $snapshot = $this->addons(['install.base', 'gone.module', 'install.base', 42])->snapshot(AddonChannel::Console);

        $this->assertSame(['install.base', 'gone.module'], $snapshot['direct']);
        $this->assertSame(["Warning: module 'gone.module' not found, skipping"], $snapshot['errors']);
    }

    // ── enable ──────────────────────────────────────────────────────────────

    public function testEnableAddonAppendsIt(): void
    {
        $plan = $this->addons()->planEnable('facility.rooms', AddonChannel::Console);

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
            $this->addons()->planEnable('custacme.reporting', AddonChannel::Console)->modules,
        );
    }

    public function testEnableUnknownModule(): void
    {
        $e = $this->rule(fn () => $this->addons()->planEnable('nope.nothing', AddonChannel::Console));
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
            $this->rule(fn () => $this->addons(['core.system'])->planEnable($id, AddonChannel::Console))->rule,
        );
    }

    public function testEnableCoreModuleIsRefusedEvenWhenActive(): void
    {
        $this->assertSame(
            AddonRuleException::CORE_MODULE,
            $this->rule(fn () => $this->addons()->planEnable('core.mail', AddonChannel::Console))->rule,
        );
        // Aktivní modul jádra je odmítnutý, ne „už aktivní“.
        $this->assertSame(
            AddonRuleException::CORE_MODULE,
            $this->rule(fn () => $this->addons()->planEnable('core.system', AddonChannel::Console))->rule,
        );
    }

    public function testEnableAlreadyActiveSaysWhetherDirect(): void
    {
        $addons = $this->addons(['install.base', 'facility.rooms']);

        $direct = $this->rule(fn () => $addons->planEnable('facility.rooms', AddonChannel::Console));
        $this->assertSame(AddonRuleException::ALREADY_ACTIVE, $direct->rule);
        $this->assertTrue($direct->direct);

        $dependency = $this->rule(fn () => $addons->planEnable('facility.core', AddonChannel::Console));
        $this->assertSame(AddonRuleException::ALREADY_ACTIVE, $dependency->rule);
        $this->assertFalse($dependency->direct);
    }

    public function testEnableWithMissingDependencyWouldNotResolve(): void
    {
        $e = $this->rule(fn () => $this->addons()->planEnable('facility.broken', AddonChannel::Console));
        $this->assertSame(AddonRuleException::WOULD_NOT_RESOLVE, $e->rule);
        $this->assertSame(["Warning: module 'nope.missing' not found, skipping"], $e->messages);
    }

    public function testEnableWithDependencyCycleWouldNotResolve(): void
    {
        $e = $this->rule(fn () => $this->addons()->planEnable('facility.cycleA', AddonChannel::Console));
        $this->assertSame(AddonRuleException::WOULD_NOT_RESOLVE, $e->rule);
        $this->assertCount(1, $e->messages);
        $this->assertStringContainsString('circular dependency', $e->messages[0]);
    }

    public function testEnableTreatsEarlierResolverErrorsAsWarnings(): void
    {
        // `gone.module` v main.json chybí už dnes — zapnutí doplňku nebrání.
        $plan = $this->addons(['install.base', 'gone.module'])->planEnable('facility.rooms', AddonChannel::Console);

        $this->assertSame(['install.base', 'gone.module', 'facility.rooms'], $plan->modules);
        $this->assertSame(["Warning: module 'gone.module' not found, skipping"], $plan->warnings);
    }

    public function testEnableWithNewMissingDependencyFailsDespiteEarlierErrors(): void
    {
        $e = $this->rule(fn () => $this->addons(['install.base', 'gone.module'])->planEnable('facility.broken', AddonChannel::Console));
        $this->assertSame(AddonRuleException::WOULD_NOT_RESOLVE, $e->rule);
        $this->assertSame(["Warning: module 'nope.missing' not found, skipping"], $e->messages);
    }

    public function testEnableModuleDependingOnAlreadyMissingModuleFails(): void
    {
        // Stejná hláška podruhé je nová chyba: `nope.missing` chybí už dnes
        // a nový modul na něm závisí.
        $e = $this->rule(fn () => $this->addons(['install.base', 'nope.missing'])->planEnable('facility.broken', AddonChannel::Console));
        $this->assertSame(AddonRuleException::WOULD_NOT_RESOLVE, $e->rule);
        $this->assertSame(["Warning: module 'nope.missing' not found, skipping"], $e->messages);
    }

    // ── disable ─────────────────────────────────────────────────────────────

    public function testDisableDirectModuleListsWhatStopsBeingActive(): void
    {
        $plan = $this->addons(['install.base', 'facility.rooms'])->planDisable('facility.rooms', AddonChannel::Console);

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
        $plan = $this->addons(['install.base', 'facility.rooms', 'facility.meters'])->planDisable('facility.meters', AddonChannel::Console);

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
            $this->rule(fn () => $this->addons()->planDisable('install.base', AddonChannel::Console))->rule,
        );
    }

    public function testDisableModuleThatIsNotEnabled(): void
    {
        $this->assertSame(
            AddonRuleException::NOT_ENABLED,
            $this->rule(fn () => $this->addons()->planDisable('facility.rooms', AddonChannel::Console))->rule,
        );
    }

    public function testDisableTransitivelyActiveModuleIsRefused(): void
    {
        $e = $this->rule(fn () => $this->addons(['install.base', 'facility.rooms'])->planDisable('facility.core', AddonChannel::Console));
        $this->assertSame(AddonRuleException::NOT_DIRECT, $e->rule);
        $this->assertSame(['facility.rooms'], $e->requiredBy);
    }

    public function testDisableModuleStillRequiredByAnotherDirectModuleIsRefused(): void
    {
        $e = $this->rule(
            fn () => $this->addons(['install.base', 'facility.core', 'facility.rooms', 'facility.meters'])->planDisable('facility.core', AddonChannel::Console),
        );
        $this->assertSame(AddonRuleException::REQUIRED_BY, $e->rule);
        $this->assertSame(['facility.meters', 'facility.rooms'], $e->requiredBy);
    }

    public function testDisableDirectModuleWhoseDefinitionIsGone(): void
    {
        $plan = $this->addons(['install.base', 'gone.module'])->planDisable('gone.module', AddonChannel::Console);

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
        $this->assertSame(['install.base', 'facility.rooms', 'custacme.reporting'], $addons->planEnable('custacme.reporting', AddonChannel::Console)->modules);
        $this->assertSame(AddonRuleException::NOT_ALLOWED, $this->rule(static fn () => $addons->planEnable('custacme.addon', AddonChannel::Console))->rule);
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

        $this->assertSame([[], [], []], self::offered($this->addons(allow: [])->snapshot(AddonChannel::Console)));
        $this->assertSame([[], [], []], self::offered($this->addons(allow: [
            'custacme.addon' => [self::OTHER_DS_ID],
            'custacme.reporting' => [self::OTHER_DS_ID],
            'facility.limited' => [self::OTHER_DS_ID],
        ])->snapshot(AddonChannel::Console)), 'povolení jiného zdroje dat nestačí');

        $snapshot = $this->addons(allow: [])->snapshot(AddonChannel::Console);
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
            ])->snapshot(AddonChannel::Console)),
        );
    }

    public function testEnableOfAModuleNotAllowedIsRefused(): void
    {
        $this->makeModule($this->mainRoot, 'facility.limited', ['core.system'], addon: true, restricted: true);
        $addons = $this->addons(allow: ['custacme.addon' => [self::OTHER_DS_ID]]);

        foreach (['custacme.addon', 'custacme.reporting', 'facility.limited'] as $id) {
            $e = $this->rule(static fn () => $addons->planEnable($id, AddonChannel::Console));
            $this->assertSame(AddonRuleException::NOT_ALLOWED, $e->rule, $id);
            $this->assertSame($id, $e->moduleId);
        }
        // Dřívější pravidla mají přednost — instalační modul politice nepodléhá.
        $this->assertSame(AddonRuleException::INSTALL_MODULE, $this->rule(static fn () => $addons->planEnable('install.acme', AddonChannel::Console))->rule);
        $this->assertSame(AddonRuleException::CORE_MODULE, $this->rule(static fn () => $addons->planEnable('core.mail', AddonChannel::Console))->rule);
        $this->assertSame(['install.base', 'facility.core'], $addons->planEnable('facility.core', AddonChannel::Console)->modules);
    }

    public function testEnableOfAnAllowedModulePasses(): void
    {
        foreach ([[self::DS_ID], ['*']] as $dataSources) {
            $addons = $this->addons(allow: ['custacme.addon' => $dataSources]);
            $this->assertSame(['install.base', 'custacme.addon'], $addons->planEnable('custacme.addon', AddonChannel::Console)->modules);
        }
    }

    /** D6: odebrání povolení modul nevypne — zůstává vidět a vypnout jde. */
    public function testEnabledModuleWithoutPermissionStaysVisibleAndCanBeDisabled(): void
    {
        $addons = $this->addons(['install.base', 'custacme.addon'], allow: []);
        $snapshot = $addons->snapshot(AddonChannel::Console);

        $byId = array_column($snapshot['addons'], null, 'id');
        $this->assertSame(DataSourceAddons::STATE_ENABLED, $byId['custacme.addon']['state']);
        $this->assertContains('custacme.addon', array_column($snapshot['active'], 'id'));
        $this->assertSame(['install.base'], $addons->planDisable('custacme.addon', AddonChannel::Console)->modules);
        $this->assertSame(
            AddonRuleException::NOT_ALLOWED,
            $this->rule(static fn () => $addons->planEnable('custacme.addon', AddonChannel::Console))->rule,
            'pravidlo se vyhodnotí dřív než „už je aktivní“',
        );
    }

    /** D5: povolení modulu kryje i moduly, které přinese jako závislosti. */
    public function testDependenciesOfAnAllowedModuleAreNotChecked(): void
    {
        $this->makeModule($this->extraRoot, 'custacme.suite', ['custacme.reporting', 'custacme.addon'], addon: true);
        $addons = $this->addons(allow: ['custacme.suite' => [self::DS_ID]]);

        $this->assertSame(['install.base', 'custacme.suite'], $addons->planEnable('custacme.suite', AddonChannel::Console)->modules);

        $active = array_column($this->addons(['install.base', 'custacme.suite'], allow: ['custacme.suite' => [self::DS_ID]])->snapshot(AddonChannel::Console)['addons'], null, 'id');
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
        $snapshot = $this->addons()->snapshot(AddonChannel::Console);

        foreach (['sales.register', 'sales.suite'] as $id) {
            $this->assertNotContains($id, array_column($snapshot['availableAddons'], 'id'), $id);
            $this->assertNotContains($id, array_column($snapshot['addons'], 'id'), $id);
        }
        $this->assertContains('facility.core', array_column($snapshot['availableAddons'], 'id'), 'doplněk se splněným předpokladem se nabízí dál');
    }

    public function testEnableWithoutThePrerequisiteNamesTheBoundaryNotTheClosure(): void
    {
        $this->makePrerequisiteModules();

        $e = $this->rule(fn () => $this->addons()->planEnable('sales.register', AddonChannel::Console));
        $this->assertSame(AddonRuleException::MISSING_PREREQUISITE, $e->rule);
        $this->assertSame('sales.register', $e->moduleId);
        $this->assertSame(['docs.core'], $e->prerequisites, 'jen modul, na kterém doplněk závisí přímo — ne docs.ledger pod ním');

        // Přes doplněk závislý na doplňku: hranice je jádro pod vnitřním doplňkem.
        $e = $this->rule(fn () => $this->addons()->planEnable('sales.suite', AddonChannel::Console));
        $this->assertSame(AddonRuleException::MISSING_PREREQUISITE, $e->rule);
        $this->assertSame(['docs.core'], $e->prerequisites);
    }

    public function testPrerequisitesAreSortedAndCoverEveryAddedAddon(): void
    {
        $this->makePrerequisiteModules();
        $this->makeModule($this->mainRoot, 'sales.mailing', ['sales.register', 'core.mail'], addon: true);

        $e = $this->rule(fn () => $this->addons()->planEnable('sales.mailing', AddonChannel::Console));
        $this->assertSame(['core.mail', 'docs.core'], $e->prerequisites);
    }

    public function testAddonIsOfferedOnceItsPrerequisiteIsActive(): void
    {
        $this->makePrerequisiteModules();
        $this->makeModule($this->mainRoot, 'install.docs', ['core.system', 'docs.core']);
        $addons = $this->addons(['install.docs']);

        $this->assertContains('sales.register', array_column($addons->snapshot(AddonChannel::Console)['availableAddons'], 'id'));
        $this->assertSame(['install.docs', 'sales.register'], $addons->planEnable('sales.register', AddonChannel::Console)->modules);
        $this->assertSame(['install.docs', 'sales.suite'], $addons->planEnable('sales.suite', AddonChannel::Console)->modules, 'doplněk smí přinést jiný doplněk');
    }

    public function testModuleFromAnExtraRootMayBringModulesFromExtraRoots(): void
    {
        $this->makePrerequisiteModules();
        $this->makeModule($this->extraRoot, 'custacme.base', ['core.system']);
        $this->makeModule($this->extraRoot, 'custacme.top', ['custacme.base']);
        $this->makeModule($this->extraRoot, 'custacme.docs', ['custacme.base', 'docs.core']);
        $addons = $this->addons(allow: ['custacme.top' => ['*'], 'custacme.docs' => ['*']]);

        $this->assertSame(['install.base', 'custacme.top'], $addons->planEnable('custacme.top', AddonChannel::Console)->modules);
        $this->assertContains('custacme.top', array_column($addons->snapshot(AddonChannel::Console)['availableExtraModules'], 'id'));

        // Jádro hlavního repozitáře nepřinese ani modul z dalšího kořene.
        $e = $this->rule(static fn () => $addons->planEnable('custacme.docs', AddonChannel::Console));
        $this->assertSame(AddonRuleException::MISSING_PREREQUISITE, $e->rule);
        $this->assertSame(['docs.core'], $e->prerequisites);
        $this->assertNotContains('custacme.docs', array_column($addons->snapshot(AddonChannel::Console)['availableExtraModules'], 'id'));
    }

    /** D3: zapnutý doplněk s nesplněným předpokladem zůstává vidět a jde vypnout. */
    public function testEnabledAddonWithoutItsPrerequisiteStaysVisibleAndCanBeDisabled(): void
    {
        $this->makePrerequisiteModules();
        $addons = $this->addons(['install.base', 'sales.register']);

        $byId = array_column($addons->snapshot(AddonChannel::Console)['addons'], null, 'id');
        $this->assertSame(DataSourceAddons::STATE_ENABLED, $byId['sales.register']['state']);

        $plan = $addons->planDisable('sales.register', AddonChannel::Console);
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
            $this->rule(fn () => $this->addons(allow: [])->planEnable('sales.limited', AddonChannel::Console))->rule,
        );
        $this->assertSame(
            AddonRuleException::MISSING_PREREQUISITE,
            $this->rule(fn () => $this->addons(allow: ['sales.limited' => ['*']])->planEnable('sales.limited', AddonChannel::Console))->rule,
        );
        $this->assertSame(
            AddonRuleException::WOULD_NOT_RESOLVE,
            $this->rule(fn () => $this->addons()->planEnable('sales.broken', AddonChannel::Console))->rule,
        );
        $this->assertSame(
            AddonRuleException::ALREADY_ACTIVE,
            $this->rule(fn () => $this->addons(['install.base', 'sales.register'])->planEnable('sales.register', AddonChannel::Console))->rule,
        );
    }

    // ── pole `offer` a kanál volajícího (#216 D4, D5) ───────────────────────

    /** Doplněk a modul z dalšího kořene, které spravuje jen konzole. */
    private function makeManagedModules(): void
    {
        $this->makeModule($this->mainRoot, 'facility.managed', ['core.system'], addon: true, name: 'Managed', offer: 'none');
        $this->makeModule($this->mainRoot, 'facility.wrapper', ['facility.managed'], addon: true);
        $this->makeModule($this->extraRoot, 'custacme.managed', ['core.system'], offer: 'none');
    }

    public function testDisabledModuleWithOfferNoneIsOfferedOnlyToTheConsole(): void
    {
        $this->makeManagedModules();
        $addons = $this->addons(allow: ['custacme.managed' => ['*']]);

        $console = $addons->snapshot(AddonChannel::Console);
        $byId = array_column($console['availableAddons'], null, 'id');
        $this->assertSame('none', $byId['facility.managed']['offer']);
        $this->assertSame('enable', $byId['facility.core']['offer']);
        $this->assertSame(
            [['id' => 'custacme.managed', 'name' => 'custacme.managed', 'description' => 'About custacme.managed', 'offer' => 'none']],
            $console['availableExtraModules'],
        );
        $this->assertTrue(array_column($console['addons'], null, 'id')['facility.managed']['managed']);

        $app = $addons->snapshot(AddonChannel::App);
        $this->assertNotContains('facility.managed', array_column($app['availableAddons'], 'id'));
        $this->assertNotContains('facility.managed', array_column($app['addons'], 'id'));
        $this->assertSame([], $app['availableExtraModules']);
        $this->assertContains('facility.core', array_column($app['addons'], 'id'), 'ostatní doplňky se nabízejí dál');
        $this->assertFalse(array_column($app['addons'], null, 'id')['facility.core']['managed']);
    }

    public function testEnabledModuleWithOfferNoneIsShownToTheApplicationAsManaged(): void
    {
        $this->makeManagedModules();

        $row = array_column($this->addons(['install.base', 'facility.managed'])->snapshot(AddonChannel::App)['addons'], null, 'id')['facility.managed'];
        $this->assertSame(DataSourceAddons::STATE_ENABLED, $row['state']);
        $this->assertTrue($row['managed']);

        // Přitažený jako závislost je vidět také — posuzuje se jen měněný modul.
        $row = array_column($this->addons(['install.base', 'facility.wrapper'])->snapshot(AddonChannel::App)['addons'], null, 'id')['facility.managed'];
        $this->assertSame(DataSourceAddons::STATE_DEPENDENCY, $row['state']);
        $this->assertTrue($row['managed']);
    }

    public function testTheApplicationCannotChangeAModuleWithOfferNone(): void
    {
        $this->makeManagedModules();
        $disabled = $this->addons();
        $enabled = $this->addons(['install.base', 'facility.managed']);

        foreach ([
            'enable' => static fn () => $disabled->planEnable('facility.managed', AddonChannel::App),
            'enable zapnutého' => static fn () => $enabled->planEnable('facility.managed', AddonChannel::App),
            'disable' => static fn () => $enabled->planDisable('facility.managed', AddonChannel::App),
            'disable vypnutého' => static fn () => $disabled->planDisable('facility.managed', AddonChannel::App),
            'finish' => static fn () => $enabled->planFinish('facility.managed', AddonChannel::App),
        ] as $label => $call) {
            $e = $this->rule($call);
            $this->assertSame(AddonRuleException::NOT_OFFERED, $e->rule, $label);
            $this->assertSame('facility.managed', $e->moduleId, $label);
        }
    }

    public function testTheConsoleChangesAModuleWithOfferNoneAsAnyOther(): void
    {
        $this->makeManagedModules();
        $enabled = $this->addons(['install.base', 'facility.managed']);

        $this->assertSame(['install.base', 'facility.managed'], $this->addons()->planEnable('facility.managed', AddonChannel::Console)->modules);
        $this->assertSame(['install.base'], $enabled->planDisable('facility.managed', AddonChannel::Console)->modules);

        $plan = $enabled->planFinish('facility.managed', AddonChannel::Console);
        $this->assertSame(AddonPlan::FINISH, $plan->action);
        $this->assertSame(['install.base', 'facility.managed'], $plan->modules, 'dokončení seznam modulů nemění');
    }

    public function testFinishHasNoOtherRule(): void
    {
        $addons = $this->addons(['install.base', 'gone.module']);

        foreach ([AddonChannel::App, AddonChannel::Console] as $channel) {
            $this->assertSame(AddonPlan::FINISH, $addons->planFinish('facility.rooms', $channel)->action);
            $this->assertSame(AddonPlan::FINISH, $addons->planFinish('gone.module', $channel)->action, 'modul, jehož definice zmizela');
        }
    }

    public function testNotOfferedComesRightAfterNotFound(): void
    {
        $this->makeModule($this->mainRoot, 'facility.sealed', ['core.mail'], addon: true, restricted: true, offer: 'none');
        $addons = $this->addons(allow: []);

        $this->assertSame(AddonRuleException::NOT_FOUND, $this->rule(static fn () => $addons->planEnable('nope.nothing', AddonChannel::App))->rule);
        $this->assertSame(AddonRuleException::NOT_OFFERED, $this->rule(static fn () => $addons->planEnable('facility.sealed', AddonChannel::App))->rule);
        // Konzoli pole neomezuje — rozhodují ostatní pravidla v dosavadním pořadí.
        $this->assertSame(AddonRuleException::NOT_ALLOWED, $this->rule(static fn () => $addons->planEnable('facility.sealed', AddonChannel::Console))->rule);
        $this->assertSame(
            AddonRuleException::MISSING_PREREQUISITE,
            $this->rule(fn () => $this->addons(allow: ['facility.sealed' => ['*']])->planEnable('facility.sealed', AddonChannel::Console))->rule,
        );
    }

    /** Jako politika (#201 D5): posuzuje se jen zapínaný modul, ne co přinese. */
    public function testTheApplicationMayEnableAnAddonThatBringsAModuleWithOfferNone(): void
    {
        $this->makeManagedModules();

        $this->assertSame(
            ['install.base', 'facility.wrapper'],
            $this->addons()->planEnable('facility.wrapper', AddonChannel::App)->modules,
        );
    }
}
