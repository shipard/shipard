<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\RefreshMapsAction;
use Shipard\Module\Imports\Core\Actions\SetupAction;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Úvodní nastavení zdroje převodu (#185 D33, D41, task U6, U7): dialog
 * s roky, uložení roku a obnova map — všechno v jedné transakci. Co se
 * nepřevádí, říká způsob oblasti ({@see AreaModesTest}).
 */
class SourceSetupTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const USER = 7;

    private ConfigRuntime $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
    }

    private function action(?ImportConnectors $connectors = null): SetupAction
    {
        return new class ($connectors ?? $this->connectors()) extends SetupAction {
            public function __construct(private readonly ImportConnectors $registry)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->registry;
            }
        };
    }

    private function context(bool $execute = false): RecordActionContext
    {
        return new RecordActionContext(
            RawRegistry::SOURCES,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            userId: self::USER,
            isAdmin: true,
            tables: $execute ? $this->tables : [],
        );
    }

    /** @return array<string, mixed> holý řádek zdroje, jak ho akce dostává */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    private function describe(?ImportConnectors $connectors = null): RecordActionDescriptor
    {
        return $this->action($connectors)->describe(RawRegistry::SOURCES, $this->source(), $this->context());
    }

    /** @param array<string, mixed> $values */
    private function runSetup(array $values, ?ImportConnectors $connectors = null): RecordActionResult
    {
        return $this->action($connectors)->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput($values), $this->context(true));
    }

    /** @return array<string, array<string, mixed>> pole dialogu podle id */
    private function fields(RecordActionDescriptor $descriptor): array
    {
        return array_column(array_map(static fn ($field): array => $field->toArray(), $descriptor->fields()), null, 'id');
    }

    private function day(mixed $value): ?string
    {
        return $value === null ? null : ($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10));
    }

    public function testDialogOffersTheYears(): void
    {
        $this->loadSnapshot();
        $record = $this->source();

        $descriptor = $this->describe();
        $this->assertSame(['Úvodní nastavení', RecordActionDescriptor::PRIMARY], [$descriptor->label, $descriptor->variant]);
        $fields = $this->fields($descriptor);
        // Volitelné mapy dialog nenabízí — „nepřevádí se“ je způsob oblasti (D67).
        $this->assertSame([SetupAction::FIELD_YEAR, 'skippedYears'], array_keys($fields));

        $year = $fields[SetupAction::FIELD_YEAR];
        $this->assertSame(['select', true], [$year['type'], $year['required']]);
        $this->assertArrayNotHasKey('default', $year);
        $this->assertSame(['2022', '2023', '2024'], array_column($year['options'], 'value'));
        $this->assertSame('Rok 2023 (01.01.2023 – 31.12.2023), dokladů: 3', $year['options'][1]['label']);
        $this->assertStringContainsString('počátečními stavy', $fields['skippedYears']['text']);

        // Bez konektoru nebo aktivního snímku se akce nenabízí.
        $this->assertTrue($this->action()->available(RawRegistry::SOURCES, $record, $this->context()));
        $this->assertFalse($this->action(new ImportConnectors())->available(RawRegistry::SOURCES, $record, $this->context()));
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'dropped'], '[source] = %i', (int) $record['id']);
        $this->assertFalse($this->action()->available(RawRegistry::SOURCES, $record, $this->context()));
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'active'], '[source] = %i', (int) $record['id']);
    }

    public function testSetupSavesTheYearAndRefreshes(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();

        $result = $this->runSetup([SetupAction::FIELD_YEAR => '2023']);
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertStringContainsString('Rok 2023', $result->message);

        $source = $this->source();
        $this->assertSame(['2023', '2023-01-01'], [(string) $source['first_fiscal_year'], $this->day($source['convert_from'])]);
        // Mapy obnovené pro nové období, politiky konektoru beze změny.
        foreach ([self::CC, self::BA] as $mapId) {
            $map = $this->map($mapId);
            $this->assertSame(['block', '2023-01-01'], [(string) $map['policy'], $this->day($map['period_from'])], $mapId);
            $this->assertNotNull($map['refreshed_at'], $mapId);
        }
        $this->assertSame([
            'A' => 'proposed/map/@A/sameCode',
            'B' => 'proposed/create/-/create',
            'C' => 'proposed/skip/-/unused',
            'D' => 'proposed/skip/-/unused',
        ], $this->decisions(self::CC));
        // Statistika je za období od roku 2023: účet Z z roku 2022 je nepoužitý.
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::BA)['Z']);
        // Úvodní nastavení o oblastech nerozhoduje — obnova map uloží jen návrh zdroje (D82).
        $this->assertSame(['undecided', 'source'], [(string) $this->area(self::CC)['mode'], (string) $this->area(self::CC)['proposed_mode']]);

        // Dialog ukazuje uložený stav; hlavní tlačítko už je obnova map.
        $descriptor = $this->describe();
        $this->assertSame(RecordActionDescriptor::SECONDARY, $descriptor->variant);
        $this->assertSame('2023', $this->fields($descriptor)[SetupAction::FIELD_YEAR]['default']);
        $refresh = new class ($this->connectors()) extends RefreshMapsAction {
            public function __construct(private readonly ImportConnectors $registry)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->registry;
            }
        };
        $this->assertSame(RecordActionDescriptor::PRIMARY, $refresh->describe(RawRegistry::SOURCES, $source, $this->context())->variant);

        // Jiný rok: nové období map; politiku, kterou mapě dal člověk, nastavení nemění.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'same'], '[id] = %i', (int) $this->map(self::CC)['id']);
        $this->runSetup([SetupAction::FIELD_YEAR => '2024']);
        $this->assertSame('same', (string) $this->map(self::CC)['policy']);
        $this->assertSame('2024-01-01', $this->day($this->source()['convert_from']));
        $this->assertSame('2024-01-01', $this->day($this->map(self::BA)['period_from']));
    }

    public function testFailedSetupChangesNothing(): void
    {
        $this->loadSnapshot();
        $sourceId = (int) $this->source()['id'];

        // Rok, který zdroj nemá, je chyba pole.
        try {
            $this->runSetup([SetupAction::FIELD_YEAR => '1999']);
            $this->fail('neznámý rok');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([SetupAction::FIELD_YEAR], array_keys($e->fieldErrors()));
        }

        // Obnova map selže až po uložení roku — transakce vrátí všechno.
        $failing = new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return (new TestSystemConnector())->fiscalYears($raw);
            }

            public function maps(): array
            {
                return (new TestSystemConnector())->maps();
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                throw new \RuntimeException('source values failed');
            }
        };
        try {
            $this->runSetup([SetupAction::FIELD_YEAR => '2023'], new ImportConnectors([TestSystemConnector::KIND => $failing]));
            $this->fail('selhání obnovy');
        } catch (\RuntimeException $e) {
            $this->assertSame('source values failed', $e->getMessage());
        }

        $source = $this->source();
        $this->assertNull($source['first_fiscal_year']);
        $this->assertNull($source['convert_from']);
        $this->assertSame([], $this->store->mapsOf($sourceId));
    }

    public function testSourceWithAChosenScopeGoesThroughTheScopeSetup(): void
    {
        $this->loadSnapshot();
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $dates = fn (): array => [
            $this->source()['first_fiscal_year'],
            $this->day($this->source()['convert_from']),
            $this->day($this->source()['usage_from']),
        ];

        // Rozsah bez Dokladů první rok nevolí (#225 D6) — akce se nenabízí.
        $this->registry->setScope($sourceId, ['persons']);
        $this->registry->setUsageFrom($sourceId, '2023-01-01');
        $this->assertFalse($this->action()->available(RawRegistry::SOURCES, $this->source(), $this->context()));

        // S Doklady rok zapisuje služba rozsahu (D8): dvě data, každé své.
        $this->registry->setScope($sourceId, ['persons', 'documents']);
        $this->assertTrue($this->action()->available(RawRegistry::SOURCES, $this->source(), $this->context()));
        $result = $this->runSetup([SetupAction::FIELD_YEAR => '2024']);
        $this->assertStringContainsString('Převod začíná rokem Rok 2024.', (string) $result->message);
        $this->assertSame(['2024', '2024-01-01', '2023-01-01'], $dates());
        $this->assertSame(['persons', 'documents'], json_decode((string) $this->source()['scope'], true));
        // Statistika map jde za používané období, ne za období dokladů.
        $this->assertSame('2023-01-01', $this->day($this->map('persons')['period_from']));

        // Způsoby srovná s rozsahem; nerozhodnutou oblast Úvodního nastavení nechá tomu kroku.
        $modes = AreaStore::modesOf((new AreaStore($this->db))->rows());
        $this->assertSame(
            ['undecided', 'source', 'manual', 'skip'],
            [($modes['fiscalYears'] ?? null)?->value ?? 'undecided', $modes['documents']->value, $modes['persons']->value, $modes['places']->value],
        );

        // Dřívější první rok: používané nezačínají po dokladech — posunou se s ním.
        $this->runSetup([SetupAction::FIELD_YEAR => '2022']);
        $this->assertSame(['2022', '2022-01-01', '2022-01-01'], $dates());
        $this->assertSame('2022-01-01', $this->day($this->map('persons')['period_from']));
    }
}
