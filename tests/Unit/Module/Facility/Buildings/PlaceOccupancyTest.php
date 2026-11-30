<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\ContractTypes;
use Shipard\Module\Facility\Buildings\OccupancyLabel;
use Shipard\Module\Facility\Buildings\PlaceOccupancy;

/**
 * Obsazenost nad smlouvami z pole: čtení uplatní filtr stejně jako SQL
 * (místa, stavy, konec smlouvy, začátek, vynechaná smlouva, neobsazující
 * typy) a zaznamená každé volání — test tak hlídá i počet dotazů.
 */
class TestablePlaceOccupancy extends PlaceOccupancy
{
    /** @var list<array<string, mixed>> smlouvy `{id, number, type, docState, date_start, date_end, places}` */
    public array $contracts = [];
    /** @var list<array<string, mixed>> filtry jednotlivých čtení */
    public array $reads = [];

    protected function fetchContractPlaces(array $filter): array
    {
        $this->reads[] = $filter;
        $rows = [];
        foreach ($this->contracts as $contract) {
            if (!in_array($contract['docState'], $filter['states'], true)
                || in_array($contract['type'], $filter['excludeTypes'], true)
                || $contract['id'] === $filter['excludeId']
                || ($contract['date_end'] !== null && $contract['date_end'] < $filter['endsFrom'])
                || ($filter['startsUntil'] !== null && $contract['date_start'] !== null && $contract['date_start'] > $filter['startsUntil'])
            ) {
                continue;
            }
            foreach ($contract['places'] as $placeId) {
                if (in_array($placeId, $filter['places'], true)) {
                    $rows[] = [
                        'place' => $placeId, 'place_name' => 'Místo ' . $placeId, 'contract' => $contract['id'],
                        'number' => $contract['number'], 'title' => 'Smlouva ' . $contract['id'],
                        'date_start' => $contract['date_start'], 'date_end' => $contract['date_end'],
                    ];
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a['date_start'], $a['contract']] <=> [$b['date_start'], $b['contract']]);
        return $rows;
    }
}

/**
 * Obsazenost míst (#174 D40–D42): která smlouva místo ke dni obsazuje,
 * překryv jen mezi obsazujícími smlouvami, jeden dotaz pro všechna místa
 * a štítek obsazenosti.
 */
class PlaceOccupancyTest extends TestCase
{
    use BuildingsConfig;

    private const TODAY = '2027-06-15';

    private function occupancy(?ContractTypes $types = null): TestablePlaceOccupancy
    {
        return new TestablePlaceOccupancy(null, $types ?? new ContractTypes($this->buildingsConfig()));
    }

    /** @param list<int> $places */
    private static function contract(
        int $id,
        array $places,
        ?string $start,
        ?string $end,
        int $state = ContractDocument::STATE_CONFIRMED,
        string $type = 'office',
    ): array {
        return [
            'id' => $id, 'number' => 'KA-' . $id, 'type' => $type, 'docState' => $state,
            'date_start' => $start, 'date_end' => $end, 'places' => $places,
        ];
    }

    /**
     * Stavy seřazené podle id místa — výsledek je v pořadí nálezů dotazu.
     *
     * @param array<int, array{current: int, nextStart: ?string}> $states
     * @return array<int, array{current: int, nextStart: ?string}>
     */
    private static function byPlace(array $states): array
    {
        ksort($states);
        return $states;
    }

    // ── stav místa ke dni (D40) ─────────────────────────────────────────────

    public function testContractValidTodayOccupiesItsPlace(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [self::contract(1, [201], '2027-01-01', '2027-12-31')];

        $this->assertSame([201 => ['current' => 1, 'nextStart' => null]], $occupancy->states([201, 202], self::TODAY));
    }

    public function testBoundaryDaysCountOnBothSides(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [201], self::TODAY, null),          // zahájení = dnes
            self::contract(2, [202], '2027-01-01', self::TODAY),  // ukončení = dnes
            self::contract(3, [203], '2027-01-01', '2027-06-14'), // skončila včera
            self::contract(4, [204], '2027-06-16', null),         // začíná zítra
        ];

        $this->assertSame(
            [
                201 => ['current' => 1, 'nextStart' => null],
                202 => ['current' => 1, 'nextStart' => null],
                204 => ['current' => 0, 'nextStart' => '2027-06-16'],
            ],
            self::byPlace($occupancy->states([201, 202, 203, 204], self::TODAY)),
        );
    }

    public function testOpenEndAndOpenStartMeanNoLimit(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [201], '2020-01-01', null), // doba neurčitá
            self::contract(2, [202], null, null),         // bez zahájení = platí
        ];

        $this->assertSame(
            [201 => ['current' => 1, 'nextStart' => null], 202 => ['current' => 1, 'nextStart' => null]],
            self::byPlace($occupancy->states([201, 202], self::TODAY)),
        );
    }

    public function testFutureContractIsTheNearestStartAndDoesNotOccupyYet(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [201], '2028-01-01', null),
            self::contract(2, [201], '2027-09-01', '2027-12-31'),
        ];

        $this->assertSame([201 => ['current' => 0, 'nextStart' => '2027-09-01']], $occupancy->states([201], self::TODAY));
    }

    public function testCurrentContractWinsOverAFutureOneButKeepsItsStart(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [201], '2027-01-01', '2027-08-31'),
            self::contract(2, [201], '2027-09-01', null),
        ];

        $this->assertSame([201 => ['current' => 1, 'nextStart' => '2027-09-01']], $occupancy->states([201], self::TODAY));
    }

    public function testOnlyConfirmedAndEditedContractsOccupy(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [201], '2027-01-01', null, ContractDocument::STATE_DRAFT),
            self::contract(2, [202], '2027-01-01', null, ContractDocument::STATE_FINISHED),
            self::contract(3, [203], '2027-01-01', null, ContractDocument::STATE_CANCELLED),
            self::contract(4, [204], '2027-01-01', null, ContractDocument::STATE_DELETED),
            self::contract(5, [205], '2027-01-01', null, ContractDocument::STATE_EDIT),
        ];

        $this->assertSame(
            [205 => ['current' => 1, 'nextStart' => null]],
            $occupancy->states([201, 202, 203, 204, 205], self::TODAY),
        );
    }

    public function testConfirmedContractPastItsEndNoLongerOccupies(): void
    {
        $occupancy = $this->occupancy();
        // V pořádku, ale s ukončením v minulosti — ještě nemusí být Ukončená.
        $occupancy->contracts = [self::contract(1, [201], '2026-01-01', '2026-12-31')];

        $this->assertSame([], $occupancy->states([201], self::TODAY));
    }

    public function testTwoValidContractsOnOnePlaceAreCounted(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [201, 202], '2027-01-01', null),
            self::contract(2, [201], '2027-03-01', null, ContractDocument::STATE_EDIT),
        ];

        $this->assertSame(
            [201 => ['current' => 2, 'nextStart' => null], 202 => ['current' => 1, 'nextStart' => null]],
            $occupancy->states([201, 202], self::TODAY),
        );
    }

    public function testVirtualOfficeDoesNotOccupyItsBuilding(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [70], '2027-01-01', null, type: 'virtualOffice'),
            self::contract(2, [70], '2027-01-01', null, type: 'virtualOffice'),
            self::contract(3, [201], '2027-01-01', null),
        ];

        $this->assertSame([201 => ['current' => 1, 'nextStart' => null]], $occupancy->states([70, 201], self::TODAY));
        $this->assertSame(['virtualOffice'], $occupancy->reads[0]['excludeTypes']);
    }

    public function testTypeOutsideTheConfigAndRunWithoutConfigOccupy(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [self::contract(1, [201], '2027-01-01', null, type: 'cellar')];
        $this->assertSame([201 => ['current' => 1, 'nextStart' => null]], $occupancy->states([201], self::TODAY));

        // Bez konfigurace se nevyřazuje žádný typ — chování fáze 1.
        $bare = $this->occupancy(new ContractTypes(null));
        $bare->contracts = [self::contract(1, [70], '2027-01-01', null, type: 'virtualOffice')];
        $this->assertSame([70 => ['current' => 1, 'nextStart' => null]], $bare->states([70], self::TODAY));
        $this->assertSame([], $bare->reads[0]['excludeTypes']);
    }

    public function testStatesOfAllPlacesComeFromOneQuery(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [self::contract(1, [201], '2027-01-01', null)];

        $occupancy->states([201, 202, 202, 203, 204], self::TODAY);

        $this->assertCount(1, $occupancy->reads, 'jeden dotaz pro všechna místa');
        $this->assertSame(
            [
                'places' => [201, 202, 203, 204], 'states' => ContractDocument::VALID_STATES,
                'excludeTypes' => ['virtualOffice'], 'endsFrom' => self::TODAY, 'startsUntil' => null, 'excludeId' => null,
            ],
            $occupancy->reads[0],
        );

        $this->assertSame([], $occupancy->states([], self::TODAY));
        $this->assertCount(1, $occupancy->reads, 'bez míst se nečte nic');
    }

    // ── překryv (D41) ───────────────────────────────────────────────────────

    public function testOverlapsReturnOccupyingContractsInTheGivenPeriodOldestFirst(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [201], '2027-04-01', null),
            self::contract(2, [201], '2027-01-01', '2027-03-31'),
            self::contract(3, [201], '2026-01-01', '2026-12-31'),                     // skončila před obdobím
            self::contract(4, [201], '2028-01-01', null),                             // začíná po období
            self::contract(5, [201], '2027-01-01', null),                             // kontrolovaná smlouva
            self::contract(6, [201], '2027-01-01', null, type: 'virtualOffice'),      // neobsazuje
            self::contract(7, [201], '2027-01-01', null, ContractDocument::STATE_DRAFT),
            self::contract(8, [202], '2027-01-01', null),                             // jiné místo
        ];

        $overlaps = $occupancy->overlaps([201], '2027-02-01', '2027-12-31', 5);

        $this->assertSame([2, 1], array_column($overlaps, 'contract'));
        $this->assertSame(
            [
                'place' => 201, 'place_name' => 'Místo 201', 'contract' => 2, 'number' => 'KA-2',
                'title' => 'Smlouva 2', 'date_start' => '2027-01-01', 'date_end' => '2027-03-31',
            ],
            $overlaps[0],
        );
        $this->assertSame('2027-12-31', $occupancy->reads[0]['startsUntil']);
        $this->assertSame(5, $occupancy->reads[0]['excludeId']);
    }

    public function testOpenEndedPeriodOverlapsEverythingThatHasNotEndedBeforeIt(): void
    {
        $occupancy = $this->occupancy();
        $occupancy->contracts = [
            self::contract(1, [201], '2030-01-01', null),
            self::contract(2, [201], '2026-01-01', '2026-12-31'),
        ];

        $this->assertSame([1], array_column($occupancy->overlaps([201], '2027-01-01', null, null), 'contract'));
    }

    // ── dotaz ───────────────────────────────────────────────────────────────

    public function testQueryCarriesEveryConditionAndNoCurrentDateFunction(): void
    {
        [$sql, $args] = PlaceOccupancy::query([
            'places' => [201, 202], 'states' => ContractDocument::VALID_STATES, 'excludeTypes' => ['virtualOffice'],
            'endsFrom' => '2027-02-01', 'startsUntil' => '2027-12-31', 'excludeId' => 5,
        ]);

        $this->assertStringContainsString('[cp].[place] IN %in AND [c].[docState] IN %in', $sql);
        $this->assertStringContainsString('([c].[date_end] IS NULL OR [c].[date_end] >= %d)', $sql);
        $this->assertStringContainsString('([c].[date_start] IS NULL OR [c].[date_start] <= %d)', $sql);
        $this->assertStringContainsString('[c].[id] <> %i', $sql);
        $this->assertStringContainsString('([c].[type] IS NULL OR [c].[type] NOT IN %in)', $sql);
        $this->assertStringEndsWith('ORDER BY [c].[date_start], [c].[id]', $sql);
        $this->assertStringNotContainsStringIgnoringCase('CURDATE', $sql);
        $this->assertStringNotContainsStringIgnoringCase('NOW(', $sql);
        $this->assertSame([[201, 202], ContractDocument::VALID_STATES, '2027-02-01', '2027-12-31', 5, ['virtualOffice']], $args);
    }

    public function testQueryForStatesHasOnlyTheBaseConditions(): void
    {
        [$sql, $args] = PlaceOccupancy::query([
            'places' => [201], 'states' => ContractDocument::VALID_STATES, 'excludeTypes' => [],
            'endsFrom' => self::TODAY, 'startsUntil' => null, 'excludeId' => null,
        ]);

        $this->assertStringNotContainsString('[c].[date_start] <=', $sql);
        $this->assertStringNotContainsString('<> %i', $sql);
        $this->assertStringNotContainsString('NOT IN', $sql, 'bez neobsazujících typů se typ nefiltruje');
        $this->assertSame([[201], ContractDocument::VALID_STATES, self::TODAY], $args);
    }

    public function testWithoutConnectionThereIsNothingToRead(): void
    {
        $occupancy = new PlaceOccupancy(null, new ContractTypes(null));

        $this->assertSame([], $occupancy->states([201], self::TODAY));
        $this->assertSame([], $occupancy->overlaps([201], self::TODAY, null, null));
    }

    // ── štítek (D42) ────────────────────────────────────────────────────────

    public function testLabelOfOneTwoAndFutureContracts(): void
    {
        $config = $this->buildingsConfig([
            'facility.buildings.viewerLabels' => self::czech('facility/buildings/config/viewerLabels.jsonc'),
        ]);

        $rented = OccupancyLabel::of(['current' => 1, 'nextStart' => '2027-09-01'], $config, 'cs');
        $this->assertSame(['text' => 'Pronajato', 'class' => 'primary'], $rented?->span());
        $this->assertSame(['label' => 'Pronajato', 'style' => 'primary'], $rented?->badge());

        $twice = OccupancyLabel::of(['current' => 2, 'nextStart' => null], $config, 'cs');
        $this->assertSame(['text' => 'Pronajato 2×', 'class' => 'warning'], $twice?->span());
        $this->assertSame(['label' => 'Pronajato 2×', 'style' => 'warning'], $twice?->badge());

        $future = OccupancyLabel::of(['current' => 0, 'nextStart' => '2027-03-01'], $config, 'cs');
        $this->assertSame(['text' => 'Pronajato od 01.03.2027', 'class' => 'muted'], $future?->span());
        $this->assertSame(['label' => 'Pronajato od 01.03.2027', 'style' => 'neutral'], $future?->badge());
    }

    public function testFreePlaceHasNoLabel(): void
    {
        $this->assertNull(OccupancyLabel::of(null, null, 'cs'));
        $this->assertNull(OccupancyLabel::of(['current' => 0, 'nextStart' => null], null, 'cs'));
    }

    public function testLabelWithoutCatalogFallsBackToEnglishWithTheRequestDateFormat(): void
    {
        $this->assertSame('Rented', OccupancyLabel::of(['current' => 1, 'nextStart' => null], null, 'en')?->text);
        $this->assertSame('Rented 3×', OccupancyLabel::of(['current' => 3, 'nextStart' => null], null, 'en')?->text);
        $this->assertSame(
            'Rented from 2027-03-01',
            OccupancyLabel::of(['current' => 0, 'nextStart' => '2027-03-01'], null, 'en')?->text,
        );
    }

    public function testEnglishFallbacksMatchTheCatalog(): void
    {
        $catalog = \Shipard\Core\Utils\JsoncParser::parseFile(self::modulesDir() . '/facility/buildings/config/viewerLabels.jsonc');

        $this->assertSame('Rented', $catalog['occupancy.rented']['name']);
        $this->assertSame('Rented from {date}', $catalog['occupancy.rentedFrom']['name']);
        $this->assertSame('Rented {count}×', $catalog['occupancy.rentedTimes']['name']);
    }
}
