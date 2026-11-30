<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Module\Base\Places\PlaceTree;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\ContractTypes;
use Shipard\Module\Facility\Buildings\ContractValidity;
use Shipard\Module\Facility\Buildings\PlaceContractsDetailExtension;
use Shipard\Module\Facility\Buildings\PlaceOccupancy;
use Shipard\Module\Facility\Buildings\PlaceOccupancyRowDecorator;

/**
 * Napojení Budov na Místa (#174 D42, D43): štítek obsazenosti v řádku
 * stromu a seznamu míst (dekorátor, jeden dotaz na odpověď) a v hlavičce
 * detailu, záložka Smlouvy se smlouvami podstromu — sloupec Místo jen
 * u místa s podřízenými, pořadí skupin, ztlumené ukončené, smazaná chybí.
 *
 * Strom: budova 1 → podlaží 10 → kanceláře 201 a 202; samostatný sklad 300.
 */
class PlaceContractsTest extends TestCase
{
    use BuildingsConfig;

    private const TABLE = 'base_places_places';
    private const TODAY = '2027-06-15';

    private const PLACES = [
        ['id' => 1, 'parent' => null, 'name' => 'Budova A', 'short_name' => 'A', 'order_pos' => 1, 'docState' => 40],
        ['id' => 10, 'parent' => 1, 'name' => '2. nadzemní podlaží', 'short_name' => '2. NP', 'order_pos' => 1, 'docState' => 40],
        ['id' => 201, 'parent' => 10, 'name' => 'Kancelář 201', 'short_name' => '201', 'order_pos' => 1, 'docState' => 40],
        ['id' => 202, 'parent' => 10, 'name' => 'Kancelář 202', 'short_name' => '', 'order_pos' => 2, 'docState' => 40],
        ['id' => 300, 'parent' => null, 'name' => 'Sklad', 'short_name' => '', 'order_pos' => 2, 'docState' => 40],
    ];

    private function context(string $language = 'cs'): ModuleExtensionContext
    {
        return new ModuleExtensionContext(
            self::TABLE,
            $this->createMock(DataSourceConnection::class),
            $this->buildingsConfig([
                'facility.buildings.viewerLabels' => self::czech('facility/buildings/config/viewerLabels.jsonc'),
                'facility.buildings.docStates' => self::czech('facility/buildings/config/docStates.jsonc'),
                'core.system.viewerDetailLabels' => self::czech('core/system/config/viewerDetailLabels.jsonc'),
            ]),
            null,
            $language,
        );
    }

    /** @param list<int> $places */
    private static function contract(
        int $id,
        ?string $number,
        array $places,
        ?string $start,
        ?string $end,
        int $state = ContractDocument::STATE_CONFIRMED,
        string $type = 'office',
        string $tenant = 'Nájemce s.r.o.',
    ): array {
        return [
            'id' => $id, 'number' => $number, 'title' => 'Smlouva ' . $id, 'type' => $type, 'docState' => $state,
            'date_start' => $start, 'date_end' => $end, 'places' => $places, 'customer_name' => $tenant,
        ];
    }

    /** @param list<array<string, mixed>> $contracts */
    private function occupancyOf(array $contracts): TestablePlaceOccupancy
    {
        $occupancy = new TestablePlaceOccupancy(null, new ContractTypes($this->buildingsConfig()));
        $occupancy->contracts = $contracts;
        return $occupancy;
    }

    /**
     * Rozšíření detailu nad smlouvami z pole: čtení vazeb uplatní totéž co
     * dotaz (místa podstromu, bez smazaných, pořadí smlouva → vazba).
     *
     * @param list<array<string, mixed>> $contracts
     */
    private function extension(array $contracts): PlaceContractsDetailExtension
    {
        return new class($contracts, $this->occupancyOf($contracts), self::PLACES, self::TODAY) extends PlaceContractsDetailExtension {
            /** @var list<list<int>> místa jednotlivých čtení */
            public array $reads = [];

            public function __construct(
                private readonly array $contracts,
                public readonly TestablePlaceOccupancy $occupancy,
                private readonly array $places,
                private readonly string $today,
            ) {
            }

            protected function loadContractPlaces(array $placeIds, ModuleExtensionContext $context): array
            {
                $this->reads[] = $placeIds;
                $rows = [];
                foreach ($this->contracts as $contract) {
                    if ($contract['docState'] === ContractDocument::STATE_DELETED) {
                        continue;
                    }
                    foreach ($contract['places'] as $placeId) {
                        if (in_array($placeId, $placeIds, true)) {
                            $rows[] = array_diff_key($contract, ['places' => true, 'type' => true]) + ['place' => $placeId];
                        }
                    }
                }
                usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
                return $rows;
            }

            protected function placeTree(ModuleExtensionContext $context): PlaceTree
            {
                return new class($this->places) extends PlaceTree {
                    public function __construct(private readonly array $rows)
                    {
                        parent::__construct(null);
                    }

                    protected function loadAll(): array
                    {
                        return $this->rows;
                    }
                };
            }

            protected function occupancy(ModuleExtensionContext $context): PlaceOccupancy
            {
                return $this->occupancy;
            }

            protected function today(): string
            {
                return $this->today;
            }
        };
    }

    /** @param list<array<string, mixed>> $contracts */
    private function decorator(array $contracts): PlaceOccupancyRowDecorator
    {
        return new class($this->occupancyOf($contracts), self::TODAY) extends PlaceOccupancyRowDecorator {
            public function __construct(public readonly TestablePlaceOccupancy $occupancy, private readonly string $today)
            {
            }

            protected function occupancy(ModuleExtensionContext $context): PlaceOccupancy
            {
                return $this->occupancy;
            }

            protected function today(): string
            {
                return $this->today;
            }
        };
    }

    // ── záložka Smlouvy (D43) ───────────────────────────────────────────────

    public function testPlaceWithoutContractsHasNoTab(): void
    {
        $extension = $this->extension([
            self::contract(1, 'KA-2027-0001', [201], '2027-01-01', null),
            self::contract(2, 'KA-2027-0002', [300], '2027-01-01', null, ContractDocument::STATE_DELETED),
        ]);

        $this->assertSame([], $extension->tabs(self::TABLE, ['id' => 202], $this->context()));
        $this->assertSame([], $extension->tabs(self::TABLE, ['id' => 300], $this->context()), 'smazaná smlouva se nepočítá');
        $this->assertSame([], $extension->tabs(self::TABLE, [], $this->context()));
    }

    public function testLeafPlaceShowsItsContractsWithoutThePlaceColumn(): void
    {
        $extension = $this->extension([
            self::contract(7, 'KA-2027-0001', [201, 202], '2027-01-01', '2027-12-31'),
            self::contract(8, 'KA-2027-0002', [202], '2027-01-01', null),
        ]);

        $tabs = $extension->tabs(self::TABLE, ['id' => 201], $this->context());

        $this->assertCount(1, $tabs);
        $this->assertSame('contracts', $tabs[0]['id']);
        $this->assertSame('Smlouvy', $tabs[0]['label']);
        $this->assertSame('table', $tabs[0]['content']['type']);
        $this->assertSame(
            [
                ['id' => 'number', 'label' => 'Číslo', 'link' => true],
                ['id' => 'title', 'label' => 'Název', 'link' => true],
                ['id' => 'tenant', 'label' => 'Nájemce'],
                ['id' => 'validity', 'label' => 'Platnost'],
                ['id' => 'state', 'label' => 'Stav'],
            ],
            $tabs[0]['content']['columns'],
        );
        $this->assertSame(
            [[
                'number' => 'KA-2027-0001', 'title' => 'Smlouva 7', 'tenant' => 'Nájemce s.r.o.',
                'validity' => '01.01.2027 – 31.12.2027', 'state' => 'V pořádku',
                '_action' => [
                    'id' => 'openContract', 'kind' => 'open_detail',
                    'target' => ['viewerId' => 'facility.buildings.contracts', 'recordId' => 7],
                ],
            ]],
            $tabs[0]['content']['rows'],
        );
        $this->assertSame([[201]], $extension->reads, 'jeden dotaz na smlouvy místa');
    }

    public function testBuildingShowsContractsOfTheWholeSubtreeWithTheirPlaces(): void
    {
        $extension = $this->extension([
            self::contract(7, 'KA-2027-0001', [202, 201], '2027-01-01', null),
            self::contract(8, 'VK-2027-0001', [1], '2027-02-01', null, type: 'virtualOffice'),
            self::contract(9, 'SK-2027-0001', [300], '2027-01-01', null),
        ]);

        $tabs = $extension->tabs(self::TABLE, ['id' => 1], $this->context());
        $content = $tabs[0]['content'];

        $this->assertSame(['number', 'title', 'tenant', 'place', 'validity', 'state'], array_column($content['columns'], 'id'));
        $this->assertSame('Místo', $content['columns'][3]['label']);
        $this->assertSame(['KA-2027-0001', 'VK-2027-0001'], array_column($content['rows'], 'number'), 'sklad mimo podstrom chybí');
        $this->assertSame(
            ['Kancelář 202, 201', 'A'],
            array_column($content['rows'], 'place'),
            'místa smlouvy uvnitř podstromu v pořadí vazby, zkráceným názvem; virtuální kancelář v seznamu je',
        );
        $this->assertSame([[1, 10, 201, 202]], $extension->reads, 'jeden dotaz pro celý podstrom');
    }

    public function testFloorShowsOnlyThePlacesOfTheContractInsideItsSubtree(): void
    {
        $extension = $this->extension([self::contract(7, 'OS-2027-0001', [201, 300], '2027-01-01', null)]);

        $rows = $extension->tabs(self::TABLE, ['id' => 10], $this->context())[0]['content']['rows'];

        $this->assertSame(['201'], array_column($rows, 'place'), 'sklad smlouvy pod podlaží nepatří');
    }

    public function testContractsAreGroupedCurrentFutureDraftsAndPastMuted(): void
    {
        $extension = $this->extension([
            self::contract(1, 'KA-2026-0001', [201], '2026-01-01', '2026-12-31', ContractDocument::STATE_FINISHED),
            self::contract(2, null, [201], '2027-08-01', null, ContractDocument::STATE_DRAFT),
            self::contract(3, 'KA-2027-0003', [201], '2027-09-01', null),
            self::contract(4, 'KA-2027-0002', [201], '2027-03-01', null, ContractDocument::STATE_EDIT),
            self::contract(5, 'KA-2027-0001', [201], '2027-01-01', self::TODAY),
            self::contract(6, 'KA-2025-0001', [201], '2025-01-01', '2027-06-14'),                 // V pořádku, už skončila
            self::contract(7, 'KA-2027-0009', [201], '2027-02-01', null, ContractDocument::STATE_CANCELLED),
            self::contract(8, 'KA-2027-0008', [201], '2027-01-01', null, ContractDocument::STATE_DELETED),
            self::contract(9, 'KA-2027-0004', [201], '2027-06-16', null),                         // začíná zítra
        ]);

        $rows = $extension->tabs(self::TABLE, ['id' => 201], $this->context())[0]['content']['rows'];

        $this->assertSame(
            [
                'KA-2027-0001',                 // platné dnes: zahájení, pak číslo
                'KA-2027-0002',
                'KA-2027-0004',                 // budoucí
                'KA-2027-0003',
                '',                             // koncept bez čísla
                'KA-2025-0001',                 // ostatní
                'KA-2026-0001',
                'KA-2027-0009',
            ],
            array_column($rows, 'number'),
        );
        $this->assertSame(
            [false, false, false, false, false, true, true, true],
            array_map(static fn (array $row): bool => ($row['_class'] ?? null) === 'muted', $rows),
            'ztlumené jsou jen ukončené, zrušené a platné s ukončením v minulosti',
        );
        $this->assertSame(
            ['V pořádku', 'V opravě', 'V pořádku', 'V pořádku', 'Koncept', 'V pořádku', 'Ukončená', 'Zrušená'],
            array_column($rows, 'state'),
            'text stavu ze sady stavů smlouvy',
        );
        $this->assertSame('od 01.08.2027', $rows[4]['validity']);
    }

    public function testContractsWithTheSameStartAreOrderedByNumber(): void
    {
        $extension = $this->extension([
            self::contract(1, 'KA-2027-0005', [201], '2027-01-01', null),
            self::contract(2, 'KA-2027-0002', [201], '2027-01-01', null),
            self::contract(3, 'KA-2027-0009', [201], null, null),
        ]);

        $rows = $extension->tabs(self::TABLE, ['id' => 201], $this->context())[0]['content']['rows'];

        $this->assertSame(['KA-2027-0009', 'KA-2027-0002', 'KA-2027-0005'], array_column($rows, 'number'));
        $this->assertSame('', $rows[0]['validity'], 'smlouva bez dat nemá text platnosti');
    }

    public function testTabInEnglishUsesIsoDatesAndEnglishFallbacks(): void
    {
        $context = new ModuleExtensionContext(self::TABLE, $this->createMock(DataSourceConnection::class), null, null, 'en');
        $extension = $this->extension([self::contract(7, 'KA-2027-0001', [201], '2027-01-01', null)]);

        $tab = $extension->tabs(self::TABLE, ['id' => 201], $context)[0];

        $this->assertSame('Contracts', $tab['label']);
        $this->assertSame(['Number', 'Title', 'Tenant', 'Validity', 'State'], array_column($tab['content']['columns'], 'label'));
        $this->assertSame('from 2027-01-01', $tab['content']['rows'][0]['validity']);
        $this->assertSame('', $tab['content']['rows'][0]['state'], 'bez konfigurace stav nemá text');
    }

    // ── štítek hlavičky detailu (D42) ───────────────────────────────────────

    public function testHeaderBadgeShowsTheOccupancyOfThePlaceItself(): void
    {
        $extension = $this->extension([
            self::contract(1, 'KA-2027-0001', [201], '2027-01-01', null),
            self::contract(2, 'KA-2027-0002', [202], '2027-09-01', null),
            self::contract(3, 'VK-2027-0001', [1], '2027-01-01', null, type: 'virtualOffice'),
            self::contract(4, 'SK-2027-0001', [300], '2027-01-01', null),
            self::contract(5, 'SK-2027-0002', [300], '2027-02-01', null, ContractDocument::STATE_EDIT),
        ]);
        $context = $this->context();

        $this->assertSame([['label' => 'Pronajato', 'style' => 'primary']], $extension->badges(self::TABLE, ['id' => 201], $context));
        $this->assertSame([['label' => 'Pronajato od 01.09.2027', 'style' => 'neutral']], $extension->badges(self::TABLE, ['id' => 202], $context));
        $this->assertSame([['label' => 'Pronajato 2×', 'style' => 'warning']], $extension->badges(self::TABLE, ['id' => 300], $context));
        $this->assertSame([], $extension->badges(self::TABLE, ['id' => 1], $context), 'virtuální kancelář budovu neobsazuje');
        $this->assertSame([], $extension->badges(self::TABLE, ['id' => 10], $context), 'obsazenost se nedědí z podřízených');
        $this->assertSame([], $extension->badges(self::TABLE, [], $context));
    }

    // ── štítek řádku (D42) ──────────────────────────────────────────────────

    public function testRowDecoratorTagsOnlyPlacesInAContractWithOneQuery(): void
    {
        $decorator = $this->decorator([
            self::contract(1, 'KA-2027-0001', [201], '2027-01-01', null),
            self::contract(2, 'KA-2027-0002', [202], '2027-09-01', null),
            self::contract(3, 'VK-2027-0001', [1], '2027-01-01', null, type: 'virtualOffice'),
            self::contract(4, 'SK-2027-0001', [300], '2027-01-01', null),
            self::contract(5, 'SK-2027-0002', [300], '2027-02-01', null),
        ]);

        // Řádky stromu, jak je vrátil viewer — včetně předků v kontextu.
        $rawRows = array_map(static fn (array $place): array => ['id' => (string) $place['id'], 'name' => $place['name']], self::PLACES);
        $spans = $decorator->decorate(self::TABLE, $rawRows, $this->context());
        ksort($spans);

        $this->assertSame(
            [
                201 => [['text' => 'Pronajato', 'class' => 'primary']],
                202 => [['text' => 'Pronajato od 01.09.2027', 'class' => 'muted']],
                300 => [['text' => 'Pronajato 2×', 'class' => 'warning']],
            ],
            $spans,
            'budova jen s virtuální kanceláří a podlaží štítek nemají',
        );
        $this->assertCount(1, $decorator->occupancy->reads, 'jeden dotaz na celou odpověď');
        $this->assertSame([1, 10, 201, 202, 300], $decorator->occupancy->reads[0]['places']);
        $this->assertSame(self::TODAY, $decorator->occupancy->reads[0]['endsFrom'], '„dnes“ jde parametrem');
    }

    public function testRowDecoratorWithoutRowsOrContractsReadsAndTagsNothing(): void
    {
        $decorator = $this->decorator([]);

        $this->assertSame([], $decorator->decorate(self::TABLE, [], $this->context()));
        $this->assertSame([], $decorator->occupancy->reads, 'prázdná odpověď se na nic neptá');
        $this->assertSame([], $decorator->decorate(self::TABLE, [['id' => 201]], $this->context()));
    }

    // ── text platnosti ──────────────────────────────────────────────────────

    public function testValidityTextIsSharedByTheContractsListAndTheTab(): void
    {
        $config = $this->context()->config;

        $this->assertSame('01.01.2027 – 31.12.2028', ContractValidity::text('2027-01-01', '2028-12-31', 'cs', $config));
        $this->assertSame('od 01.01.2027', ContractValidity::text('2027-01-01', null, 'cs', $config));
        $this->assertSame('do 31.12.2028', ContractValidity::text(null, new \DateTimeImmutable('2028-12-31'), 'cs', $config));
        $this->assertNull(ContractValidity::text(null, '', 'cs', $config));
        $this->assertSame('to 2028-12-31', ContractValidity::text(null, '2028-12-31', 'en', null));
    }
}
