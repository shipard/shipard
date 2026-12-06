<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Records\Format\DocumentRecordFormat;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\RecordDefinition;
use Shipard\Module\Imports\Core\Connector\RecordFilter;
use Shipard\Module\Imports\Core\Connector\RecordGroup;
use Shipard\Module\Imports\Core\Connector\RecordSource;
use Shipard\Module\Imports\Core\Connector\RecordSourceRules;
use Shipard\Module\Imports\Core\Connector\SourceRecord;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithoutMaps;

/**
 * Pravidla záznamů konektoru pro oblast záznamů (#185 D113,
 * tasks/import-records.md U2).
 */
class RecordSourceRulesTest extends TestCase
{
    protected function setUp(): void
    {
        $root = dirname(__DIR__, 6);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 6) . '/modules']));
    }

    private static function area(): PlanArea
    {
        return new PlanArea(
            'documents',
            'Documents',
            'docs_core_heads',
            'documents',
            kind: PlanArea::KIND_RECORDS,
            references: ['persons', 'numberSeries'],
            format: DocumentRecordFormat::FORMAT,
            skipWhenNotConverted: ['numberSeries'],
        );
    }

    /** @return array<string, MapDefinition> */
    private static function maps(): array
    {
        return [
            'persons' => new MapDefinition('persons', 'Persons', 'base_persons_persons'),
            'series' => new MapDefinition('series', 'Series', 'docs_core_number_series', area: 'numberSeries'),
            'items' => new MapDefinition('items', 'Items', 'economy_items'),
        ];
    }

    /** @param array<string, mixed>|null $payload */
    private static function record(?array $payload = ['docType' => 'invoiceIssued'], ?string $blocked = null, string $key = 'D-1', string $group = 'FV', string $label = '1230001', ?string $date = '2023-02-14'): SourceRecord
    {
        return new SourceRecord($key, $group, $label, $date, $payload, $blocked);
    }

    public function testDefinitionNamesARecordsAreaOfThePlanInItsFormat(): void
    {
        $plan = ConversionPlan::fromConfig(null);

        $this->assertSame([], RecordSourceRules::definitionViolations('testSystem', [], $plan));
        $this->assertSame([], RecordSourceRules::definitionViolations('testSystem', [new RecordDefinition('documents', DocumentRecordFormat::FORMAT)], $plan));
        $this->assertSame(
            ["Import connector 'testSystem': recordDefinitions() must return a list"],
            RecordSourceRules::definitionViolations('testSystem', 'documents', $plan),
        );
        $this->assertSame(
            [
                "Import connector 'testSystem': recordDefinitions() must return RecordDefinition objects",
                "Import connector 'testSystem': records of the area 'persons', which is not a records area",
                "Import connector 'testSystem': records of the area 'documents' have the format 'shpd.other.v1', but the plan expects 'shpd.docs.document.v1'",
                "Import connector 'testSystem': records of the area 'documents' are defined twice",
            ],
            RecordSourceRules::definitionViolations('testSystem', [
                'documents',
                // Oblast mimo plán zdroje dat není porušení — záznamy nikdo nečte (D125).
                new RecordDefinition('ghosts', DocumentRecordFormat::FORMAT),
                new RecordDefinition('persons', DocumentRecordFormat::FORMAT),
                new RecordDefinition('documents', 'shpd.other.v1'),
                new RecordDefinition('documents', DocumentRecordFormat::FORMAT),
            ], $plan),
        );
    }

    public function testFixtureConnectorFillsTheDocumentsArea(): void
    {
        $connector = new TestSystemConnector();
        $plan = ConversionPlan::fromConfig(null);

        $this->assertInstanceOf(RecordSource::class, $connector);
        $this->assertSame([], RecordSourceRules::definitionViolations('testSystem', $connector->recordDefinitions(), $plan));
        $this->assertSame(DocumentRecordFormat::FORMAT, RecordSourceRules::definitionOf($connector, 'documents')?->format);
        $this->assertNull(RecordSourceRules::definitionOf($connector, 'persons'));
        // Konektor bez rozhraní oblast záznamů neplní.
        $this->assertNull(RecordSourceRules::definitionOf(new WithoutMaps(), 'documents'));
    }

    public function testGroupsAreAListWithUniqueIds(): void
    {
        $this->assertSame([], RecordSourceRules::groupViolations('testSystem', [
            new RecordGroup('FV', 'Issued invoices', 12, ['cs' => 'Faktury vydané']),
            new RecordGroup('PRIJ', 'Receipts', 3, convertible: false, reason: 'Typ dokladu Nový Shipard nemá.'),
        ]));
        $this->assertSame(
            ["Import connector 'testSystem': recordGroups() must return a list"],
            RecordSourceRules::groupViolations('testSystem', null),
        );
        $this->assertSame(
            [
                "Import connector 'testSystem': recordGroups() must return RecordGroup objects",
                "Import connector 'testSystem': record group 'FV' is returned twice",
            ],
            RecordSourceRules::groupViolations('testSystem', ['FV', new RecordGroup('FV', 'A', 1), new RecordGroup('FV', 'B', 2)]),
        );
    }

    public function testGroupThatIsNotConvertedNeedsAReason(): void
    {
        $group = new RecordGroup('FV', 'Issued invoices', 12, ['cs' => 'Faktury vydané']);
        $this->assertSame(['Faktury vydané', 'Issued invoices', 'Issued invoices'], [$group->nameIn('cs'), $group->nameIn('en'), $group->nameIn('de')]);

        foreach ([
            static fn () => new RecordGroup('', 'A', 1),
            static fn () => new RecordGroup(str_repeat('x', 41), 'A', 1),
            static fn () => new RecordGroup('FV', '', 1),
            static fn () => new RecordGroup('FV', 'A', -1),
            static fn () => new RecordGroup('FV', 'A', 1, reason: 'why'),
            static fn () => new RecordGroup('FV', 'A', 1, convertible: false),
            static fn () => new RecordGroup('FV', 'A', 1, convertible: false, reason: ' '),
        ] as $index => $create) {
            try {
                $create();
                $this->fail("group {$index} should be refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('Record group', $e->getMessage());
            }
        }
    }

    public function testRecordCarriesEitherAPayloadOrAReason(): void
    {
        $area = self::area();
        $maps = self::maps();

        $this->assertSame([], RecordSourceRules::recordViolations(self::record(), $area, $maps));
        $this->assertSame([], RecordSourceRules::recordViolations(self::record(null, 'Doklad je jen potvrzený.'), $area, $maps));
        $this->assertSame(
            ['the record has neither a payload nor a reason why it is blocked'],
            RecordSourceRules::recordViolations(self::record(null), $area, $maps),
        );
        $this->assertSame(
            ['a blocked record must not carry a payload', 'blocked must not be an empty string'],
            RecordSourceRules::recordViolations(self::record(['docType' => 'invoiceIssued'], ' '), $area, $maps),
        );
    }

    public function testRecordKeyGroupLabelAndDateHaveLimits(): void
    {
        $area = self::area();
        $this->assertSame(
            [
                'the key must have 1–60 characters',
                'the group must have 1–40 characters',
                'the label must have at most 100 characters',
                'the date must be YYYY-MM-DD',
            ],
            RecordSourceRules::recordViolations(
                self::record(key: str_repeat('k', 61), group: '', label: str_repeat('č', 101), date: '14.2.2023'),
                $area,
                self::maps(),
            ),
        );
        $this->assertSame(['the key must have 1–60 characters'], RecordSourceRules::recordViolations(self::record(key: ''), $area, self::maps()));
        // Sto znaků s diakritikou se do popisu vejde; datum záznam mít nemusí.
        $this->assertSame([], RecordSourceRules::recordViolations(self::record(label: str_repeat('č', 100), date: null), $area, self::maps()));
    }

    public function testPayloadMustNotCarryTheSource(): void
    {
        $this->assertSame(
            ["the payload must not carry 'source' — the converter fills the lineage"],
            RecordSourceRules::recordViolations(self::record(['docType' => 'invoiceIssued', 'source' => ['kind' => 'old']]), self::area(), self::maps()),
        );
    }

    public function testMapReferencesAnywhereInThePayloadNameAMapOfAReferencedArea(): void
    {
        $area = self::area();
        $maps = self::maps();
        $payload = static fn (array $extra): array => $extra + ['docType' => 'invoiceIssued'];

        // Odkaz jako celá hodnota, jako `ref` strany i v řádku; reference formátu se nehlídají.
        $this->assertSame([], RecordSourceRules::recordViolations(self::record($payload([
            'numberSeries' => ['map' => 'series', 'key' => 'N1'],
            'customer' => ['ref' => ['map' => 'persons', 'key' => 'A'], 'name' => 'Odběratel'],
            'supplier' => '@OWN',
            'rows' => [['item' => ['ref' => '@I1'], 'unit' => 'pcs']],
        ])), $area, $maps));

        $this->assertSame(
            [
                "numberSeries: refers to the map 'ghosts', which the connector does not have",
                "rows.0.item: refers to the map 'items' of the area 'items', which the area 'documents' does not name in references",
                "rows.1.item.ref: a reference needs 'key' of 1–100 characters",
                "customer.ref: a reference needs 'map' to be the id of a map",
            ],
            RecordSourceRules::recordViolations(self::record($payload([
                'numberSeries' => ['map' => 'ghosts', 'key' => 'N1'],
                'rows' => [
                    ['item' => ['map' => 'items', 'key' => 'I1']],
                    ['item' => ['ref' => ['map' => 'items', 'key' => '']]],
                ],
                'customer' => ['ref' => ['map' => 7, 'key' => 'A']],
            ])), $area, $maps),
        );
    }

    public function testMapReferenceIsANodeWithExactlyMapAndKey(): void
    {
        $this->assertTrue(RecordSourceRules::isMapReference(['map' => 'persons', 'key' => 'A']));
        $this->assertTrue(RecordSourceRules::isMapReference(['key' => 'A', 'map' => 'persons']));
        $this->assertFalse(RecordSourceRules::isMapReference(['map' => 'persons', 'key' => 'A', 'name' => 'x']));
        $this->assertFalse(RecordSourceRules::isMapReference(['ref' => '@A']));
        $this->assertFalse(RecordSourceRules::isMapReference(['map' => 'persons']));
        $this->assertFalse(RecordSourceRules::isMapReference('@A'));
        $this->assertFalse(RecordSourceRules::isMapReference(42));
    }

    public function testFilterNarrowsByKeysGroupsAndDates(): void
    {
        $this->assertTrue(RecordFilter::all()->isAll());
        $this->assertTrue(RecordFilter::all()->matches('D-1', 'FV', null));

        $filter = new RecordFilter(keys: ['D-1', 'D-2'], groups: ['FV'], from: '2023-01-01', to: '2023-12-31', limit: 5);
        $this->assertFalse($filter->isAll());
        $this->assertTrue($filter->matches('D-1', 'FV', '2023-06-30'));
        $this->assertFalse($filter->matches('D-3', 'FV', '2023-06-30'));
        $this->assertFalse($filter->matches('D-1', 'FP', '2023-06-30'));
        $this->assertFalse($filter->matches('D-1', 'FV', '2022-12-31'));
        $this->assertFalse($filter->matches('D-1', 'FV', '2024-01-01'));
        // Záznam bez data rozsahem dat neprojde.
        $this->assertFalse($filter->matches('D-1', 'FV', null));
        $this->assertTrue((new RecordFilter(groups: ['FV']))->matches('D-9', 'FV', null));
        $this->assertFalse((new RecordFilter(limit: 1))->isAll());

        foreach ([
            static fn () => new RecordFilter(from: '1.1.2023'),
            static fn () => new RecordFilter(to: '2023-13-01'),
            static fn () => new RecordFilter(from: '2023-02-01', to: '2023-01-01'),
            static fn () => new RecordFilter(limit: 0),
        ] as $index => $create) {
            try {
                $create();
                $this->fail("filter {$index} should be refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('Record filter', $e->getMessage());
            }
        }
    }
}
