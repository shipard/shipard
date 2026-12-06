<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Records\Format\DocumentRecordFormat;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Imports\Core\Areas\Records\RecordRunOptions;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithModuleRecords;
use Shipard\Module\Test\ImportPlanSteps\TestRecordFormat;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Oblast záznamů, jejíž krok i formát přidává modul (#185 D125, D126) —
 * konfigurace zdroje dat doplněná o `importPlanSteps` a `importRecordFormats`
 * fixturního modulu `test.importPlanSteps`, jako by byl ve zdroji dat
 * zapnutý. Převodník formát nezná jménem: bere ho z registru podle oblasti.
 */
final class ModuleRecordFormatTest extends RecordsTestCase
{
    /** Oblast kroku fixturního modulu (`WithModuleRecords::AREA`). */
    private const AREA = 'testRecords';

    private ConfigRuntime $compiled;

    protected function setUp(): void
    {
        parent::setUp();
        $this->compiled = $this->config;
        $this->config = $this->configWithModule();
        TestRecordFormat::reset();

        $this->loadSnapshot('converter.sql');
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId());
        (new AreaStore($this->db))->ensure($this->plan());
    }

    protected function onTearDown(): void
    {
        if (isset($this->prefix)) {
            $this->db->deleteWhere(RecordStore::TABLE, '[area] = %s', self::AREA);
        }
        // Řádek oblasti kroku z modulu — plán zdroje dat ji bez modulu nemá.
        $this->db->deleteWhere(AreaStore::TABLE, '[area] IN %in', [self::AREA, 'testProjects']);
        TestRecordFormat::reset();
        parent::onTearDown();
    }

    /** Zkompilovaná konfigurace zdroje dat + kroky a formáty fixturního modulu. */
    private function configWithModule(bool $withFormat = true): ConfigRuntime
    {
        $module = ModuleLoader::loadModule(dirname(__DIR__, 2) . '/Fixtures/modules/test/importPlanSteps');
        $items = (new \ReflectionProperty(ConfigRuntime::class, 'items'))->getValue($this->compiled);
        $items[ConversionPlan::PLAN_STEPS_ITEM] = [
            ...(array) ($items[ConversionPlan::PLAN_STEPS_ITEM] ?? []),
            ...array_map(static fn (array $step): array => ['module' => $module->id] + $step, $module->importPlanSteps),
        ];
        if ($withFormat) {
            foreach ($module->importRecordFormats as $format) {
                $items[RecordFormats::CFG_ITEM][$format['id']] = ['class' => $format['class']];
            }
        }
        return ConfigRuntimeFactory::fromItems($items);
    }

    protected function connectors(): ImportConnectors
    {
        return new ImportConnectors([TestSystemConnector::KIND => new WithModuleRecords($this->prefix)]);
    }

    public function testDataSourceRegistersTheFormatOfTheConverterItself(): void
    {
        // Formát dokladů je registrace doplňku jako každá jiná — ne výjimka v kódu.
        $this->assertSame([DocumentRecordFormat::FORMAT], RecordFormats::fromConfig($this->compiled)?->ids());
        $this->assertTrue($this->recordFormats()->has(TestRecordFormat::FORMAT));
        $this->assertSame('test.importPlanSteps', $this->plan()->step('testRecords')?->module);
    }

    public function testRecordsOfAModuleStepGoThroughTheFormatOfTheModule(): void
    {
        (new AreaStore($this->db))->setMode(self::AREA, AreaMode::Source, self::USER);

        $result = $this->recordConverter()->run($this->source(), self::AREA, new RecordRunOptions());

        $this->assertNull($result->refused);
        $this->assertSame(3, $result->processed);
        $this->assertSame(2, $result->of(RecordState::Converted));
        $this->assertSame(2, $result->created);
        $this->assertSame(1, $result->of(RecordState::Failed));

        // Formát dostal vyhodnocený pokyn s původem záznamu a prošel `finish()`.
        $this->assertSame([$this->prefix . 'M1', $this->prefix . 'M2'], array_keys(TestRecordFormat::$saved));
        $first = TestRecordFormat::$saved[$this->prefix . 'M1']['payload'];
        $this->assertSame('First', $first['name']);
        $this->assertSame(['kind' => self::KIND, 'ref' => $this->prefix . 'M1'], $first['source']);
        $this->assertTrue($first['finished']);
        // …a vznikl se zapojením zdroje dat.
        $this->assertSame($this->config, TestRecordFormat::$contexts[0]->config);
        $this->assertGreaterThan(0, TestRecordFormat::$released);

        // Výsledky po záznamech jsou v evidenci jako u dokladů.
        $known = (new RecordStore($this->db))->known($this->sourceId(), self::AREA);
        $this->assertSame(RecordState::Converted, $known[$this->prefix . 'M1']['state']);
        $this->assertSame(RecordState::Failed, $known[$this->prefix . 'M3']['state']);

        // Druhý běh nic nezakládá — záznam s původem formát už má.
        $again = $this->recordConverter()->run($this->source(), self::AREA, new RecordRunOptions());
        $this->assertSame(0, $again->created);
        $this->assertSame(2, $again->of(RecordState::Converted));
    }

    public function testCheckDoesNotSaveThroughTheFormat(): void
    {
        (new AreaStore($this->db))->setMode(self::AREA, AreaMode::Source, self::USER);

        $result = $this->recordConverter()->run($this->source(), self::AREA, new RecordRunOptions(check: true));

        $this->assertNull($result->refused);
        $this->assertSame(2, $result->of(RecordState::Ready));
        $this->assertSame(1, $result->of(RecordState::Failed));
        $this->assertSame([], TestRecordFormat::$saved);
    }

    public function testPlanWithAnAreaOfAnUnregisteredFormatIsRefused(): void
    {
        // Krok modulu v plánu, formát ne (modul formátu není zapnutý).
        $this->config = $this->configWithModule(false);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("records area 'testRecords' has unknown format 'shpd.test.record.v1' (step 'testRecords' of module 'test.importPlanSteps')");

        $this->plan();
    }

    public function testDataSourceWithoutTheModuleSkipsItsRecords(): void
    {
        // Plán zdroje dat bez modulu oblast nemá — definice konektoru se přeskočí (D125).
        $this->config = $this->compiled;

        try {
            $this->recordConverter()->run($this->source(), self::AREA, new RecordRunOptions());
            $this->fail('oblast mimo plán převést nejde');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::UNKNOWN_AREA, $e->rule);
        }
        $this->assertSame([], TestRecordFormat::$saved);
    }
}
