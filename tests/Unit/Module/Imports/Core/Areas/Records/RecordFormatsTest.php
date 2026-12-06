<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Records;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Core\Exchange\Records\RecordFormatContext;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Test\ImportPlanSteps\TestRecordFormat;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Registr formátů záznamů převodu (#185 D126): čte cfgItem složený z
 * `importRecordFormats` modulů — převodník sám žádný formát nezná jménem.
 */
final class RecordFormatsTest extends TestCase
{
    protected function setUp(): void
    {
        $root = dirname(__DIR__, 7);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));
        TestRecordFormat::reset();
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 7) . '/modules']));
    }

    /** @param array<string, mixed>|null $formats */
    private static function config(?array $formats): ConfigRuntime
    {
        return ConfigRuntimeFactory::fromItems($formats === null ? [] : [RecordFormats::CFG_ITEM => $formats]);
    }

    private function context(): RecordFormatContext
    {
        return new RecordFormatContext(
            $this->createStub(DataSourceConnection::class),
            self::config([]),
            $this->createStub(DataSourceConfig::class),
            $this->createStub(DocumentRegistry::class),
            [],
            null,
        );
    }

    public function testRegistryIsTheCompilerItem(): void
    {
        $this->assertSame(ConfigCompiler::IMPORT_RECORD_FORMATS_ITEM, RecordFormats::CFG_ITEM);
    }

    public function testRegistryReadsTheFormatsOfModules(): void
    {
        $formats = RecordFormats::fromConfig(self::config([TestRecordFormat::FORMAT => ['class' => TestRecordFormat::class]]));

        $this->assertNotNull($formats);
        $this->assertTrue($formats->has(TestRecordFormat::FORMAT));
        $this->assertFalse($formats->has('shpd.docs.document.v1'));
        $this->assertSame([TestRecordFormat::FORMAT], $formats->ids());
    }

    public function testDataSourceBeforeUpgradeHasNoRegistry(): void
    {
        // Chybějící cfgItem není „žádný formát“ — plán se pak proti formátům nekontroluje.
        $this->assertNull(RecordFormats::fromConfig(null));
        $this->assertNull(RecordFormats::fromConfig(self::config(null)));
        $this->assertSame([], RecordFormats::fromConfig(self::config([]))?->ids());
        $this->assertSame([], RecordFormats::empty()->ids());
    }

    public function testEntryWithoutAClassIsNotAFormat(): void
    {
        $formats = RecordFormats::fromConfig(self::config([
            TestRecordFormat::FORMAT => ['class' => TestRecordFormat::class],
            'shpd.test.broken.v1' => ['class' => ''],
            'shpd.test.other.v1' => 'not an entry',
        ]));

        $this->assertSame([TestRecordFormat::FORMAT], $formats?->ids());
    }

    public function testCreateBuildsTheFormatWithTheContext(): void
    {
        $context = $this->context();
        $format = (new RecordFormats([TestRecordFormat::FORMAT => TestRecordFormat::class]))->create(TestRecordFormat::FORMAT, $context);

        $this->assertInstanceOf(TestRecordFormat::class, $format);
        $this->assertSame([$context], TestRecordFormat::$contexts);
    }

    public function testUnknownFormatIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown record format 'shpd.test.record.v1'.");

        RecordFormats::empty()->create(TestRecordFormat::FORMAT, $this->context());
    }

    public function testMissingClassIsAnErrorOfTheDeclaration(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("importRecordFormats 'shpd.test.record.v1': class Shipard\\Module\\Test\\Missing not found");

        (new RecordFormats([TestRecordFormat::FORMAT => 'Shipard\\Module\\Test\\Missing']))->create(TestRecordFormat::FORMAT, $this->context());
    }

    public function testClassWithoutTheInterfaceIsAnErrorOfTheDeclaration(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("importRecordFormats 'shpd.test.record.v1': class " . self::class . ' does not implement RecordFormat');

        (new RecordFormats([TestRecordFormat::FORMAT => self::class]))->create(TestRecordFormat::FORMAT, $this->context());
    }
}
