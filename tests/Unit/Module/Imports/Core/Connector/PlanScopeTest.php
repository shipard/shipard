<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\AreaModeProposal;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\PlanScope;
use Shipard\Module\Imports\Core\Maps\RefreshResult;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Co z konektoru patří do plánu zdroje dat (#185 D125): mapa a návrh
 * způsobu pro oblast, kterou plán nemá, se přeskočí a souhrn obnovy to řekne.
 */
class PlanScopeTest extends TestCase
{
    private static function plan(): ConversionPlan
    {
        return ConversionPlan::fromArray(['steps' => [[
            'id' => 'codebooks',
            'name' => 'Codebooks',
            'areas' => [
                ['id' => 'costCenters', 'name' => 'Cost centers', 'table' => 'economy_codebooks_cost_centers'],
                ['id' => 'accounts', 'name' => 'Accounts', 'table' => 'economy_accounting_accounts'],
            ],
        ]]]);
    }

    private static function connector(): ImportConnector
    {
        return new class implements ImportConnector {
            public function fiscalYears(RawSnapshotReader $raw): array
            {
                return [];
            }

            public function maps(): array
            {
                return [
                    new MapDefinition('costCenters', 'Cost centers', 'economy_codebooks_cost_centers'),
                    // Oblast kroku, který přidává modul — zdroj dat ho nemá zapnutý.
                    new MapDefinition('contractKinds', 'Contract kinds', 'facility_buildings_contract_kinds'),
                    // Mapa s oblastí jiného jména, než je její id.
                    new MapDefinition('ledger', 'Ledger', 'economy_accounting_accounts', area: 'accounts'),
                    new MapDefinition('tenants', 'Tenants', 'facility_buildings_contracts', area: 'contracts'),
                ];
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                return [];
            }
        };
    }

    public function testMapsOfAreasThePlanDoesNotHaveAreSkipped(): void
    {
        $plan = self::plan();

        $this->assertTrue(PlanScope::has($plan, 'costCenters'));
        $this->assertFalse(PlanScope::has($plan, 'contracts'));
        $this->assertSame(
            ['costCenters', 'ledger'],
            array_map(static fn (MapDefinition $map): string => $map->id, PlanScope::maps(self::connector(), $plan)),
        );
        $this->assertSame(
            [['map' => 'contractKinds', 'area' => 'contractKinds'], ['map' => 'tenants', 'area' => 'contracts']],
            PlanScope::skippedMaps(self::connector(), $plan),
        );
        // Prázdný plán (zdroj dat bez modulů oblastí) přeskočí všechno.
        $this->assertSame([], PlanScope::maps(self::connector(), ConversionPlan::empty()));
        $this->assertCount(4, PlanScope::skippedMaps(self::connector(), ConversionPlan::empty()));
    }

    public function testModeProposalsOfAreasThePlanDoesNotHaveAreDropped(): void
    {
        $kept = new AreaModeProposal('costCenters', AreaMode::Skip, 'Bez dokladů.');
        $this->assertSame([$kept], PlanScope::modeProposals([
            new AreaModeProposal('contracts', AreaMode::Skip, 'Bez smluv.'),
            $kept,
        ], self::plan()));
    }

    public function testSummaryOfARefreshNamesEverySkippedMap(): void
    {
        $result = new RefreshResult('testSystem-a', 3, null, '2026-11-29', [], 0.1, skipped: PlanScope::skippedMaps(self::connector(), self::plan()));

        // Bez katalogu anglicky — tak mluví konzole.
        $this->assertSame([
            'Skipped: map contractKinds — the plan of the data source has no area contractKinds.',
            'Skipped: map tenants — the plan of the data source has no area contracts.',
        ], $result->skippedLines(null));
        // Z katalogu v jazyce správce.
        $config = ConfigRuntimeFactory::fromItems(['imports.core.texts' => [
            'refresh.skipped' => ['name' => 'Přeskočeno: mapa {map} — oblast {area} plán zdroje dat nemá.'],
        ]]);
        $this->assertSame(
            'Přeskočeno: mapa tenants — oblast contracts plán zdroje dat nemá.',
            $result->skippedLines($config)[1],
        );
        $this->assertSame([], (new RefreshResult('testSystem-a', 3, null, '2026-11-29', [], 0.1))->skippedLines(null));
        $this->assertSame([], (new RefreshResult('testSystem-a', 3, null, '2026-11-29', [], 0.1))->toArray()['skipped']);
    }
}
