<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Dataset;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Core\Exchange\Dataset\DatasetException;
use Shipard\Module\Core\Exchange\Dataset\DatasetSectionRules;
use Shipard\Module\Core\Exchange\Dataset\DatasetSections;
use Shipard\Module\Test\DatasetSection\ThingsSection;
use Shipard\Module\Test\DatasetSection\WalkedSection;

/**
 * Bod rozšíření `datasetSections` (#224 U3): registr sekcí modulů a pravidla
 * deklarací nad fixturou `tests/Fixtures/modules/test/datasetSection` a nad
 * skutečným stromem `modules/`.
 */
class DatasetSectionsTest extends TestCase
{
    private const string SECTION = 'Shipard\\Module\\Test\\DatasetSection\\ThingsSection';
    private const string NOT_A_SECTION = 'Shipard\\Module\\Test\\DatasetSection\\NotASection';
    private const string NO_SCHEMA = 'Shipard\\Module\\Test\\DatasetSection\\NoSchemaSection';

    private static function mainModulesPath(): string
    {
        return dirname(__DIR__, 6) . '/modules';
    }

    private static function fixturesPath(): string
    {
        return dirname(__DIR__, 5) . '/Fixtures/modules';
    }

    protected function setUp(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([self::mainModulesPath(), self::fixturesPath()]));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([self::mainModulesPath()]));
    }

    /** @param list<array{id: string, class: string}> $sections */
    private function module(string $id, array $sections): ModuleDefinition
    {
        return ModuleDefinition::fromArray(['id' => $id, 'name' => $id, 'datasetSections' => $sections]);
    }

    // ── pravidla ────────────────────────────────────────────────────────────

    public function testFixtureTreeHasNoViolations(): void
    {
        $definitions = ModuleLoader::loadAllModules(new ModulePathResolver([self::fixturesPath()]));
        $this->assertSame([], DatasetSectionRules::violations($definitions));
    }

    public function testRealModuleTreeHasNoViolations(): void
    {
        $definitions = ModuleLoader::loadAllModules(new ModulePathResolver([self::mainModulesPath()]));
        // S adresářem scénářů: sekce s průchodem musí mít svůj soubor v tests/e2e/.
        $this->assertSame([], DatasetSectionRules::violations($definitions, dirname(__DIR__, 6) . '/tests/e2e'));
    }

    public function testWalkthroughSpecMustBeAFileNameAndExist(): void
    {
        $e2eDir = sys_get_temp_dir() . '/shpd_section_rules_' . bin2hex(random_bytes(6));
        mkdir($e2eDir, 0700, true);
        $module = $this->module('test.datasetSection', [['id' => WalkedSection::ID, 'class' => WalkedSection::class]]);
        try {
            WalkedSection::reset();
            $this->assertSame([], DatasetSectionRules::violations([$module]), 'bez adresáře se existence nehlídá');
            $this->assertSame(
                ["Module 'test.datasetSection': datasetSections 'testWalked' walkthrough spec 'test-walked.spec.mjs' does not exist in {$e2eDir}"],
                DatasetSectionRules::violations([$module], $e2eDir),
            );
            file_put_contents($e2eDir . '/' . WalkedSection::SPEC, '');
            $this->assertSame([], DatasetSectionRules::violations([$module], $e2eDir));

            WalkedSection::$spec = '../x.spec.mjs';
            $this->assertSame(
                ["Module 'test.datasetSection': datasetSections 'testWalked' walkthrough spec '../x.spec.mjs' is not a *.spec.mjs file name"],
                DatasetSectionRules::violations([$module], $e2eDir),
            );
        } finally {
            WalkedSection::reset();
            \Shipard\Module\Core\Exchange\Dataset\DatasetReader::removeTree($e2eDir);
        }
    }

    public function testCoreModulesDeclareNoSections(): void
    {
        // Sekce jádra jsou napevno v pořadí sady; bod rozšíření je pro doplňky.
        $definitions = ModuleLoader::loadAllModules(new ModulePathResolver([self::mainModulesPath()]));
        foreach ($definitions as $definition) {
            if ($definition->datasetSections !== []) {
                $this->assertSame('addon', $definition->kind->value, $definition->id);
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testSectionCollidingWithACoreSectionOrReservedFolderIsAViolation(): void
    {
        $this->assertSame(
            [
                "Module 'test.datasetSection': datasetSections 'docs' collides with a core section of the data set",
                "Module 'test.datasetSection': datasetSections 'expected' is a reserved folder of the data set",
            ],
            DatasetSectionRules::violations([$this->module('test.datasetSection', [
                ['id' => 'docs', 'class' => self::SECTION],
                ['id' => 'expected', 'class' => self::SECTION],
            ])]),
        );
    }

    public function testSameSectionInTwoModulesIsAViolation(): void
    {
        $violations = DatasetSectionRules::violations([
            $this->module('test.datasetSection', [['id' => 'testThings', 'class' => self::SECTION]]),
            $this->module('test.other', [['id' => 'testThings', 'class' => self::SECTION]]),
        ]);

        $this->assertContains(
            "Module 'test.other': datasetSections 'testThings' is already declared by module 'test.datasetSection'",
            $violations,
        );
    }

    public function testClassRulesAndMissingSchemaAreViolations(): void
    {
        $notASection = DatasetSectionRules::violations([$this->module('test.datasetSection', [['id' => 'x', 'class' => self::NOT_A_SECTION]])]);
        $this->assertCount(1, $notASection);
        $this->assertStringContainsString('does not implement Shipard\\Module\\Core\\Exchange\\Dataset\\DatasetSection', $notASection[0]);

        $foreign = DatasetSectionRules::violations([$this->module('test.other', [['id' => 'x', 'class' => self::SECTION]])]);
        $this->assertStringContainsString('is outside the module namespace', $foreign[0]);

        $noSchema = DatasetSectionRules::violations([$this->module('test.datasetSection', [['id' => 'x', 'class' => self::NO_SCHEMA]])]);
        $this->assertCount(1, $noSchema);
        $this->assertStringContainsString('has no schema file shpd.dataset.missing.v1.json', $noSchema[0]);
    }

    // ── registr ─────────────────────────────────────────────────────────────

    public function testRegistryKeepsTheOrderOfModulesAndKnowsTheOwner(): void
    {
        $sections = DatasetSections::fromDefinitions([
            $this->module('test.zzz', [['id' => 'later', 'class' => self::SECTION]]),
            $this->module('test.datasetSection', [
                ['id' => 'testThings', 'class' => self::SECTION],
                ['id' => 'second', 'class' => self::SECTION],
            ]),
            $this->module('test.none', []),
        ]);

        $this->assertSame(['later', 'testThings', 'second'], $sections->ids());
        $this->assertSame('test.datasetSection', $sections->moduleOf('second'));
        $this->assertNull($sections->moduleOf('persons'));
        $this->assertFalse($sections->isEmpty());
        $this->assertTrue(DatasetSections::none()->isEmpty());
    }

    public function testTreeRegistryReadsDefinitionsNotTheDataSource(): void
    {
        $sections = DatasetSections::forTree(new ModulePathResolver([self::fixturesPath()]));

        $this->assertSame(['testThings'], $sections->ids());
        $this->assertInstanceOf(ThingsSection::class, $sections->section('testThings'));
    }

    public function testTwoModulesWithTheSameSectionCannotBeLoadedTogether(): void
    {
        $this->expectException(DatasetException::class);
        $this->expectExceptionMessage("Dataset section 'testThings' is declared by two modules: test.datasetSection and test.other");
        DatasetSections::fromDefinitions([
            $this->module('test.datasetSection', [['id' => 'testThings', 'class' => self::SECTION]]),
            $this->module('test.other', [['id' => 'testThings', 'class' => self::SECTION]]),
        ]);
    }

    public function testDeclarationOutsideTheRulesIsAnExceptionNotASkippedSection(): void
    {
        $sections = DatasetSections::fromDefinitions([
            $this->module('test.datasetSection', [['id' => 'bad', 'class' => self::NOT_A_SECTION]]),
        ]);

        try {
            $sections->section('bad');
            $this->fail('třída mimo rozhraní');
        } catch (DatasetException $e) {
            $this->assertStringContainsString('does not implement', $e->getMessage());
        }
        try {
            $sections->section('unknown');
            $this->fail('neznámá sekce');
        } catch (DatasetException $e) {
            $this->assertStringContainsString("'unknown' is not declared by any module", $e->getMessage());
        }
    }

    public function testExporterAndSeederMustReportTheDeclaredSection(): void
    {
        // Třída sekce `testThings` deklarovaná pod jiným id by psala do cizí složky.
        $sections = DatasetSections::fromDefinitions([
            $this->module('test.datasetSection', [['id' => 'renamed', 'class' => self::SECTION]]),
        ]);
        $context = (new \ReflectionClass(\Shipard\Module\Core\Exchange\Dataset\SectionExportContext::class))
            ->newInstanceWithoutConstructor();

        $this->expectException(DatasetException::class);
        $this->expectExceptionMessage("Dataset section 'renamed': the exporter reports section 'testThings'");
        $sections->exporter('renamed', $context);
    }
}
