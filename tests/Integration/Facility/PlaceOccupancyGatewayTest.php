<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Facility;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\ContractKindDocument;
use Shipard\Module\Facility\Buildings\ContractTypes;
use Shipard\Module\Facility\Buildings\PlaceContractsDetailExtension;
use Shipard\Module\Facility\Buildings\PlaceOccupancy;
use Shipard\Module\Facility\Buildings\PlaceOccupancyRowDecorator;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Obsazenost míst nad skutečnou databází (#174 D40, D41) — unit test
 * (`PlaceOccupancyTest`) hlídá pravidla nad smlouvami z pole, tady se
 * ověřuje, že je stejně vykládá i dotaz: stavy, hranice dat, prázdné
 * ukončení a zahájení, neobsazující typ podle sloupce `type` smlouvy
 * a vynechaná smlouva u překryvu. Stejně tak rozšíření detailu místa
 * a dekorátor řádku (D42, D43) nad skutečnými tabulkami a konfigurací.
 */
class PlaceOccupancyGatewayTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-OCC';
    private const CODE = 'ITO';
    private const TODAY = '2027-06-15';

    private PlaceOccupancy $occupancy;
    private int $kindId;
    /** @var array<string, int> jméno místa → id */
    private array $places = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[ContractDocument::TABLE])) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk facility.buildings.');
        }
        if (!$this->dsConfig->isFree()) {
            $this->markTestSkipped('Test zapisuje a maže smlouvy — jen nad zdrojem dat s třídou `free`.');
        }
        $roomKind = $this->db->fetchSingle('SELECT [id] FROM [base_places_kinds] WHERE [type] = %s AND [docState] = 40 LIMIT 1', 'room');
        if ($roomKind === null) {
            $this->markTestSkipped('Zdroj dat nemá druh místa typu místnost.');
        }

        $this->purge();

        $this->kindId = $this->db->insertRow(ContractKindDocument::TABLE, [
            'name' => self::PREFIX . ' druh', 'type' => 'office', 'number_code' => self::CODE,
            'number_pattern' => '%C-%Y-%4', 'reset_scope' => 'yearly', 'docState' => 40, 'docStateMain' => 3,
        ]);
        foreach (['valid', 'boundary', 'ended', 'future', 'states', 'twice', 'virtual', 'free'] as $pos => $name) {
            $this->places[$name] = $this->db->insertRow('base_places_places', [
                'name' => self::PREFIX . ' ' . $name, 'kind' => (int) $roomKind, 'order_pos' => $pos,
                'docState' => 40, 'docStateMain' => 3,
            ]);
        }

        $this->occupancy = new PlaceOccupancy(
            $this->db->getDibiConnection(),
            new ContractTypes(ConfigRuntime::load($this->realDsPath, 'cs')),
        );
    }

    protected function onTearDown(): void
    {
        if (isset($this->tables[ContractDocument::TABLE]) && $this->dsConfig->isFree()) {
            $this->purge();
        }
    }

    /** Smaže vše, co test založil (i zbytky po spadlém běhu). */
    private function purge(): void
    {
        $dibi = $this->db->getDibiConnection();
        $kinds = $dibi->fetchPairs('SELECT [id], [id] FROM [' . ContractKindDocument::TABLE . '] WHERE [number_code] = %s', self::CODE);
        if ($kinds !== []) {
            $contracts = $dibi->fetchPairs('SELECT [id], [id] FROM [' . ContractDocument::TABLE . '] WHERE [kind] IN %in', $kinds);
            if ($contracts !== []) {
                $dibi->query('DELETE FROM [' . ContractDocument::PLACES_TABLE . '] WHERE [contract] IN %in', $contracts);
                $dibi->query('DELETE FROM [' . ContractDocument::TABLE . '] WHERE [id] IN %in', $contracts);
            }
            $dibi->query('DELETE FROM [' . ContractKindDocument::TABLE . '] WHERE [id] IN %in', $kinds);
        }
        $dibi->query('DELETE FROM [base_places_places] WHERE [name] LIKE %like~', self::PREFIX . ' ');
    }

    /**
     * Smlouva rovnou v daném stavu, mimo dokument — test hlídá čtení.
     *
     * @param list<string> $places jména míst
     */
    private function contract(array $places, ?string $start, ?string $end, int $state = 40, string $type = 'office'): int
    {
        $id = $this->db->insertRow(ContractDocument::TABLE, [
            'kind' => $this->kindId, 'type' => $type, 'title' => self::PREFIX . ' smlouva',
            'date_start' => $start, 'date_end' => $end, 'docState' => $state, 'docStateMain' => 3,
        ]);
        foreach ($places as $pos => $name) {
            $this->db->insertRow(ContractDocument::PLACES_TABLE, [
                'contract' => $id, 'place' => $this->places[$name], 'order_pos' => $pos,
            ]);
        }
        return $id;
    }

    public function testStatesFollowTheSameRulesAsTheUnitTest(): void
    {
        $this->contract(['valid'], '2027-01-01', null);                   // doba neurčitá
        $this->contract(['boundary'], self::TODAY, self::TODAY);          // jediný den = dnes
        $this->contract(['ended'], '2026-01-01', '2027-06-14');           // V pořádku, skončila včera
        $this->contract(['future'], '2028-01-01', null);
        $this->contract(['future'], '2027-09-01', '2027-12-31');          // nejbližší budoucí
        $this->contract(['states'], '2027-01-01', null, 10);              // koncept
        $this->contract(['states'], '2027-01-01', null, 70);              // ukončená
        $this->contract(['states'], '2027-01-01', null, 30);              // zrušená
        $this->contract(['states'], '2027-01-01', null, 90);              // smazaná
        $this->contract(['twice'], null, null);                           // bez zahájení
        $this->contract(['twice'], '2027-03-01', null, 80);               // v opravě
        $this->contract(['virtual'], '2027-01-01', null, 40, 'virtualOffice');
        $this->contract(['virtual'], '2027-01-01', null, 40, 'virtualOffice');

        $states = $this->occupancy->states(array_values($this->places), self::TODAY);
        $byName = [];
        foreach ($this->places as $name => $id) {
            if (isset($states[$id])) {
                $byName[$name] = $states[$id];
            }
        }

        $this->assertSame(
            [
                'valid'    => ['current' => 1, 'nextStart' => null],
                'boundary' => ['current' => 1, 'nextStart' => null],
                'future'   => ['current' => 0, 'nextStart' => '2027-09-01'],
                'twice'    => ['current' => 2, 'nextStart' => null],
            ],
            $byName,
            'ended, states, virtual a free místa obsazená nejsou',
        );
    }

    public function testOverlapsSkipTheContractItselfAndNonOccupyingContracts(): void
    {
        $self = $this->contract(['valid'], '2027-01-01', null);
        $other = $this->contract(['valid'], '2027-04-01', '2027-12-31');
        $this->contract(['valid'], '2026-01-01', '2026-12-31');           // skončila před obdobím
        $this->contract(['valid'], '2027-01-01', null, 40, 'virtualOffice');
        $this->contract(['valid'], '2027-01-01', null, 10);

        $overlaps = $this->occupancy->overlaps([$this->places['valid']], '2027-01-01', null, $self);

        $this->assertSame([$other], array_column($overlaps, 'contract'));
        $this->assertSame(self::PREFIX . ' valid', $overlaps[0]['place_name']);
        $this->assertSame('2027-04-01', $overlaps[0]['date_start']);
        $this->assertSame('2027-12-31', $overlaps[0]['date_end']);

        // Období, které končí před zahájením druhé smlouvy, se s ní neprotne.
        $this->assertSame([], $this->occupancy->overlaps([$this->places['valid']], '2027-01-01', '2027-03-31', $self));
    }

    public function testDetailExtensionAndRowDecoratorReadTheRealTables(): void
    {
        // Doba neurčitá od roku 2020 — platí dnes, ať je „dnes“ kdykoli.
        $rented = $this->contract(['valid'], '2020-01-01', null);
        $this->contract(['valid'], '2020-01-01', null, 90);               // smazaná v záložce není
        $this->contract(['virtual'], '2020-01-01', null, 40, 'virtualOffice');

        $context = new ModuleExtensionContext(
            'base_places_places',
            $this->db,
            ConfigRuntime::load($this->realDsPath, 'cs'),
            $this->dsConfig,
            'cs',
        );

        $extension = new PlaceContractsDetailExtension();
        $tabs = $extension->tabs('base_places_places', ['id' => $this->places['valid']], $context);
        $this->assertCount(1, $tabs);
        $this->assertSame('Smlouvy', $tabs[0]['label']);
        $this->assertSame([$rented], array_map(
            static fn (array $row): int => $row['_action']['target']['recordId'],
            $tabs[0]['content']['rows'],
        ));
        $this->assertSame('od 01.01.2020', $tabs[0]['content']['rows'][0]['validity']);
        $this->assertSame('V pořádku', $tabs[0]['content']['rows'][0]['state']);
        $this->assertSame([], $extension->tabs('base_places_places', ['id' => $this->places['free']], $context));
        $this->assertCount(1, $extension->tabs('base_places_places', ['id' => $this->places['virtual']], $context), 'virtuální kancelář v seznamu smluv je');

        $this->assertSame(
            [['label' => 'Pronajato', 'style' => 'primary']],
            $extension->badges('base_places_places', ['id' => $this->places['valid']], $context),
        );
        $this->assertSame([], $extension->badges('base_places_places', ['id' => $this->places['virtual']], $context));

        $rawRows = array_map(static fn (int $id): array => ['id' => $id], array_values($this->places));
        $this->assertSame(
            [$this->places['valid'] => [['text' => 'Pronajato', 'class' => 'primary']]],
            new PlaceOccupancyRowDecorator()->decorate('base_places_places', $rawRows, $context),
        );
    }
}
