<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleKind;
use Shipard\Core\Module\ModuleKindRules;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleProvisioner;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Module\ModuleUiExtension;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Status\StatusItemProvider;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Facility\Buildings\PlaceContractsDetailExtension;
use Shipard\Module\Imports\Core\Addon\ActiveSnapshotDisableCheck;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreasProvisioner;
use Shipard\Module\Imports\Core\Areas\Records\RecordResult;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobsProvisioner;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Shipard\Module\Imports\Core\Status\ConversionStatusProvider;
use Shipard\Module\Imports\Core\Status\ImportJobsStatusProvider;
use Shipard\Module\Imports\Core\Texts;
use Shipard\Module\Imports\Core\Ui\ConversionPage;
use Shipard\Module\Imports\Core\Ui\LineageDetailExtension;

/**
 * Deklarace doplňku imports.core nad skutečnými soubory (#185 D18, D26,
 * task U1, U6): doplněk mimo install.base, tabulky evidence v `keepOnReset`,
 * číselníky stavů shodné s enumy a pravidlo „jádro o doplňku neví“.
 */
class ImportsCoreModuleTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../..';
    private const MODULES = self::ROOT . '/modules';
    private const MODULE = self::MODULES . '/imports/core';

    /** @return array<string, mixed> */
    private static function module(): array
    {
        return JsoncParser::parseFile(self::MODULE . '/module.jsonc');
    }

    /** @return array<string, mixed> */
    private static function table(string $name): array
    {
        return JsoncParser::parseFile(self::MODULE . '/tables/' . $name . '.jsonc');
    }

    public function testModuleIsAnAddonWithItsTablesKeptOnReset(): void
    {
        $module = ModuleDefinition::fromArray(self::module());

        $this->assertSame('imports.core', $module->id);
        $this->assertSame(ModuleKind::Addon, $module->kind);
        $this->assertSame(['core.system', 'core.exchange', 'economy.codebooks', 'base.places'], $module->dependencies);

        $ids = [];
        foreach ($module->tables as $table) {
            $ids[$table] = TableDefinition::fromArray(self::table($table))->tableId;
        }
        $this->assertSame([
            'imports_core_sources' => 484,
            'imports_core_snapshots' => 485,
            'imports_core_maps' => 486,
            'imports_core_map_entries' => 487,
            'imports_core_jobs' => 488,
            'imports_core_areas' => 489,
            'imports_core_records' => 490,
        ], $ids);

        // Evidence přežívá `ds-reset` stejně jako surové databáze (D18);
        // mapy a položky nesou rozhodnutí člověka (D23, D29), oblasti způsob a zámek (D67).
        // Výsledky převodu po záznamech ne (D117) — patří k dokladům cíle.
        $this->assertSame(
            array_values(array_diff($module->tables, [RecordStore::TABLE])),
            $module->keepOnReset,
        );
        $this->assertContains(RecordStore::TABLE, $module->tables);

        // Řádky evidence oblastí zakládá provisioner modulu; druhý přejmenuje
        // staré úlohy `restart` na `rebuild` (#196 D146).
        $this->assertSame([AreasProvisioner::class, JobsProvisioner::class], array_column(self::module()['provisioners'], 'class'));
        $this->assertInstanceOf(ModuleProvisioner::class, new AreasProvisioner());
        $this->assertInstanceOf(ModuleProvisioner::class, new JobsProvisioner());
    }

    public function testTablesAreWrittenOnlyByTheApplication(): void
    {
        foreach (ModuleDefinition::fromArray(self::module())->tables as $name) {
            $table = self::table($name);
            $this->assertTrue($table['systemManaged'], $name);
            $this->assertTrue($table['adminOnly'], $name);
        }
        // Snímky a úlohy nemají vlastní viewer — ukazuje je detail zdroje převodu.
        $this->assertTrue(self::table('imports_core_snapshots')['hideFromNavigation']);
        $this->assertTrue(self::table('imports_core_jobs')['hideFromNavigation']);

        $sources = self::table('imports_core_sources');
        $columns = array_column($sources['columns'], null, 'id');
        $this->assertSame('unique', $sources['indexes'][0]['type']);
        $this->assertSame([['column' => 'code']], $sources['indexes'][0]['columns']);
        // Kód je i název adresáře — porovnává se binárně.
        $this->assertSame('utf8mb4_bin', $columns['code']['collation']);
    }

    public function testStateCodebooksMatchTheEnums(): void
    {
        $values = static fn (array $cases): array => array_map(static fn (\BackedEnum $case): string => $case->value, $cases);
        $codebook = static fn (string $file): array => array_keys(JsoncParser::parseFile(self::MODULE . '/config/' . $file));

        $this->assertSame($values(SourceState::cases()), $codebook('sourceStates.jsonc'));
        $this->assertSame($values(SnapshotState::cases()), $codebook('snapshotStates.jsonc'));
        $this->assertSame($values(AttState::cases()), $codebook('attStates.jsonc'));
        $this->assertSame($values(MapPolicy::cases()), $codebook('mapPolicies.jsonc'));
        $this->assertSame($values(EntryAction::cases()), $codebook('entryActions.jsonc'));
        $this->assertSame($values(EntryState::cases()), $codebook('entryStates.jsonc'));
        $this->assertSame($values(EntryProposer::cases()), $codebook('entryProposers.jsonc'));
        $this->assertSame($values(AreaMode::cases()), $codebook('areaModes.jsonc'));
        $this->assertSame($values(RecordState::cases()), $codebook('recordStates.jsonc'));
        // Stavy oblastí a kroků se neukládají — číselníky jim dávají jen název a styl.
        $this->assertSame($values(AreaState::cases()), $codebook('areaStates.jsonc'));
        $this->assertSame($values(StepState::cases()), $codebook('stepStates.jsonc'));

        // Úlohy převodu nemají enum — hodnoty drží konstanty `Jobs\Job`.
        $this->assertSame(Job::KINDS, $codebook('jobKinds.jsonc'));
        $this->assertSame(Job::STATES, $codebook('jobStates.jsonc'));
        $this->assertSame(Job::PHASES, $codebook('jobPhases.jsonc'));
        $jobs = array_column(self::table('imports_core_jobs')['columns'], null, 'id');
        foreach ([['kind', Job::KINDS], ['state', [Job::STATE_RUNNING, ...Job::FINAL_STATES]], ['phase', Job::PHASES], ['att_state', $values(AttState::cases())]] as [$id, $allowed]) {
            $this->assertGreaterThanOrEqual(max(array_map('strlen', $allowed)), $jobs[$id]['length'], $id);
        }
        $this->assertGreaterThanOrEqual(max(array_map('strlen', array_merge(...array_values(Job::MODES)))), $jobs['mode']['length']);
        $this->assertGreaterThanOrEqual(max(array_map('strlen', Job::ORIGINS)), $jobs['origin']['length']);
        $this->assertSame(Job::KIND_FETCH, $jobs['kind']['default']);
        $this->assertSame(Job::STATE_RUNNING, $jobs['state']['default']);

        // Délka sloupce pojme nejdelší hodnotu číselníku.
        $snapshots = array_column(self::table('imports_core_snapshots')['columns'], null, 'id');
        $sources = array_column(self::table('imports_core_sources')['columns'], null, 'id');
        $maps = array_column(self::table('imports_core_maps')['columns'], null, 'id');
        $entries = array_column(self::table('imports_core_map_entries')['columns'], null, 'id');
        $areas = array_column(self::table('imports_core_areas')['columns'], null, 'id');
        $records = array_column(self::table('imports_core_records')['columns'], null, 'id');
        // Stav záznamu nemá výchozí hodnotu — zapisuje ho vždy převod; sloupce pojmou meze výsledku.
        $this->assertGreaterThanOrEqual(max(array_map('strlen', $values(RecordState::cases()))), $records['state']['length']);
        $this->assertFalse($records['state']['nullable']);
        $this->assertSame(RecordResult::KEY_MAX_LENGTH, $records['source_key']['length']);
        $this->assertSame(RecordLineage::REF_LENGTH, $records['source_key']['length']);
        $this->assertSame(RecordResult::GROUP_MAX_LENGTH, $records['record_group']['length']);
        $this->assertSame(RecordResult::LABEL_MAX_LENGTH, $records['label']['length']);
        foreach ([
            [$areas['mode'], AreaMode::cases()],
            [$sources['state'], SourceState::cases()],
            [$snapshots['state'], SnapshotState::cases()],
            [$snapshots['att_state'], AttState::cases()],
            [$maps['policy'], MapPolicy::cases()],
            [$entries['action'], EntryAction::cases()],
            [$entries['state'], EntryState::cases()],
            [$entries['proposed_by'], EntryProposer::cases()],
        ] as [$column, $cases]) {
            $this->assertGreaterThanOrEqual(max(array_map('strlen', $values($cases))), $column['length'], $column['id']);
            // Sloupec bez výchozí hodnoty je nepovinný (akce a navrhovatel nezmapované položky).
            if (array_key_exists('default', $column)) {
                $this->assertContains($column['default'], $values($cases), $column['id']);
            } else {
                $this->assertTrue($column['nullable'], $column['id']);
            }
        }
    }

    public function testPlacesShowTheirLineageNextToTheTabOfTheBuildingsAddon(): void
    {
        // #185 D122: místo nese původ záznamu a jeho detail má rozšíření dvou
        // doplňků — smlouvy (Budovy) a původ (převod). Obě musí být vidět.
        $modules = [
            ModuleDefinition::fromArray(JsoncParser::parseFile(self::MODULES . '/facility/buildings/module.jsonc')),
            ModuleDefinition::fromArray(self::module()),
        ];
        $classes = array_map(
            static fn (ModuleUiExtension $extension): string => $extension->class,
            ModuleUiExtensions::fromModules($modules)->for(ModuleUiExtensions::DETAIL, 'base_places_places'),
        );

        $this->assertSame([PlaceContractsDetailExtension::class, LineageDetailExtension::class], $classes);
    }

    public function testCommandsAndDisableCheckAreDeclared(): void
    {
        $module = ModuleDefinition::fromArray(self::module());

        $names = [];
        foreach ($module->commands as $class) {
            $this->assertStringStartsWith('Shipard\\Module\\Imports\\Core\\Command\\', $class);
            $names[] = (new $class())->getName();
        }
        sort($names);
        $this->assertSame(['import-convert', 'import-maps-refresh', 'import-rebuild', 'import-scope', 'import-start-over', 'raw-att-check', 'raw-drop', 'raw-fetch', 'raw-list', 'raw-load', 'raw-lock', 'raw-remote-check', 'raw-source', 'raw-ssh-key'], $names);

        $this->assertSame([ActiveSnapshotDisableCheck::class], array_column($module->disableChecks, 'class'));
        $this->assertInstanceOf(ModuleDisableCheck::class, new ActiveSnapshotDisableCheck());
    }

    public function testStatusItemProviderIsDeclaredWithItsTexts(): void
    {
        $module = self::module();

        $this->assertSame(
            [
                ['id' => ConversionStatusProvider::ITEM_ID, 'order' => 100, 'class' => ConversionStatusProvider::class],
                ['id' => ImportJobsStatusProvider::ITEM_ID, 'order' => 110, 'class' => ImportJobsStatusProvider::class],
            ],
            $module['statusItems'],
        );
        $this->assertInstanceOf(StatusItemProvider::class, new ConversionStatusProvider());
        $this->assertInstanceOf(StatusItemProvider::class, new ImportJobsStatusProvider());
        // Běžící úloha bere texty z téhož katalogu a názvy fází z číselníku.
        $this->assertSame(ConversionStatusProvider::TEXTS_ITEM, ImportJobsStatusProvider::TEXTS_ITEM);
        $this->assertContains(
            ['id' => ImportJobsStatusProvider::PHASES_ITEM, 'file' => 'config/jobPhases.jsonc'],
            $module['config'],
        );
        $this->assertContains(
            ['id' => ConversionStatusProvider::TEXTS_ITEM, 'file' => 'config/statusTexts.jsonc'],
            $module['config'],
        );
        // Akce položky Převod dat vede na stránku, akce běžící úlohy na viewer zdrojů — obojí doplněk deklaruje.
        $this->assertContains(ConversionStatusProvider::SOURCES_VIEWER, array_column($module['viewers'], 'id'));
        $pages = array_column($module['pages'], null, 'id');
        $this->assertSame(ConversionStatusProvider::PAGE, 'imports.core.' . array_key_first($pages));
        $this->assertSame(ConversionPage::class, $pages['conversion']['class']);
        $this->assertSame(ConversionPage::PAGE_ID, ConversionStatusProvider::PAGE);
        $this->assertTrue($pages['conversion']['adminOnly']);
        $this->assertSame('imports', $pages['conversion']['navSection']);
    }

    public function testEnglishFallbacksInPhpMatchTheCatalog(): void
    {
        $catalog = JsoncParser::parseFile(self::MODULE . '/config/texts.jsonc');
        $this->assertContains(
            ['id' => ActiveSnapshotDisableCheck::TEXTS_CFG_ITEM, 'file' => 'config/texts.jsonc'],
            self::module()['config'],
        );

        $this->assertSame(ActiveSnapshotDisableCheck::TEXTS_CFG_ITEM, Texts::CFG_ITEM);

        // Fallbacky jsou literály kdekoli ve zdrojích doplňku.
        $source = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::MODULE . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $source .= (string) file_get_contents($file->getPathname());
        }
        foreach ($catalog as $key => $text) {
            $this->assertSame($text['name'], $text['name:en'], $key);
            $this->assertNotSame('', $text['name:cs'], $key);
            $this->assertStringContainsString("'" . $key . "'", $source, $key);
            $this->assertStringContainsString("'" . $text['name'] . "'", $source, "fallback klíče {$key} se liší od katalogu");
        }
    }

    /**
     * Popisky viewerů: každý klíč použitý ve viewerech je v katalogu se
     * stejným anglickým textem (fallback bez zkompilované konfigurace)
     * a katalog nemá klíč, který nikdo nečte.
     */
    public function testViewerLabelFallbacksMatchTheCatalog(): void
    {
        $catalog = JsoncParser::parseFile(self::MODULE . '/config/viewerLabels.jsonc');
        $source = '';
        foreach (glob(self::MODULE . '/src/Ui/*.php') ?: [] as $file) {
            $source .= (string) file_get_contents($file);
        }
        preg_match_all("/->text\\(\\s*'([^']+)',\\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $calls, PREG_SET_ORDER);
        $this->assertNotEmpty($calls);

        $used = [];
        foreach ($calls as [, $key, $fallback]) {
            $used[$key] = true;
            $this->assertArrayHasKey($key, $catalog, "klíč {$key} v katalogu chybí");
            $this->assertSame($catalog[$key]['name'], stripslashes($fallback), "fallback klíče {$key} se liší od katalogu");
        }
        foreach ($catalog as $key => $text) {
            $this->assertSame($text['name'], $text['name:en'], $key);
            $this->assertNotSame('', $text['name:cs'], $key);
            $this->assertArrayHasKey($key, $used, "klíč {$key} žádný viewer nečte");
        }
    }

    public function testBaseInstallationDoesNotPullTheAddon(): void
    {
        $all = ModuleLoader::loadAllModules(new ModulePathResolver([self::MODULES]));
        $this->assertSame([], ModuleKindRules::violations($all));

        $errors = [];
        $resolved = ModuleResolver::resolve($all, ['install.base'], $errors);
        $ids = array_map(static fn (ModuleDefinition $m): string => $m->id, $resolved);

        $this->assertSame([], $errors);
        $this->assertNotEmpty($ids);
        $this->assertNotContains('imports.core', $ids);

        $withAddon = array_map(
            static fn (ModuleDefinition $m): string => $m->id,
            ModuleResolver::resolve($all, ['install.base', 'imports.core'], $errors),
        );
        $this->assertSame([], $errors);
        $this->assertSame(['imports.core'], array_values(array_diff($withAddon, $ids)));
    }

    public function testCoreDoesNotNameTheAddon(): void
    {
        // Jádro, frontend ani jiné moduly doplněk ani jeho tabulky nejmenují.
        // Surové databáze zná jádro jen podle vzoru názvu (`RawDatabaseNames`).
        $roots = [self::ROOT . '/src', self::ROOT . '/frontend/src', self::ROOT . '/bin', self::ROOT . '/public/index.php'];
        foreach (glob(self::MODULES . '/*/*', GLOB_ONLYDIR) as $moduleDir) {
            if (realpath($moduleDir) !== realpath(self::MODULE)) {
                $roots[] = $moduleDir;
            }
        }

        $offenders = [];
        foreach ($roots as $root) {
            $files = is_file($root)
                ? [new \SplFileInfo($root)]
                : new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'js', 'svelte', 'jsonc', 'json', 'twig', ''], true)) {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                if (preg_match('/imports[._]core|Imports\\\\+Core/', $content) === 1) {
                    $offenders[] = substr((string) realpath($file->getPathname()), strlen((string) realpath(self::ROOT)) + 1);
                }
            }
        }
        $this->assertSame([], $offenders);
    }
}
