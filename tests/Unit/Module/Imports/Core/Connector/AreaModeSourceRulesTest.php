<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\AreaModeProposal;
use Shipard\Module\Imports\Core\Connector\AreaModeSource;
use Shipard\Module\Imports\Core\Connector\AreaModeSourceRules;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithoutMaps;

/**
 * Pravidla návrhů způsobu oblasti od konektoru (#185 D82,
 * tasks/import-own-person-vat.md U6).
 */
class AreaModeSourceRulesTest extends TestCase
{
    /** Oblasti, pro které má konektor mapu. */
    private const MAP_AREAS = ['fiscalYears', 'costCenters'];

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 6);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 6) . '/modules']));
    }

    /** Plán doplňku: střediska jsou volitelná, fiskální roky ne. */
    private static function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig(null);
    }

    public function testProposalsOfOptionalAreasPass(): void
    {
        $plan = self::plan();
        $this->assertTrue($plan->area('costCenters')?->optional);
        $this->assertFalse($plan->area('fiscalYears')?->optional);

        $this->assertSame([], AreaModeSourceRules::violations('testSystem', [], $plan, self::MAP_AREAS));
        $this->assertSame([], AreaModeSourceRules::violations('testSystem', [
            new AreaModeProposal('costCenters', AreaMode::Source, 'Doklady se střediskem: 5.'),
        ], $plan, self::MAP_AREAS));
        // „Nepřevádí se“ mapu nepotřebuje.
        $this->assertSame([], AreaModeSourceRules::violations('testSystem', [
            new AreaModeProposal('costCenters', AreaMode::Skip, str_repeat('ž', AreaModeProposal::REASON_MAX_LENGTH)),
        ], $plan, []));
    }

    public function testViolationsNameTheConnectorAndTheArea(): void
    {
        $plan = self::plan();
        $this->assertSame(
            ["Import connector 'testSystem': areaModeProposals() must return a list"],
            AreaModeSourceRules::violations('testSystem', 'costCenters', $plan, self::MAP_AREAS),
        );
        $this->assertSame(
            ["Import connector 'testSystem': areaModeProposals() must return a list"],
            AreaModeSourceRules::violations('testSystem', ['costCenters' => new AreaModeProposal('costCenters', AreaMode::Skip, 'x')], $plan, self::MAP_AREAS),
        );
        $this->assertSame(
            [
                "Import connector 'testSystem': areaModeProposals() must return AreaModeProposal objects",
                "Import connector 'testSystem': proposed mode of the area 'fiscalYears', which is not optional",
                "Import connector 'testSystem': mode of the area 'costCenters' is proposed twice",
                "Import connector 'testSystem': proposed mode of the area 'costCenters' has no reason",
            ],
            AreaModeSourceRules::violations('testSystem', [
                ['area' => 'costCenters', 'mode' => 'skip'],
                // Oblast mimo plán zdroje dat není porušení — návrh se zahodí (D125).
                new AreaModeProposal('projects', AreaMode::Skip, 'Projekty se nepoužívají.'),
                new AreaModeProposal('fiscalYears', AreaMode::Source, 'Roky jsou potřeba vždy.'),
                new AreaModeProposal('costCenters', AreaMode::Skip, 'Bez dokladů.'),
                new AreaModeProposal('costCenters', AreaMode::Skip, "  \n"),
            ], $plan, self::MAP_AREAS),
        );
    }

    public function testModeMustBeOneTheSourceCanStandBehind(): void
    {
        $plan = self::plan();
        // „Ručně“ a „nerozhodnuto“ zdroj navrhnout neumí.
        $this->assertSame(
            [
                "Import connector 'testSystem': proposed mode 'manual' of the area 'costCenters' is neither 'source' nor 'skip'",
            ],
            AreaModeSourceRules::violations('testSystem', [new AreaModeProposal('costCenters', AreaMode::Manual, 'x')], $plan, self::MAP_AREAS),
        );
        // „Ze zdroje“ jen s mapou oblasti — jinak by návrh nešel zvolit.
        $this->assertSame(
            ["Import connector 'testSystem': proposed mode 'source' of the area 'costCenters', for which the connector has no map"],
            AreaModeSourceRules::violations('testSystem', [new AreaModeProposal('costCenters', AreaMode::Source, 'x')], $plan, ['fiscalYears']),
        );
        // Důvod se musí vejít do evidence oblastí.
        $this->assertSame(
            ["Import connector 'testSystem': reason of the proposed mode of the area 'costCenters' is longer than 250 characters"],
            AreaModeSourceRules::violations('testSystem', [
                new AreaModeProposal('costCenters', AreaMode::Skip, str_repeat('ž', AreaModeProposal::REASON_MAX_LENGTH + 1)),
            ], $plan, self::MAP_AREAS),
        );
    }

    /**
     * Oblast, do které zdroj dodává jen hodnoty navíc k výchozím datům
     * (`sourceMode: false`, D137), způsob „ze zdroje“ nemá — návrh by nešel
     * zvolit, ani když na ni konektor mapu má.
     */
    public function testSourceIsNotProposedForAnAreaWithoutTheSourceMode(): void
    {
        $plan = self::plan();
        $units = $plan->area('units');
        $this->assertTrue($units?->fromSource);
        $this->assertFalse($units?->allowsSourceMode());

        $this->assertSame(
            [
                "Import connector 'testSystem': proposed mode of the area 'units', which is not optional",
                "Import connector 'testSystem': proposed mode 'source' of the area 'units', which cannot be converted from the source",
            ],
            AreaModeSourceRules::violations(
                'testSystem',
                [new AreaModeProposal('units', AreaMode::Source, 'Zdroj má vlastní jednotky.')],
                $plan,
                [...self::MAP_AREAS, 'units'],
            ),
        );
    }

    public function testTestConnectorProposesOnlyOptionalAreasItHasMapsFor(): void
    {
        $connector = new TestSystemConnector();
        $this->assertInstanceOf(AreaModeSource::class, $connector);
        $this->assertNotInstanceOf(AreaModeSource::class, new WithoutMaps());

        $mapAreas = array_map(static fn (MapDefinition $map): string => $map->areaId(), $connector->maps());
        $this->assertContains(TestSystemConnector::MAP_COST_CENTERS, $mapAreas);
        $this->assertTrue(self::plan()->area(TestSystemConnector::MAP_COST_CENTERS)?->optional);
    }
}
