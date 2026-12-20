<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Config;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Version;

class ConfigCompilerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd_test_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = "$path/$entry";
            is_dir($full) ? $this->removeDir($full) : unlink($full);
        }
        rmdir($path);
    }

    private function makeModule(string $id, array $config): ModuleDefinition
    {
        return ModuleDefinition::fromArray([
            'id' => $id,
            'name' => $id,
            'config' => $config,
        ]);
    }

    private function writeConfigFile(string $modulePath, string $relPath, array $data): void
    {
        if (!is_dir($modulePath)) {
            mkdir($modulePath, 0755, true);
        }
        // Stub module.jsonc so ModulePathResolver discovers this module dir.
        if (!is_file($modulePath . '/module.jsonc')) {
            file_put_contents($modulePath . '/module.jsonc', '');
        }
        $fullPath = $modulePath . '/' . $relPath;
        $dir = dirname($fullPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($fullPath, json_encode($data));
    }

    public function testSingleModuleSingleLanguage(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', ['name' => 'App', 'debug' => false]);

        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);
        $outputPath = $this->tmpDir . '/output';

        ConfigCompiler::compile([$module], new ModulePathResolver([$this->tmpDir . '/modules']), ['en'], $outputPath);

        $this->assertFileExists($outputPath . '/compiled.en.json');
        $data = json_decode(file_get_contents($outputPath . '/compiled.en.json'), true);
        $this->assertArrayHasKey('core.app', $data['items']);
        $this->assertSame('App', $data['items']['core.app']['name']);
    }

    public function testOutputDirectoryCreatedWithSpecMode(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', ['name' => 'App']);

        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);
        $outputPath = $this->tmpDir . '/config/configuration';

        ConfigCompiler::compile([$module], new ModulePathResolver([$this->tmpDir . '/modules']), ['en'], $outputPath);

        clearstatcache();
        $this->assertSame(0750, fileperms($outputPath) & 0777);
    }

    public function testUncreatableOutputDirectoryThrows(): void
    {
        mkdir($this->tmpDir . '/modules');
        file_put_contents($this->tmpDir . '/config', '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot create configuration directory');

        ConfigCompiler::compile(
            [],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/config/configuration',
        );
    }

    public function testMultipleModulesMultipleLanguages(): void
    {
        $mod1Path = $this->tmpDir . '/modules/core/system';
        $mod2Path = $this->tmpDir . '/modules/economy/docs';
        $this->writeConfigFile($mod1Path, 'config/sys.jsonc', ['name' => 'System']);
        $this->writeConfigFile($mod2Path, 'config/docs.jsonc', ['name' => 'Docs']);

        $modules = [
            $this->makeModule('core.system', [['id' => 'core.sys', 'file' => 'config/sys.jsonc']]),
            $this->makeModule('economy.docs', [['id' => 'economy.docs', 'file' => 'config/docs.jsonc']]),
        ];
        $outputPath = $this->tmpDir . '/output';

        ConfigCompiler::compile($modules, new ModulePathResolver([$this->tmpDir . '/modules']), ['cs', 'en'], $outputPath);

        $this->assertFileExists($outputPath . '/compiled.cs.json');
        $this->assertFileExists($outputPath . '/compiled.en.json');

        foreach (['cs', 'en'] as $lang) {
            $data = json_decode(file_get_contents($outputPath . "/compiled.$lang.json"), true);
            $this->assertArrayHasKey('core.sys', $data['items']);
            $this->assertArrayHasKey('economy.docs', $data['items']);
        }
    }

    public function testLocalizationCs(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', [
            'name' => 'App',
            'name:cs' => 'Aplikace',
            'name:en' => 'Application',
        ]);

        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);
        $outputPath = $this->tmpDir . '/output';

        ConfigCompiler::compile([$module], new ModulePathResolver([$this->tmpDir . '/modules']), ['cs'], $outputPath);

        $data = json_decode(file_get_contents($outputPath . '/compiled.cs.json'), true);
        $item = $data['items']['core.app'];
        $this->assertSame('Aplikace', $item['name']);
        $this->assertArrayNotHasKey('name:cs', $item);
    }

    public function testLocalizationEn(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', [
            'name' => 'App',
            'name:cs' => 'Aplikace',
            'name:en' => 'Application',
        ]);

        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);
        $outputPath = $this->tmpDir . '/output';

        ConfigCompiler::compile([$module], new ModulePathResolver([$this->tmpDir . '/modules']), ['en'], $outputPath);

        $data = json_decode(file_get_contents($outputPath . '/compiled.en.json'), true);
        $item = $data['items']['core.app'];
        $this->assertSame('Application', $item['name']);
        $this->assertArrayNotHasKey('name:en', $item);
    }

    public function testFallbackMissingTranslation(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', ['name' => 'App']);

        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);
        $outputPath = $this->tmpDir . '/output';

        ConfigCompiler::compile([$module], new ModulePathResolver([$this->tmpDir . '/modules']), ['cs', 'en'], $outputPath);

        foreach (['cs', 'en'] as $lang) {
            $data = json_decode(file_get_contents($outputPath . "/compiled.$lang.json"), true);
            $this->assertSame('App', $data['items']['core.app']['name']);
        }
    }

    public function testMetaSection(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', ['name' => 'App']);

        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);
        $outputPath = $this->tmpDir . '/output';

        ConfigCompiler::compile([$module], new ModulePathResolver([$this->tmpDir . '/modules']), ['en'], $outputPath);

        $data = json_decode(file_get_contents($outputPath . '/compiled.en.json'), true);
        $meta = $data['_meta'];
        $this->assertArrayHasKey('compiled', $meta);
        $this->assertSame(Version::VERSION, $meta['version']);
        $this->assertSame('en', $meta['language']);
        $this->assertSame(['core.system'], $meta['modules']);
    }

    public function testOutputDirCreated(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', ['name' => 'App']);

        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);
        $outputPath = $this->tmpDir . '/new/nested/output';

        $this->assertDirectoryDoesNotExist($outputPath);

        ConfigCompiler::compile([$module], new ModulePathResolver([$this->tmpDir . '/modules']), ['en'], $outputPath);

        $this->assertDirectoryExists($outputPath);
        $this->assertFileExists($outputPath . '/compiled.en.json');
    }

    // ── Strukturovaná schémata (#74) ─────────────────────────────────────────

    /** @return array{ModuleDefinition, string} modul se schématem + output path */
    private function moduleWithSchema(array $schema): array
    {
        $modulePath = $this->tmpDir . '/modules/economy/vat';
        $this->writeConfigFile($modulePath, 'config/filingProfileCz.jsonc', $schema);

        return [
            $this->makeModule('economy.vat', [
                ['id' => 'economy.vat.filingProfileCz', 'file' => 'config/filingProfileCz.jsonc'],
            ]),
            $this->tmpDir . '/output',
        ];
    }

    public function testStructuredSchemaCompilesAndLocalizes(): void
    {
        [$module, $outputPath] = $this->moduleWithSchema([
            'version' => '2026',
            'groups'  => [['id' => 'office', 'name' => 'Tax office', 'name:cs' => 'Finanční úřad']],
            'fields'  => [[
                'id' => 'c_ufo', 'type' => 'enumString', 'length' => 5,
                'cfgItem' => 'world.cz.taxOffices', 'group' => 'office',
                'name' => 'Tax office', 'name:cs' => 'Finanční úřad',
            ]],
        ]);

        ConfigCompiler::compile(
            [$module],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs'],
            $outputPath,
            ['economy.vat.filingProfileCz' => 'economy_codebooks_vat_registrations.filing_profile'],
        );

        $data = json_decode(file_get_contents($outputPath . '/compiled.cs.json'), true);
        $schema = $data['items']['economy.vat.filingProfileCz'];
        $this->assertSame('Finanční úřad', $schema['groups'][0]['name']);
        $this->assertSame('Finanční úřad', $schema['fields'][0]['name']);
    }

    public function testInvalidStructuredSchemaStopsCompilation(): void
    {
        [$module, $outputPath] = $this->moduleWithSchema([
            'version' => '2026',
            'fields'  => [['id' => 'c_ufo', 'type' => 'enumString', 'length' => 5, 'name' => 'Tax office']],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/fields\[0\]\.cfgItem/");

        ConfigCompiler::compile(
            [$module],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs'],
            $outputPath,
            ['economy.vat.filingProfileCz' => 'economy_codebooks_vat_registrations.filing_profile'],
        );
    }

    public function testUnknownStructuredSchemaCfgItemStopsCompilation(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', ['name' => 'App']);
        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/references unknown schema cfgItem/');

        ConfigCompiler::compile(
            [$module],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
            ['economy.vat.filingProfileCz' => 'economy_codebooks_vat_registrations.filing_profile'],
        );
    }

    // ── journalDimensions (assets D47) ──────────────────────────────────────

    /** Prázdný adresář modulu, ať ho ModulePathResolver najde. */
    private function stubModuleDir(string $moduleId): void
    {
        $path = $this->tmpDir . '/modules/' . str_replace('.', '/', $moduleId);
        if (!is_dir($path)) {
            mkdir($path, 0755, true);
        }
        file_put_contents($path . '/module.jsonc', '');
    }

    private function dimensionModule(string $moduleId, string $dimensionId = 'asset'): ModuleDefinition
    {
        $this->stubModuleDir($moduleId);

        return ModuleDefinition::fromArray([
            'id'   => $moduleId,
            'name' => $moduleId,
            'journalDimensions' => [[
                'id' => $dimensionId, 'rowColumn' => 'asset', 'journalColumn' => 'asset',
                'table' => 'economy_assets_assets', 'name' => 'Asset', 'name:cs' => 'Majetek',
            ]],
        ]);
    }

    /** @return array<string, mixed> */
    private function compiledItems(string $language): array
    {
        return json_decode(file_get_contents($this->tmpDir . '/output/compiled.' . $language . '.json'), true)['items'];
    }

    public function testJournalDimensionsCompileIntoLocalizedCfgItem(): void
    {
        ConfigCompiler::compile(
            [$this->dimensionModule('economy.assets')],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
            [],
            ['economy_assets_assets' => '{asset_number} — {name}'],
        );

        $this->assertSame(['asset' => [
            'id' => 'asset', 'rowColumn' => 'asset', 'headColumn' => null, 'journalColumn' => 'asset',
            'table' => 'economy_assets_assets', 'name' => 'Majetek', 'displayPattern' => '{asset_number} — {name}',
        ]], $this->compiledItems('cs')[ConfigCompiler::JOURNAL_DIMENSIONS_ITEM]);
        $this->assertSame('Asset', $this->compiledItems('en')[ConfigCompiler::JOURNAL_DIMENSIONS_ITEM]['asset']['name']);
    }

    public function testNoJournalDimensionsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::JOURNAL_DIMENSIONS_ITEM]);
    }

    // ── sendPurposes (#90 D34) ──────────────────────────────────────────────

    /** @param list<array<string, mixed>> $purposes */
    private function purposeModule(string $moduleId, array $purposes): ModuleDefinition
    {
        $this->stubModuleDir($moduleId);

        return ModuleDefinition::fromArray(['id' => $moduleId, 'name' => $moduleId, 'sendPurposes' => $purposes]);
    }

    public function testSendPurposesOfAllModulesCompileIntoOneOrderedCfgItem(): void
    {
        ConfigCompiler::compile(
            [
                $this->purposeModule('base.persons', [
                    ['id' => 'reminders', 'name' => 'Payment reminders', 'name:cs' => 'Upomínky', 'order' => 20],
                    ['id' => 'invoices', 'name' => 'Invoices', 'name:cs' => 'Faktury', 'order' => 10],
                ]),
                // Modul přidá vlastní účel bez zásahu do base.persons.
                $this->purposeModule('economy.contracts', [
                    ['id' => 'contracts', 'name' => 'Contracts', 'name:cs' => 'Smlouvy', 'order' => 15],
                ]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([
            'invoices'  => ['order' => 10, 'name' => 'Faktury'],
            'contracts' => ['order' => 15, 'name' => 'Smlouvy'],
            'reminders' => ['order' => 20, 'name' => 'Upomínky'],
        ], $this->compiledItems('cs')[ConfigCompiler::SEND_PURPOSES_ITEM]);
        $this->assertSame('Contracts', $this->compiledItems('en')[ConfigCompiler::SEND_PURPOSES_ITEM]['contracts']['name']);
    }

    // ── periodicInvoicingContributors (#110 D10, #175 D5) ─────────────────────────────

    public function testInvoiceContributorsOfAllModulesCompileIntoOneCfgItem(): void
    {
        $this->stubModuleDir('economy.energy');
        $this->stubModuleDir('economy.water');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'economy.energy', 'name' => 'Energy', 'periodicInvoicingContributors' => [
                    ['id' => 'energy.consumption', 'class' => 'Foo\\Energy', 'name' => 'Energy consumption', 'name:cs' => 'Spotřeba energií'],
                ]]),
                ModuleDefinition::fromArray(['id' => 'economy.water', 'name' => 'Water', 'periodicInvoicingContributors' => [
                    ['id' => 'water.consumption', 'class' => 'Foo\\Water', 'name' => 'Water consumption', 'name:cs' => 'Spotřeba vody'],
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([
            'energy.consumption' => ['class' => 'Foo\\Energy', 'name' => 'Spotřeba energií'],
            'water.consumption'  => ['class' => 'Foo\\Water', 'name' => 'Spotřeba vody'],
        ], $this->compiledItems('cs')[ConfigCompiler::INVOICE_CONTRIBUTORS_ITEM]);
        $this->assertSame('Energy consumption', $this->compiledItems('en')[ConfigCompiler::INVOICE_CONTRIBUTORS_ITEM]['energy.consumption']['name']);
    }

    public function testDuplicateInvoiceContributorAcrossModulesIsAnError(): void
    {
        $this->stubModuleDir('economy.energy');
        $this->stubModuleDir('economy.water');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Invoice contributor 'consumption' is declared by more than one module");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'economy.energy', 'name' => 'Energy', 'periodicInvoicingContributors' => [['id' => 'consumption', 'class' => 'A', 'name' => 'A']]]),
                ModuleDefinition::fromArray(['id' => 'economy.water', 'name' => 'Water', 'periodicInvoicingContributors' => [['id' => 'consumption', 'class' => 'B', 'name' => 'B']]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testInvoiceContributorsCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/economy/periodicInvoicing';
        $this->writeConfigFile($modulePath, 'config/contributors.jsonc', ['x' => ['class' => 'X']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'economy.periodicInvoicing.contributors' is reserved for periodicInvoicingContributors");

        ConfigCompiler::compile(
            [$this->makeModule('economy.periodicInvoicing', [
                ['id' => ConfigCompiler::INVOICE_CONTRIBUTORS_ITEM, 'file' => 'config/contributors.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    // ── accountingRuleConditions (#197 U10) ─────────────────────────────────

    /** @param list<array<string, mixed>> $conditions */
    private function conditionModule(string $moduleId, array $conditions): ModuleDefinition
    {
        $this->stubModuleDir($moduleId);
        return ModuleDefinition::fromArray(['id' => $moduleId, 'name' => $moduleId, 'accountingRuleConditions' => $conditions]);
    }

    /** @return array<string, mixed> */
    private static function condition(string $id, string $column, int $priority, array $extra = []): array
    {
        return ['id' => $id, 'ruleColumn' => $column, 'source' => 'head.' . $column, 'priority' => $priority,
                'cfgItem' => 'x.values', 'name' => ucfirst($id), 'name:cs' => 'CS ' . $id] + $extra;
    }

    /** @param list<ModuleDefinition> $modules */
    private function compileConditions(array $modules, ?array $tableColumns = null, ?array $displayPatterns = null): void
    {
        ConfigCompiler::compile(
            $modules,
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
            [],
            $displayPatterns,
            $tableColumns,
        );
    }

    public function testRuleConditionsOfAllModulesCompileByPriority(): void
    {
        $this->compileConditions([
            $this->conditionModule('economy.accounting', [
                self::condition('currency', 'currency', 10, ['labelField' => 'alpha3']),
                self::condition('docKind', 'doc_kind', 40),
            ]),
            $this->conditionModule('economy.workOrders', [
                self::condition('workOrderKind', 'work_order_kind', 45),
            ]),
        ]);

        $cs = $this->compiledItems('cs')[ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM];
        $this->assertSame(['workOrderKind', 'docKind', 'currency'], array_keys($cs));
        $this->assertSame([
            'ruleColumn' => 'currency', 'source' => 'head.currency', 'priority' => 10, 'cfgItem' => 'x.values',
            'labelField' => 'alpha3', 'name' => 'CS currency', 'module' => 'economy.accounting',
        ], $cs['currency']);
        $this->assertSame('WorkOrderKind', $this->compiledItems('en')[ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM]['workOrderKind']['name']);
    }

    public function testNoRuleConditionsCompileToEmptyItem(): void
    {
        $this->compileConditions([$this->conditionModule('core.system', [])]);
        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM]);
    }

    public function testRuleConditionFromTableTakesItsDisplayPattern(): void
    {
        $this->compileConditions(
            [$this->conditionModule('economy.accounting', [
                ['id' => 'docKind', 'ruleColumn' => 'doc_kind', 'source' => 'head.doc_kind', 'priority' => 40,
                 'table' => 'docs_core_kinds', 'name' => 'Document kind'],
            ])],
            ['economy_accounting_rules' => ['id', 'doc_kind']],
            ['docs_core_kinds' => '{name}', 'economy_accounting_rules' => '{synthetic}'],
        );
        $this->assertSame('{name}', $this->compiledItems('en')[ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM]['docKind']['displayPattern']);
    }

    public function testRuleConditionWithUnknownTableIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Accounting rule condition 'docKind' (module 'economy.accounting') references unknown table 'docs_core_kinds'");
        $this->compileConditions(
            [$this->conditionModule('economy.accounting', [
                ['id' => 'docKind', 'ruleColumn' => 'doc_kind', 'source' => 'head.doc_kind', 'priority' => 40,
                 'table' => 'docs_core_kinds', 'name' => 'Document kind'],
            ])],
            null,
            ['economy_accounting_rules' => '{synthetic}'],
        );
    }

    public function testDuplicateRuleConditionAcrossModulesIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Accounting rule condition 'kind' is declared by more than one module ('economy.accounting' and 'economy.workOrders')");
        $this->compileConditions([
            $this->conditionModule('economy.accounting', [self::condition('kind', 'doc_kind', 40)]),
            $this->conditionModule('economy.workOrders', [self::condition('kind', 'work_order_kind', 45)]),
        ]);
    }

    public function testSamePriorityAcrossModulesIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Accounting rule conditions 'docKind' and 'workOrderKind' (module 'economy.workOrders') have the same priority 40");
        $this->compileConditions([
            $this->conditionModule('economy.accounting', [self::condition('docKind', 'doc_kind', 40)]),
            $this->conditionModule('economy.workOrders', [self::condition('workOrderKind', 'work_order_kind', 40)]),
        ]);
    }

    public function testRuleConditionColumnMustExistInRulesTable(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Accounting rule condition 'workOrderKind' (module 'economy.workOrders') references column 'work_order_kind' that table 'economy_accounting_rules' does not have");
        $this->compileConditions(
            [
                $this->conditionModule('economy.accounting', [self::condition('docKind', 'doc_kind', 40)]),
                $this->conditionModule('economy.workOrders', [self::condition('workOrderKind', 'work_order_kind', 45)]),
            ],
            ['economy_accounting_rules' => ['id', 'doc_kind']],
        );
    }

    public function testRuleConditionsNeedRulesTable(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("needs table 'economy_accounting_rules' — is economy.accounting active?");
        $this->compileConditions(
            [$this->conditionModule('economy.workOrders', [self::condition('workOrderKind', 'work_order_kind', 45)])],
            ['economy_work_orders_heads' => ['id']],
        );
    }

    public function testRuleConditionsCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/economy/accounting';
        $this->writeConfigFile($modulePath, 'config/conditions.jsonc', ['x' => []]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'economy.accounting.ruleConditions' is reserved for accountingRuleConditions");
        ConfigCompiler::compile(
            [$this->makeModule('economy.accounting', [
                ['id' => ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM, 'file' => 'config/conditions.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    // ── hostingAddressKeyOwners / hostingMailLookupSources (#191 D29, D30) ──

    /** @return list<array{string, string, string}> pole, cfgItem, popisek v chybě */
    private static function hostingExtensionPoints(): array
    {
        return [
            ['hostingAddressKeyOwners', ConfigCompiler::HOSTING_ADDRESS_KEY_OWNERS_ITEM, 'Hosting address key owner'],
            ['hostingMailLookupSources', ConfigCompiler::HOSTING_MAIL_LOOKUP_SOURCES_ITEM, 'Hosting mail lookup source'],
        ];
    }

    public function testHostingExtensionPointsOfAllModulesCompileIntoOneCfgItem(): void
    {
        foreach (self::hostingExtensionPoints() as [$field, $itemId]) {
            $this->stubModuleDir('hosting.core');
            $this->stubModuleDir('hosting.legacy');
            ConfigCompiler::compile(
                [
                    ModuleDefinition::fromArray(['id' => 'hosting.core', 'name' => 'Hosting', $field => [
                        ['id' => 'dataSources', 'class' => 'Foo\\DataSources'],
                    ]]),
                    ModuleDefinition::fromArray(['id' => 'hosting.legacy', 'name' => 'Legacy', $field => [
                        ['id' => 'legacyDataSources', 'class' => 'Foo\\Legacy'],
                    ]]),
                ],
                new ModulePathResolver([$this->tmpDir . '/modules']),
                ['cs', 'en'],
                $this->tmpDir . '/output',
            );

            $expected = ['dataSources' => ['class' => 'Foo\\DataSources'], 'legacyDataSources' => ['class' => 'Foo\\Legacy']];
            $this->assertSame($expected, $this->compiledItems('cs')[$itemId], $field);
            $this->assertSame($expected, $this->compiledItems('en')[$itemId], $field);
        }
    }

    public function testNoHostingExtensionPointsCompileToEmptyItems(): void
    {
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System'])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
        foreach (self::hostingExtensionPoints() as [$field, $itemId]) {
            $this->assertSame([], $this->compiledItems('en')[$itemId], $field);
        }
    }

    public function testDuplicateHostingExtensionPointAcrossModulesIsAnError(): void
    {
        foreach (self::hostingExtensionPoints() as [$field, $itemId, $label]) {
            $this->stubModuleDir('hosting.core');
            $this->stubModuleDir('hosting.legacy');
            try {
                ConfigCompiler::compile(
                    [
                        ModuleDefinition::fromArray(['id' => 'hosting.core', 'name' => 'Hosting', $field => [['id' => 'dataSources', 'class' => 'A']]]),
                        ModuleDefinition::fromArray(['id' => 'hosting.legacy', 'name' => 'Legacy', $field => [['id' => 'dataSources', 'class' => 'B']]]),
                    ],
                    new ModulePathResolver([$this->tmpDir . '/modules']),
                    ['en'],
                    $this->tmpDir . '/output',
                );
                $this->fail($field);
            } catch (\RuntimeException $e) {
                $this->assertSame("{$label} 'dataSources' is declared by more than one module (again in 'hosting.legacy')", $e->getMessage());
            }
        }
    }

    public function testHostingExtensionPointCfgItemsAreReserved(): void
    {
        foreach (self::hostingExtensionPoints() as [$field, $itemId]) {
            $modulePath = $this->tmpDir . '/modules/hosting/core';
            $this->writeConfigFile($modulePath, 'config/reserved.jsonc', ['x' => ['class' => 'X']]);
            try {
                ConfigCompiler::compile(
                    [$this->makeModule('hosting.core', [
                        ['id' => $itemId, 'file' => 'config/reserved.jsonc'],
                    ])],
                    new ModulePathResolver([$this->tmpDir . '/modules']),
                    ['en'],
                    $this->tmpDir . '/output',
                );
                $this->fail($field);
            } catch (\RuntimeException $e) {
                $this->assertSame("cfgItem '{$itemId}' is reserved for {$field}", $e->getMessage());
            }
        }
    }

    // ── periodicInvoicingSources (#175 D3) ──────────────────────────────────

    public function testInvoicingSourcesOfAllModulesCompileIntoOneCfgItem(): void
    {
        $this->stubModuleDir('economy.workOrders');
        $this->stubModuleDir('buildings.contracts');
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System']),
                ModuleDefinition::fromArray(['id' => 'economy.workOrders', 'name' => 'Work orders', 'periodicInvoicingSources' => [
                    ['id' => 'workOrders', 'class' => 'Foo\\WorkOrders'],
                ]]),
                ModuleDefinition::fromArray(['id' => 'buildings.contracts', 'name' => 'Contracts', 'periodicInvoicingSources' => [
                    ['id' => 'contracts', 'class' => 'Foo\\Contracts'],
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        $expected = ['workOrders' => ['class' => 'Foo\\WorkOrders'], 'contracts' => ['class' => 'Foo\\Contracts']];
        $this->assertSame($expected, $this->compiledItems('cs')[ConfigCompiler::INVOICING_SOURCES_ITEM]);
        $this->assertSame($expected, $this->compiledItems('en')[ConfigCompiler::INVOICING_SOURCES_ITEM]);
    }

    public function testNoInvoicingSourcesCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System'])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::INVOICING_SOURCES_ITEM]);
    }

    public function testDuplicateInvoicingSourceAcrossModulesIsAnError(): void
    {
        $this->stubModuleDir('economy.workOrders');
        $this->stubModuleDir('buildings.contracts');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Periodic invoicing source 'records' is declared by more than one module (again in 'buildings.contracts')");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'economy.workOrders', 'name' => 'Work orders', 'periodicInvoicingSources' => [['id' => 'records', 'class' => 'A']]]),
                ModuleDefinition::fromArray(['id' => 'buildings.contracts', 'name' => 'Contracts', 'periodicInvoicingSources' => [['id' => 'records', 'class' => 'B']]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testInvoicingSourcesCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/economy/periodicInvoicing';
        $this->writeConfigFile($modulePath, 'config/sources.jsonc', ['x' => ['class' => 'X']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'economy.periodicInvoicing.sources' is reserved for periodicInvoicingSources");

        ConfigCompiler::compile(
            [$this->makeModule('economy.periodicInvoicing', [
                ['id' => ConfigCompiler::INVOICING_SOURCES_ITEM, 'file' => 'config/sources.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    // ── importConnectors (#185 U1) ──────────────────────────────────────────

    public function testImportConnectorsOfAllModulesCompileIntoOneCfgItem(): void
    {
        $this->stubModuleDir('custacme.legacy');
        $this->stubModuleDir('custacme.other');
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System']),
                ModuleDefinition::fromArray(['id' => 'custacme.legacy', 'name' => 'Legacy', 'importConnectors' => [
                    ['id' => 'oldShipard', 'class' => 'Foo\\Legacy'],
                ]]),
                ModuleDefinition::fromArray(['id' => 'custacme.other', 'name' => 'Other', 'importConnectors' => [
                    ['id' => 'otherSystem', 'class' => 'Foo\\Other'],
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        $expected = ['oldShipard' => ['class' => 'Foo\\Legacy'], 'otherSystem' => ['class' => 'Foo\\Other']];
        $this->assertSame($expected, $this->compiledItems('cs')[ConfigCompiler::IMPORT_CONNECTORS_ITEM]);
        $this->assertSame($expected, $this->compiledItems('en')[ConfigCompiler::IMPORT_CONNECTORS_ITEM]);
    }

    public function testNoImportConnectorsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System'])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::IMPORT_CONNECTORS_ITEM]);
    }

    public function testDuplicateImportConnectorAcrossModulesIsAnError(): void
    {
        $this->stubModuleDir('custacme.legacy');
        $this->stubModuleDir('custacme.other');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Import connector 'oldShipard' is declared by more than one module (again in 'custacme.other')");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'custacme.legacy', 'name' => 'Legacy', 'importConnectors' => [['id' => 'oldShipard', 'class' => 'A']]]),
                ModuleDefinition::fromArray(['id' => 'custacme.other', 'name' => 'Other', 'importConnectors' => [['id' => 'oldShipard', 'class' => 'B']]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testImportConnectorsCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/custacme/legacy';
        $this->writeConfigFile($modulePath, 'config/connectors.jsonc', ['x' => ['class' => 'X']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.imports.connectors' is reserved for importConnectors");

        ConfigCompiler::compile(
            [$this->makeModule('custacme.legacy', [
                ['id' => ConfigCompiler::IMPORT_CONNECTORS_ITEM, 'file' => 'config/connectors.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    // ── importTransports (#185 D50) ─────────────────────────────────────────

    public function testImportTransportsOfAllModulesCompileIntoOneCfgItem(): void
    {
        $this->stubModuleDir('imports.core');
        $this->stubModuleDir('custacme.upload');
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System']),
                ModuleDefinition::fromArray(['id' => 'imports.core', 'name' => 'Imports', 'importTransports' => [
                    ['id' => 'sshGateway', 'class' => 'Foo\\Ssh'],
                ]]),
                ModuleDefinition::fromArray(['id' => 'custacme.upload', 'name' => 'Upload', 'importTransports' => [
                    ['id' => 'upload', 'class' => 'Foo\\Upload'],
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        $expected = ['sshGateway' => ['class' => 'Foo\\Ssh'], 'upload' => ['class' => 'Foo\\Upload']];
        $this->assertSame($expected, $this->compiledItems('cs')[ConfigCompiler::IMPORT_TRANSPORTS_ITEM]);
        $this->assertSame($expected, $this->compiledItems('en')[ConfigCompiler::IMPORT_TRANSPORTS_ITEM]);
    }

    public function testNoImportTransportsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System'])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::IMPORT_TRANSPORTS_ITEM]);
    }

    public function testDuplicateImportTransportAcrossModulesIsAnError(): void
    {
        $this->stubModuleDir('imports.core');
        $this->stubModuleDir('custacme.other');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Import transport 'sshGateway' is declared by more than one module (again in 'custacme.other')");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'imports.core', 'name' => 'Imports', 'importTransports' => [['id' => 'sshGateway', 'class' => 'A']]]),
                ModuleDefinition::fromArray(['id' => 'custacme.other', 'name' => 'Other', 'importTransports' => [['id' => 'sshGateway', 'class' => 'B']]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testImportTransportsCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/custacme/legacy';
        $this->writeConfigFile($modulePath, 'config/transports.jsonc', ['x' => ['class' => 'X']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.imports.transports' is reserved for importTransports");

        ConfigCompiler::compile(
            [$this->makeModule('custacme.legacy', [
                ['id' => ConfigCompiler::IMPORT_TRANSPORTS_ITEM, 'file' => 'config/transports.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    // ── importPlanSteps (#185 D125) ─────────────────────────────────────────

    public function testImportPlanStepsOfAllModulesCompileIntoOneLocalizedList(): void
    {
        $this->stubModuleDir('core.system');
        $this->stubModuleDir('custacme.contracts');
        $this->stubModuleDir('custacme.fleet');
        $area = ['id' => 'contractKinds', 'name' => 'Contract kinds', 'name:cs' => 'Druhy smluv', 'table' => 'x_y_kinds'];
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System']),
                ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importPlanSteps' => [
                    ['id' => 'contracts', 'order' => 80, 'name' => 'Contracts', 'name:cs' => 'Smlouvy', 'requires' => ['docsPrep'], 'areas' => [$area]],
                ]]),
                ModuleDefinition::fromArray(['id' => 'custacme.fleet', 'name' => 'Fleet', 'importPlanSteps' => [
                    ['id' => 'fleet', 'name' => 'Fleet', 'areas' => []],
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        $cs = $this->compiledItems('cs')[ConfigCompiler::IMPORT_PLAN_STEPS_ITEM];
        $en = $this->compiledItems('en')[ConfigCompiler::IMPORT_PLAN_STEPS_ITEM];

        // Seznam v pořadí modulů, krok nese modul, ze kterého přišel.
        $this->assertSame(['contracts', 'fleet'], array_column($cs, 'id'));
        $this->assertSame(['custacme.contracts', 'custacme.fleet'], array_column($cs, 'module'));
        // Názvy kroku i oblastí lokalizuje kompilace jako každý cfgItem.
        $this->assertSame('Smlouvy', $cs[0]['name']);
        $this->assertSame('Contracts', $en[0]['name']);
        $this->assertSame('Druhy smluv', $cs[0]['areas'][0]['name']);
        $this->assertSame('Contract kinds', $en[0]['areas'][0]['name']);
        $this->assertArrayNotHasKey('name:cs', $cs[0]);
        $this->assertSame(['docsPrep'], $cs[0]['requires']);
        $this->assertSame(80, $cs[0]['order']);
    }

    public function testNoImportPlanStepsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System'])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::IMPORT_PLAN_STEPS_ITEM]);
    }

    public function testModuleKeyOfAStepCannotBeForged(): void
    {
        $this->stubModuleDir('custacme.contracts');
        ConfigCompiler::compile(
            [ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importPlanSteps' => [
                ['id' => 'contracts', 'name' => 'Contracts', 'module' => 'core.system', 'areas' => []],
            ]])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
        $this->assertSame('custacme.contracts', $this->compiledItems('en')[ConfigCompiler::IMPORT_PLAN_STEPS_ITEM][0]['module']);
    }

    public function testDuplicateImportPlanStepAcrossModulesIsAnError(): void
    {
        $this->stubModuleDir('custacme.contracts');
        $this->stubModuleDir('custacme.other');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Import plan step 'contracts' is declared by more than one module ('custacme.contracts' and 'custacme.other')");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importPlanSteps' => [['id' => 'contracts', 'areas' => []]]]),
                ModuleDefinition::fromArray(['id' => 'custacme.other', 'name' => 'Other', 'importPlanSteps' => [['id' => 'contracts', 'areas' => []]]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testImportPlanStepsCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/custacme/legacy';
        $this->writeConfigFile($modulePath, 'config/steps.jsonc', [['id' => 'x', 'areas' => []]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.imports.planSteps' is reserved for importPlanSteps");

        ConfigCompiler::compile(
            [$this->makeModule('custacme.legacy', [
                ['id' => ConfigCompiler::IMPORT_PLAN_STEPS_ITEM, 'file' => 'config/steps.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    // ── importRecordFormats (#185 D126) ─────────────────────────────────────

    public function testImportRecordFormatsOfAllModulesCompileIntoOneCfgItem(): void
    {
        $this->stubModuleDir('custacme.contracts');
        $this->stubModuleDir('custacme.fleet');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importRecordFormats' => [
                    ['id' => 'shpd.contracts.contract.v1', 'class' => 'Custacme\\ContractFormat'],
                ]]),
                ModuleDefinition::fromArray(['id' => 'custacme.fleet', 'name' => 'Fleet', 'importRecordFormats' => [
                    ['id' => 'shpd.fleet.vehicle.v1', 'class' => 'Custacme\\VehicleFormat'],
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([
            'shpd.contracts.contract.v1' => ['class' => 'Custacme\\ContractFormat'],
            'shpd.fleet.vehicle.v1' => ['class' => 'Custacme\\VehicleFormat'],
        ], $this->compiledItems('en')[ConfigCompiler::IMPORT_RECORD_FORMATS_ITEM]);
    }

    public function testNoImportRecordFormatsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');
        ConfigCompiler::compile(
            [ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System'])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::IMPORT_RECORD_FORMATS_ITEM]);
    }

    public function testDuplicateImportRecordFormatAcrossModulesIsAnError(): void
    {
        $this->stubModuleDir('custacme.contracts');
        $this->stubModuleDir('custacme.other');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Import record format 'shpd.contracts.contract.v1' is declared by more than one module ('custacme.contracts' and 'custacme.other')");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importRecordFormats' => [['id' => 'shpd.contracts.contract.v1', 'class' => 'A']]]),
                ModuleDefinition::fromArray(['id' => 'custacme.other', 'name' => 'Other', 'importRecordFormats' => [['id' => 'shpd.contracts.contract.v1', 'class' => 'B']]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testImportRecordFormatsCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/custacme/legacy';
        $this->writeConfigFile($modulePath, 'config/formats.jsonc', ['shpd.a.b.v1' => ['class' => 'A']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.imports.recordFormats' is reserved for importRecordFormats");

        ConfigCompiler::compile(
            [$this->makeModule('custacme.legacy', [
                ['id' => ConfigCompiler::IMPORT_RECORD_FORMATS_ITEM, 'file' => 'config/formats.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    // ── overviewBlocks (#120 D2) ────────────────────────────────────────────

    public function testOverviewBlocksOfAllModulesCompileIntoOneSortedCfgItem(): void
    {
        $this->stubModuleDir('economy.bank');
        $this->stubModuleDir('economy.accounting');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'economy.bank', 'name' => 'Bank', 'overviewBlocks' => [
                    ['id' => 'economy.bank.balances', 'section' => 'money', 'order' => 10, 'class' => 'Foo\\Bank'],
                ]]),
                ModuleDefinition::fromArray(['id' => 'economy.accounting', 'name' => 'Accounting', 'overviewBlocks' => [
                    ['id' => 'economy.accounting.profitLoss', 'section' => 'result', 'order' => 10, 'class' => 'Foo\\PL'],
                    ['id' => 'economy.accounting.cash', 'section' => 'money', 'order' => 5, 'class' => 'Foo\\Cash'],
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([
            'economy.accounting.cash'       => ['section' => 'money', 'order' => 5, 'class' => 'Foo\\Cash'],
            'economy.accounting.profitLoss' => ['section' => 'result', 'order' => 10, 'class' => 'Foo\\PL'],
            'economy.bank.balances'         => ['section' => 'money', 'order' => 10, 'class' => 'Foo\\Bank'],
        ], $this->compiledItems('cs')[ConfigCompiler::OVERVIEW_BLOCKS_ITEM]);
    }

    public function testDuplicateOverviewBlockAcrossModulesIsAnError(): void
    {
        $this->stubModuleDir('economy.bank');
        $this->stubModuleDir('economy.accounting');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Overview block 'money.balances' is declared by more than one module");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'economy.bank', 'name' => 'Bank', 'overviewBlocks' => [['id' => 'money.balances', 'section' => 'money', 'class' => 'A']]]),
                ModuleDefinition::fromArray(['id' => 'economy.accounting', 'name' => 'Accounting', 'overviewBlocks' => [['id' => 'money.balances', 'section' => 'money', 'class' => 'B']]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testOverviewBlocksCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/blocks.jsonc', ['x' => ['class' => 'X']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.overview.blocks' is reserved for overviewBlocks");

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [
                ['id' => ConfigCompiler::OVERVIEW_BLOCKS_ITEM, 'file' => 'config/blocks.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testNoOverviewBlocksCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::OVERVIEW_BLOCKS_ITEM]);
    }

    // ── pages (#194 D1) ─────────────────────────────────────────────────────

    public function testPagesCompileUnderGlobalIdWithLocalizedName(): void
    {
        $this->stubModuleDir('imports.core');
        $this->stubModuleDir('facility.buildings');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'imports.core', 'name' => 'Imports', 'pages' => [[
                    'id' => 'conversion', 'name' => 'Data conversion', 'name:cs' => 'Převod dat',
                    'icon' => 'cloud-download', 'navSection' => 'imports', 'navOrder' => 5,
                    'adminOnly' => true, 'class' => 'Foo\\ConversionPage',
                ]]]),
                ModuleDefinition::fromArray(['id' => 'facility.buildings', 'name' => 'Buildings', 'pages' => [[
                    'id' => 'occupancy', 'name' => 'Occupancy', 'navSection' => 'buildings', 'class' => 'Foo\\OccupancyPage',
                ]]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([
            'facility.buildings.occupancy' => [
                'name' => 'Occupancy', 'navSection' => 'buildings', 'navOrder' => 1000,
                'adminOnly' => false, 'class' => 'Foo\\OccupancyPage', 'module' => 'facility.buildings',
            ],
            'imports.core.conversion' => [
                'name' => 'Převod dat', 'icon' => 'cloud-download', 'navSection' => 'imports', 'navOrder' => 5,
                'adminOnly' => true, 'class' => 'Foo\\ConversionPage', 'module' => 'imports.core',
            ],
        ], $this->compiledItems('cs')[ConfigCompiler::PAGES_ITEM]);
        $this->assertSame(
            'Data conversion',
            $this->compiledItems('en')[ConfigCompiler::PAGES_ITEM]['imports.core.conversion']['name'],
        );
    }

    public function testSamePageOfAModuleLoadedTwiceIsAnError(): void
    {
        $this->stubModuleDir('imports.core');
        $module = ['id' => 'imports.core', 'name' => 'Imports', 'pages' => [
            ['id' => 'conversion', 'name' => 'Conversion', 'navSection' => 'imports', 'class' => 'A'],
        ]];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Page 'imports.core.conversion' is declared by more than one module");
        ConfigCompiler::compile(
            [ModuleDefinition::fromArray($module), ModuleDefinition::fromArray($module)],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testPagesCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/pages.jsonc', ['x' => ['class' => 'X']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.pages' is reserved for pages");

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [
                ['id' => ConfigCompiler::PAGES_ITEM, 'file' => 'config/pages.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testNoPagesCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::PAGES_ITEM]);
    }

    // ── miniApps (#184 U2, U3) ──────────────────────────────────────────────

    public function testMiniAppsCompileUnderTheirOwnIdWithLocalizedName(): void
    {
        $this->stubModuleDir('dev.demo');
        $this->stubModuleDir('facility.buildings');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'facility.buildings', 'name' => 'Buildings', 'miniApps' => [[
                    'id' => 'meters', 'name' => 'Meters', 'component' => 'meters',
                ]]]),
                ModuleDefinition::fromArray(['id' => 'dev.demo', 'name' => 'Demo', 'miniApps' => [[
                    'id' => 'clock', 'name' => 'Clock', 'name:cs' => 'Hodiny', 'icon' => 'clock',
                    'component' => 'clock', 'api' => 'Foo\\ClockApi', 'adminOnly' => true,
                    'navSection' => 'system', 'navOrder' => 5,
                ]]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        // Id miniaplikace není prefixované modulem — je v adrese /app/<id>/.
        $this->assertSame([
            'clock' => [
                'name' => 'Hodiny', 'icon' => 'clock', 'component' => 'clock', 'api' => 'Foo\\ClockApi',
                'adminOnly' => true, 'navSection' => 'system', 'navOrder' => 5, 'module' => 'dev.demo',
            ],
            'meters' => [
                'name' => 'Meters', 'component' => 'meters', 'adminOnly' => false,
                'navOrder' => 1000, 'module' => 'facility.buildings',
            ],
        ], $this->compiledItems('cs')[ConfigCompiler::MINI_APPS_ITEM]);
        $this->assertSame('Clock', $this->compiledItems('en')[ConfigCompiler::MINI_APPS_ITEM]['clock']['name']);
    }

    public function testSameMiniAppIdInTwoModulesIsAnErrorNamingBoth(): void
    {
        $this->stubModuleDir('dev.demo');
        $this->stubModuleDir('facility.buildings');
        $app = ['id' => 'clock', 'name' => 'Clock', 'component' => 'clock'];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Mini app 'clock' is declared by both 'dev.demo' and 'facility.buildings'");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'dev.demo', 'name' => 'Demo', 'miniApps' => [$app]]),
                ModuleDefinition::fromArray(['id' => 'facility.buildings', 'name' => 'Buildings', 'miniApps' => [$app]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testMiniAppsCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/miniApps.jsonc', ['x' => ['component' => 'x']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.miniApps' is reserved for miniApps");

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [
                ['id' => ConfigCompiler::MINI_APPS_ITEM, 'file' => 'config/miniApps.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testNoMiniAppsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::MINI_APPS_ITEM]);
    }

    // ── statusItems (#128 D6) ───────────────────────────────────────────────

    public function testStatusItemsOfAllModulesCompileIntoOneSortedCfgItem(): void
    {
        $this->stubModuleDir('core.system');
        $this->stubModuleDir('imports.core');
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'imports.core', 'name' => 'Imports', 'statusItems' => [
                    ['id' => 'imports.core.run', 'class' => 'Foo\\Run'],
                    ['id' => 'imports.core.early', 'order' => 5, 'class' => 'Foo\\Early'],
                ]]),
                ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System', 'statusItems' => [
                    ['id' => 'core.system.dataSource', 'order' => 10, 'class' => 'Foo\\DataSource'],
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([
            'imports.core.early'     => ['order' => 5, 'class' => 'Foo\\Early'],
            'core.system.dataSource' => ['order' => 10, 'class' => 'Foo\\DataSource'],
            'imports.core.run'       => ['order' => 1000, 'class' => 'Foo\\Run'],
        ], $this->compiledItems('cs')[ConfigCompiler::STATUS_PROVIDERS_ITEM]);
    }

    public function testDuplicateStatusItemProviderAcrossModulesIsAnError(): void
    {
        $this->stubModuleDir('core.system');
        $this->stubModuleDir('imports.core');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Status item provider 'shared.provider' is declared by more than one module");
        ConfigCompiler::compile(
            [
                ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System', 'statusItems' => [['id' => 'shared.provider', 'class' => 'A']]]),
                ModuleDefinition::fromArray(['id' => 'imports.core', 'name' => 'Imports', 'statusItems' => [['id' => 'shared.provider', 'class' => 'B']]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testStatusProvidersCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/providers.jsonc', ['x' => ['class' => 'X']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.status.providers' is reserved for statusItems");

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [
                ['id' => ConfigCompiler::STATUS_PROVIDERS_ITEM, 'file' => 'config/providers.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testNoStatusItemsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::STATUS_PROVIDERS_ITEM]);
    }

    public function testNoSendPurposesCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::SEND_PURPOSES_ITEM]);
    }

    // ── aiFunctions (#85 D36) ───────────────────────────────────────────────

    /** @param list<array<string, mixed>> $functions */
    private function aiModule(string $moduleId, array $functions): ModuleDefinition
    {
        $this->stubModuleDir($moduleId);

        return ModuleDefinition::fromArray(['id' => $moduleId, 'name' => $moduleId, 'aiFunctions' => $functions]);
    }

    public function testAiFunctionsOfAllModulesCompileIntoOneLocalizedCfgItem(): void
    {
        ConfigCompiler::compile(
            [
                $this->aiModule('core.ai', [
                    ['id' => 'chat.default', 'name' => 'Assistant chat', 'name:cs' => 'Chat asistenta', 'tier' => 'balanced',
                        'defaults' => ['maxTokens' => 4096], 'requires' => ['tools']],
                ]),
                $this->aiModule('core.mail', [
                    ['id' => 'mail.extraction', 'name' => 'Mail extraction', 'name:cs' => 'Vytěžení pošty',
                        'description' => 'Extracts documents', 'description:cs' => 'Vytěží doklady', 'tier' => 'balanced',
                        'defaults' => ['maxTokens' => 32768, 'temperature' => 0], 'requires' => ['pdf']],
                ]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([
            'chat.default' => ['tier' => 'balanced', 'defaults' => ['maxTokens' => 4096], 'requires' => ['tools'], 'name' => 'Chat asistenta'],
            'mail.extraction' => [
                // JSON zápis 0.0 → 0; registr ji čte jako float (AiFunctionRegistryTest).
                'tier' => 'balanced', 'defaults' => ['maxTokens' => 32768, 'temperature' => 0], 'requires' => ['pdf'],
                'name' => 'Vytěžení pošty', 'description' => 'Vytěží doklady',
            ],
        ], $this->compiledItems('cs')[ConfigCompiler::AI_FUNCTIONS_ITEM]);
        $this->assertSame('Mail extraction', $this->compiledItems('en')[ConfigCompiler::AI_FUNCTIONS_ITEM]['mail.extraction']['name']);
        $this->assertSame('Extracts documents', $this->compiledItems('en')[ConfigCompiler::AI_FUNCTIONS_ITEM]['mail.extraction']['description']);
    }

    public function testDuplicateAiFunctionAcrossModulesIsAnError(): void
    {
        $function = ['id' => 'mail.extraction', 'name' => 'X', 'tier' => 'fast', 'defaults' => ['maxTokens' => 1]];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("AI function 'mail.extraction' is declared by more than one module (again in 'core.other')");
        ConfigCompiler::compile(
            [$this->aiModule('core.mail', [$function]), $this->aiModule('core.other', [$function])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testNoAiFunctionsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::AI_FUNCTIONS_ITEM]);
    }

    // ── deklarace tisků (#90 D47) ───────────────────────────────────────────

    /** @param list<array<string, mixed>> $declarations */
    private function printsModule(string $moduleId, array $declarations): ModuleDefinition
    {
        $this->writeConfigFile(
            $this->tmpDir . '/modules/' . str_replace('.', '/', $moduleId),
            'config/prints.jsonc',
            $declarations,
        );

        return ModuleDefinition::fromArray([
            'id' => $moduleId, 'name' => $moduleId, 'prints' => [['file' => 'config/prints.jsonc']],
        ]);
    }

    public function testPrintDeclarationsCompileIntoOneLocalizedCfgItem(): void
    {
        ConfigCompiler::compile(
            [
                $this->printsModule('docs.invoicesOut', [[
                    'id'        => 'docs.invoicesOut.invoice',
                    'name'      => 'Invoice', 'name:cs' => 'Faktura',
                    'table'     => 'docs_core_heads',
                    'filter'    => ['doc_type' => ['invno']],
                    'docStates' => [40],
                    'builder'   => 'Some\\Builder',
                    'template'  => '@docs.invoicesOut/invoice',
                    'textSlots' => ['header', 'emailBody'],
                    'order'     => 10,
                ]]),
                $this->printsModule('economy.accounting', [[
                    'id'    => 'economy.accounting.docJournal',
                    'name'  => 'Accounting entries', 'name:cs' => 'Kontace',
                    'table' => 'docs_core_heads',
                ]]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['cs', 'en'],
            $this->tmpDir . '/output',
        );

        // Jen to, co potřebuje agenda textů — builder ani šablona v konfiguraci nejsou.
        $this->assertSame([
            'docs.invoicesOut.invoice' => [
                'name'      => 'Faktura',
                'table'     => 'docs_core_heads',
                'filter'    => ['doc_type' => ['invno']],
                'textSlots' => ['header', 'emailBody'],
                'order'     => 10,
            ],
            'economy.accounting.docJournal' => ['name' => 'Kontace', 'table' => 'docs_core_heads'],
        ], $this->compiledItems('cs')[ConfigCompiler::PRINTS_ITEM]);
        $this->assertSame(
            'Invoice',
            $this->compiledItems('en')[ConfigCompiler::PRINTS_ITEM]['docs.invoicesOut.invoice']['name'],
        );
    }

    public function testNoPrintDeclarationsCompileToEmptyItem(): void
    {
        $this->stubModuleDir('core.system');

        ConfigCompiler::compile(
            [$this->makeModule('core.system', [])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );

        $this->assertSame([], $this->compiledItems('en')[ConfigCompiler::PRINTS_ITEM]);
    }

    public function testPrintDeclarationsCfgItemIsReserved(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/prints';
        $this->writeConfigFile($modulePath, 'config/declarations.jsonc', ['x' => ['name' => 'X']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("cfgItem 'core.prints.declarations' is reserved for print declarations");

        ConfigCompiler::compile(
            [$this->makeModule('core.prints', [
                ['id' => ConfigCompiler::PRINTS_ITEM, 'file' => 'config/declarations.jsonc'],
            ])],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testSendPurposeDeclaredByTwoModulesStopsCompilation(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/Send purpose 'invoices' is declared by more than one module/");

        ConfigCompiler::compile(
            [
                $this->purposeModule('base.persons', [['id' => 'invoices', 'name' => 'Invoices']]),
                $this->purposeModule('economy.contracts', [['id' => 'invoices', 'name' => 'Invoices again']]),
            ],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    public function testJournalDimensionOfUnknownTableStopsCompilation(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/dimension 'asset'.*unknown table 'economy_assets_assets'/");

        ConfigCompiler::compile(
            [$this->dimensionModule('economy.assets')],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
            [],
            ['docs_core_rows' => null],
        );
    }

    public function testSameJournalDimensionInTwoModulesStopsCompilation(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/dimension 'asset' is declared by more than one module/");

        ConfigCompiler::compile(
            [$this->dimensionModule('economy.assets'), $this->dimensionModule('economy.other')],
            new ModulePathResolver([$this->tmpDir . '/modules']),
            ['en'],
            $this->tmpDir . '/output',
        );
    }

    // ── jazyky kompilace (#90 D29) ──────────────────────────────────────────

    public function testLanguagesAreUiLanguagesWithoutDocumentLanguages(): void
    {
        $modulePath = $this->tmpDir . '/modules/core/system';
        $this->writeConfigFile($modulePath, 'config/app.jsonc', ['name' => 'App']);
        $module = $this->makeModule('core.system', [['id' => 'core.app', 'file' => 'config/app.jsonc']]);

        $this->assertSame(
            ['cs', 'en'],
            ConfigCompiler::languages([$module], new ModulePathResolver([$this->tmpDir . '/modules'])),
        );
    }

    public function testLanguagesIncludeDocumentLanguagesFromRawConfig(): void
    {
        $modulePath = $this->tmpDir . '/modules/world/base';
        $this->writeConfigFile($modulePath, 'config/documentLanguages.jsonc', [
            'cs' => ['name' => 'Czech'],
            'en' => ['name' => 'English'],
            'sk' => ['name' => 'Slovak'],
            'de' => ['name' => 'German'],
        ]);
        $module = $this->makeModule('world.base', [
            ['id' => ConfigCompiler::DOCUMENT_LANGUAGES_ITEM, 'file' => 'config/documentLanguages.jsonc'],
        ]);

        $this->assertSame(
            ['cs', 'en', 'sk', 'de'],
            ConfigCompiler::languages([$module], new ModulePathResolver([$this->tmpDir . '/modules'])),
        );
    }

    // ── navSections / settingsSections z module.jsonc (#170 D13) ────────────

    /** Instalační modul se sekcemi sidebaru a Nastavení v souborech konfigurace. */
    private function installModuleWithSections(string $id = 'install.base'): ModuleDefinition
    {
        $modulePath = $this->tmpDir . '/modules/' . str_replace('.', '/', $id);
        $this->writeConfigFile($modulePath, 'config/navSections.jsonc', ['sections' => [
            ['id' => 'basic', 'name' => 'Basic', 'name:cs' => 'Základní', 'icon' => 'folder', 'order' => 10],
            ['id' => 'system', 'name' => 'System', 'name:cs' => 'Systém', 'order' => 50],
        ]]);
        $this->writeConfigFile($modulePath, 'config/settingsSections.jsonc', ['sections' => [
            ['id' => 'app', 'name' => 'Application', 'name:cs' => 'Aplikace', 'order' => 1],
            ['id' => 'other', 'name' => 'Other', 'name:cs' => 'Ostatní', 'order' => 100, 'subsections' => [
                ['id' => 'other.system', 'name' => 'System', 'name:cs' => 'Systém', 'order' => 10],
            ]],
        ]]);

        return $this->makeModule($id, [
            ['id' => ConfigCompiler::SETTINGS_SECTIONS_ITEM, 'file' => 'config/settingsSections.jsonc'],
            ['id' => ConfigCompiler::NAV_SECTIONS_ITEM, 'file' => 'config/navSections.jsonc'],
        ]);
    }

    /** @param array<string, mixed> $fields */
    private function sectionModule(string $id, array $fields): ModuleDefinition
    {
        $this->stubModuleDir($id);

        return ModuleDefinition::fromArray(['id' => $id, 'name' => $id, 'kind' => 'addon'] + $fields);
    }

    /** @param list<ModuleDefinition> $modules */
    private function compileSections(array $modules, array $languages = ['cs', 'en']): void
    {
        ConfigCompiler::compile(
            $modules,
            new ModulePathResolver([$this->tmpDir . '/modules']),
            $languages,
            $this->tmpDir . '/output',
        );
    }

    public function testModuleSectionsAreAppendedToInstallModuleSectionsAndLocalized(): void
    {
        // Pořadí jako z resolveru: závislosti před instalačním modulem.
        $this->compileSections([
            $this->sectionModule('facility.core', [
                'navSections' => [
                    ['id' => 'facility', 'name' => 'Facility', 'name:cs' => 'Správa budovy', 'name:en' => 'Facility', 'icon' => 'company', 'order' => 37],
                ],
                'settingsSections' => [
                    ['id' => 'facility', 'name' => 'Facility', 'name:cs' => 'Správa budovy', 'order' => 16, 'subsections' => [
                        ['id' => 'facility.meters', 'name' => 'Meters', 'name:cs' => 'Měřiče', 'order' => 10],
                    ]],
                ],
            ]),
            $this->installModuleWithSections(),
        ]);

        $cs = $this->compiledItems('cs');
        $this->assertSame(
            [
                ['id' => 'basic', 'name' => 'Základní', 'icon' => 'folder', 'order' => 10],
                ['id' => 'system', 'name' => 'Systém', 'order' => 50],
                ['id' => 'facility', 'name' => 'Správa budovy', 'icon' => 'company', 'order' => 37],
            ],
            $cs[ConfigCompiler::NAV_SECTIONS_ITEM]['sections'],
        );
        $this->assertSame(
            [
                ['id' => 'app', 'name' => 'Aplikace', 'order' => 1],
                ['id' => 'other', 'name' => 'Ostatní', 'order' => 100, 'subsections' => [
                    ['id' => 'other.system', 'name' => 'Systém', 'order' => 10],
                ]],
                ['id' => 'facility', 'name' => 'Správa budovy', 'order' => 16, 'subsections' => [
                    ['id' => 'facility.meters', 'name' => 'Měřiče', 'order' => 10],
                ]],
            ],
            $cs[ConfigCompiler::SETTINGS_SECTIONS_ITEM]['sections'],
        );

        $en = $this->compiledItems('en');
        $this->assertSame('Facility', $en[ConfigCompiler::NAV_SECTIONS_ITEM]['sections'][2]['name']);
        $this->assertSame('Meters', $en[ConfigCompiler::SETTINGS_SECTIONS_ITEM]['sections'][2]['subsections'][0]['name']);
    }

    public function testSectionsOfSeveralModulesAreAllAppended(): void
    {
        $this->compileSections([
            $this->sectionModule('facility.core', ['navSections' => [['id' => 'facility', 'name' => 'Facility', 'order' => 37]]]),
            $this->sectionModule('network.core', ['navSections' => [['id' => 'network', 'name' => 'Network', 'order' => 38]]]),
            $this->installModuleWithSections(),
        ], ['en']);

        $this->assertSame(
            ['basic', 'system', 'facility', 'network'],
            array_column($this->compiledItems('en')[ConfigCompiler::NAV_SECTIONS_ITEM]['sections'], 'id'),
        );
    }

    public function testModuleSectionCollidingWithInstallModuleSectionIsAnError(): void
    {
        $modules = [
            $this->sectionModule('facility.core', ['navSections' => [['id' => 'system', 'name' => 'Facility', 'order' => 37]]]),
            $this->installModuleWithSections(),
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Navigation section 'system' is declared by both 'install.base' and 'facility.core'");
        $this->compileSections($modules);
    }

    public function testSettingsSectionCollidingWithInstallModuleSectionIsAnError(): void
    {
        $modules = [
            $this->sectionModule('facility.core', ['settingsSections' => [['id' => 'other', 'name' => 'Facility', 'order' => 16]]]),
            $this->installModuleWithSections(),
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Settings section 'other' is declared by both 'install.base' and 'facility.core'");
        $this->compileSections($modules);
    }

    public function testSameSectionInTwoModulesIsAnError(): void
    {
        $modules = [
            $this->sectionModule('facility.core', ['settingsSections' => [['id' => 'facility', 'name' => 'Facility', 'order' => 16]]]),
            $this->sectionModule('facility.rooms', ['settingsSections' => [['id' => 'facility', 'name' => 'Rooms', 'order' => 17]]]),
            $this->installModuleWithSections(),
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Settings section 'facility' is declared by both 'facility.core' and 'facility.rooms'");
        $this->compileSections($modules);
    }

    public function testModuleSectionsWithoutInstallModuleCfgItemAreAnError(): void
    {
        $modules = [
            $this->sectionModule('facility.core', ['navSections' => [['id' => 'facility', 'name' => 'Facility', 'order' => 37]]]),
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Module 'facility.core' declares navSections, but no active install module provides cfgItem 'global.navSections'");
        $this->compileSections($modules);
    }

    public function testSettingsSectionsWithoutInstallModuleCfgItemAreAnError(): void
    {
        $modulePath = $this->tmpDir . '/modules/install/base';
        $this->writeConfigFile($modulePath, 'config/navSections.jsonc', ['sections' => []]);
        $modules = [
            $this->sectionModule('facility.core', ['settingsSections' => [['id' => 'facility', 'name' => 'Facility', 'order' => 16]]]),
            $this->makeModule('install.base', [['id' => ConfigCompiler::NAV_SECTIONS_ITEM, 'file' => 'config/navSections.jsonc']]),
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Module 'facility.core' declares settingsSections, but no active install module provides cfgItem 'global.settingsSections'");
        $this->compileSections($modules);
    }

    public function testWithoutModuleSectionsTheCfgItemsStayAsTheInstallModuleWroteThem(): void
    {
        $this->stubModuleDir('core.system');
        $this->compileSections([$this->makeModule('core.system', []), $this->installModuleWithSections()], ['cs']);

        $cs = $this->compiledItems('cs');
        $this->assertSame(['basic', 'system'], array_column($cs[ConfigCompiler::NAV_SECTIONS_ITEM]['sections'], 'id'));
        $this->assertSame(['app', 'other'], array_column($cs[ConfigCompiler::SETTINGS_SECTIONS_ITEM]['sections'], 'id'));
    }

    public function testWithoutModuleSectionsNoSectionCfgItemIsCreated(): void
    {
        $this->stubModuleDir('core.system');
        $this->compileSections([$this->makeModule('core.system', [])], ['en']);

        $items = $this->compiledItems('en');
        $this->assertArrayNotHasKey(ConfigCompiler::NAV_SECTIONS_ITEM, $items);
        $this->assertArrayNotHasKey(ConfigCompiler::SETTINGS_SECTIONS_ITEM, $items);
    }
}
