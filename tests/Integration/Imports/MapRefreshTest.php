<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Actions\RefreshMapsAction;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Command\ImportMapsRefreshCommand;
use Shipard\Module\Imports\Core\Connector\AreaModeProposal;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapKeyCollision;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\MapRefreshResult;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithAreaModes;
use Shipard\Module\Test\ImportConnector\WithBadReferences;
use Shipard\Module\Test\ImportConnector\WithOwnerAmongPersons;

/**
 * Obnova map zdroje převodu proti skutečné surové databázi (#185 task U5,
 * U6, U11): mapy a položky s návrhy všech tří druhů, rozhodnutí člověka,
 * nový snímek a změna prvního převáděného roku.
 */
class MapRefreshTest extends ImportMapsTestCase
{
    // Id map konektoru `testSystem` — literály, protože třída konektoru se
    // načítá až po registraci kořene fixtur v setUp().
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const ACC = 'accounts';
    private const FY = 'fiscalYears';
    private const MONTHS = 'economy_codebooks_fiscal_months';

    public function testRefreshCreatesMapsAndEntriesWithProposals(): void
    {
        $this->targetCostCenter('A');
        $this->targetBankAccount('X');
        $this->loadSnapshot();

        $result = $this->refresher()->refresh($this->code);

        // Bez zvoleného roku se počítá za celou historii.
        $this->assertNull($result->periodFrom);
        $this->assertSame('2026-11-29', $result->periodTo);
        $this->assertSame([self::FY, 'ownPerson', self::CC, self::BA, 'accounts', 'persons', 'itemKinds', 'items', 'places', 'numberSeries', 'vatRegistrations'], array_map(static fn ($map) => $map->mapId, $result->maps));
        $this->assertSame([4, 0, 0], [$result->maps[2]->created, $result->maps[2]->updated, $result->maps[2]->vanished]);
        $this->assertSame(3, $result->maps[3]->created);
        $this->assertSame(['proposed' => 4], $result->maps[2]->byState);
        $this->assertSame(['map' => 1, 'create' => 2, 'skip' => 1], $result->maps[2]->byAction);
        $this->assertSame(['proposed' => 1, 'unmapped' => 2], $result->maps[3]->byState);

        $map = $this->map(self::CC);
        $this->assertSame('economy_codebooks_cost_centers', $map['target_table']);
        // Oblast plánu převodu — výchozí je id mapy (#185 D66).
        $this->assertSame('costCenters', $map['area']);
        $this->assertSame('block', $map['policy']);
        $this->assertNull($map['period_from']);
        $this->assertNotNull($map['refreshed_at']);

        // Střediska smějí „založit“ navrhovat, bankovní účty ne.
        $this->assertSame([
            'A' => 'proposed/map/@A/sameCode',
            'B' => 'proposed/create/-/create',
            'C' => 'proposed/create/-/create',
            'D' => 'proposed/skip/-/unused',
        ], $this->decisions(self::CC));
        $this->assertSame([
            'X' => 'proposed/map/@X/sameCode',
            'Y' => 'unmapped/-/-/-',
            'Z' => 'unmapped/-/-/-',
        ], $this->decisions(self::BA));

        $entries = $this->entries(self::CC);
        $this->assertSame($this->prefix . 'A — Vývoj', $entries['A']['source_label']);
        $this->assertEquals(
            ['count' => 3, 'countTotal' => 3, 'amount' => 6500.0, 'firstUse' => '2022-03-10', 'lastUse' => '2024-01-15', 'lastUseTotal' => '2024-01-15'],
            $entries['A']['stats'],
        );
        $this->assertEquals(['count' => 0, 'countTotal' => 0], $entries['D']['stats']);
        $this->assertSame([1, 1, 1, 0], array_map('intval', array_column($entries, 'used_in_period')));
        $this->assertSame([1, 1, 1, 1], array_map('intval', array_column($entries, 'present')));
        $this->assertSame(['code' => $this->prefix . 'B', 'name' => 'Obchod'], $entries['B']['create_values']);
        $this->assertSame($this->prefix . 'B', $entries['B']['same_code_candidate']);
    }

    public function testSecondRefreshChangesNothingAndKeepsHumanDecisions(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);

        // Člověk rozhodl jinak než návrh: A nepřevádět, D ručně na cíl A.
        $entries = $this->entries(self::CC);
        $this->store->updateEntry((int) $entries['A']['id'], [
            'state' => 'approved', 'action' => 'skip', 'target_ref' => null, 'proposed_by' => 'user',
        ]);
        $this->store->updateEntry((int) $entries['D']['id'], [
            'state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A', 'proposed_by' => 'user',
        ]);
        // Schválený návrh heuristiky je také rozhodnutí.
        $this->store->updateEntry((int) $entries['B']['id'], ['state' => 'approved']);
        $before = $this->entries(self::CC);

        $result = $this->refresher()->refresh($this->code);

        $this->assertSame([0, 4, 0], [$result->maps[2]->created, $result->maps[2]->updated, $result->maps[2]->vanished]);
        // Nic se nezapsalo — ani čas změny.
        $this->assertEquals($before, $this->entries(self::CC));
        $this->assertSame([
            'A' => 'approved/skip/-/user',
            'B' => 'approved/create/-/create',
            'C' => 'proposed/create/-/create',
            'D' => 'approved/map/@A/user',
        ], $this->decisions(self::CC));
    }

    public function testProposalFollowsTheTargetUntilAHumanDecides(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['A']);

        // Středisko mezitím v cíli vzniklo → návrh se při obnově přepočítá.
        $this->targetCostCenter('A');
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/map/@A/sameCode', $this->decisions(self::CC)['A']);

        // Návrh AI obnova nechává být.
        $this->store->updateEntry((int) $this->entries(self::CC)['C']['id'], [
            'state' => 'proposed', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A', 'proposed_by' => 'ai', 'reason' => 'merged branch',
        ]);
        $this->refresher()->refresh($this->code);
        $entry = $this->entries(self::CC)['C'];
        $this->assertSame(['ai', 'merged branch'], [$entry['proposed_by'], $entry['reason']]);
    }

    /**
     * Schválené „stejný kód“, jehož cíl zmizel, vrací obnova k rozhodnutí
     * (#195 D153): návrh se přepočítá jako u nerozhodnuté položky a stopy
     * schválení se smažou. Cíl v archivu, ruční cíl, zamčená oblast,
     * způsob „výchozí Shipardu“ a obnova bez volby nechávají schválení být.
     */
    public function testApprovedSameCodeWithoutATargetReturnsToDecision(): void
    {
        foreach (['A', 'B', 'C'] as $letter) {
            $this->targetCostCenter($letter);
        }
        $this->targetAccount($this->account('501'));
        $this->loadSnapshot();
        $this->areaModes()->change(self::CC, AreaMode::Source, 7);
        $this->areaModes()->change(self::ACC, AreaMode::Source, 7);
        $this->refresher()->refresh($this->code);
        $decisions = new EntryDecisions($this->db, $this->targets(), null, null, $this->connectors());
        foreach (['A', 'B', 'C'] as $letter) {
            $decisions->approve($this->entries(self::CC)[$letter], $this->map(self::CC), 7);
        }
        $decisions->approve($this->entries(self::ACC)['501'], $this->map(self::ACC), 7);
        // D: ruční cíl A — zůstává i bez cíle.
        $this->store->updateEntry((int) $this->entries(self::CC)['D']['id'], [
            'state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A', 'proposed_by' => 'user',
        ]);
        $this->assertSame(
            ['A' => 'approved/map/@A/sameCode', 'B' => 'approved/map/@B/sameCode', 'C' => 'approved/map/@C/sameCode', 'D' => 'approved/map/@A/user'],
            $this->decisions(self::CC),
        );
        $this->assertSame('approved/map/@501/sameCode', str_replace($this->prefix, '', $this->decisions(self::ACC)['501']));

        // Cíl A smazaný, B v archivu (existuje), C v koši (neexistuje); účet 501 smazaný.
        $this->db->deleteWhere(self::COST_CENTERS, '[code] = %s', $this->prefix . 'A');
        $this->db->updateWhere(self::COST_CENTERS, ['docState' => 70, 'docStateMain' => 5], '[code] = %s', $this->prefix . 'B');
        $this->db->updateWhere(self::COST_CENTERS, ['docState' => 90, 'docStateMain' => 4], '[code] = %s', $this->prefix . 'C');
        $this->db->deleteWhere(self::ACCOUNTS, '[number] = %s', $this->account('501'));

        // Obnova bez volby (fáze `maps` přestavby) nechá všechno.
        $before = [$this->entries(self::CC), $this->entries(self::ACC)];
        $result = $this->refresher()->refresh($this->code, null, revertStaleSameCode: false);
        $this->assertSame([0, []], [$result->revertedSameCode(), $result->revertedLines(null)]);
        $this->assertEquals($before, [$this->entries(self::CC), $this->entries(self::ACC)]);

        // Obnova vrátí A a C k rozhodnutí: návrh „založit“ (cíl stejného kódu už není), bez stop schválení.
        $result = $this->refresher()->refresh($this->code);
        $this->assertSame(3, $result->revertedSameCode());
        $this->assertSame(['Approved “same code” entries returned to decision: 3 — their target is not in the data.'], $result->revertedLines(null));
        $this->assertSame(
            ['A' => 'proposed/create/-/create', 'B' => 'approved/map/@B/sameCode', 'C' => 'proposed/create/-/create', 'D' => 'approved/map/@A/user'],
            $this->decisions(self::CC),
        );
        $this->assertSame('proposed/create/-/create', $this->decisions(self::ACC)['501']);
        $entry = $this->entries(self::CC)['A'];
        $this->assertSame([null, null], [$entry['approved_by'], $entry['approved_at']]);
        $perMap = [];
        foreach ($result->maps as $map) {
            $perMap[$map->mapId] = $map->revertedSameCode;
        }
        $this->assertSame([self::CC => 2, self::ACC => 1], array_filter($perMap));
        $this->assertSame(3, $result->toArray()['revertedSameCode']);

        // Druhá obnova nic nezapíše.
        $before = [$this->entries(self::CC), $this->entries(self::ACC)];
        $result = $this->refresher()->refresh($this->code);
        $this->assertSame(0, $result->revertedSameCode());
        $this->assertEquals($before, [$this->entries(self::CC), $this->entries(self::ACC)]);

        // Zamčená oblast: schválení zůstává i bez cíle.
        $approveStale = fn (string $mapId, string $key, string $ref): mixed => $this->store->updateEntry((int) $this->entries($mapId)[$key]['id'], [
            'state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $ref, 'proposed_by' => 'sameCode', 'approved_by' => 7,
        ]);
        $approveStale(self::CC, 'A', $this->prefix . 'A');
        $areas = new AreaStore($this->db);
        $areas->setLocked(self::CC, true, 7);
        $this->assertSame(0, $this->refresher()->refresh($this->code)->revertedSameCode());
        $this->assertSame('approved/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $areas->setLocked(self::CC, false, 7);
        $this->assertSame(1, $this->refresher()->refresh($this->code)->revertedSameCode());
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['A']);

        // Způsob „výchozí Shipardu“: cíl stejného kódu doplní až Převést — schválení zůstává;
        // návrat ke způsobu „ze zdroje“ mapu obnoví a položku vrátí (scénář #195).
        $approveStale(self::ACC, '501', $this->account('501'));
        $this->areaModes()->change(self::ACC, AreaMode::Standard, 7);
        $this->assertSame(0, $this->refresher()->refresh($this->code)->revertedSameCode());
        $this->assertSame('approved/map/@501/sameCode', str_replace($this->prefix, '', $this->decisions(self::ACC)['501']));
        $this->areaModes()->change(self::ACC, AreaMode::Source, 7);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::ACC)['501']);
    }

    public function testNewSnapshotAddsNewValuesAndKeepsVanishedOnes(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);

        $this->loadSnapshot('converter-next.sql');
        $result = $this->refresher()->refresh($this->code);

        $this->assertSame([1, 3, 1], [$result->maps[2]->created, $result->maps[2]->updated, $result->maps[2]->vanished]);
        $entries = $this->entries(self::CC);
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], array_keys($entries));
        // Zmizelá hodnota zůstává v evidenci i se svým návrhem (D23).
        $this->assertSame(0, (int) $entries['D']['present']);
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['D']);
        $this->assertSame(1, (int) $entries['E']['present']);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['E']);
        $this->assertSame(1, $entries['E']['stats']['count']);

        // Vrátí-li se hodnota do snímku, je zase přítomná.
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $entries = $this->entries(self::CC);
        $this->assertSame([1, 0], [(int) $entries['D']['present'], (int) $entries['E']['present']]);
    }

    public function testFirstConvertedYearNarrowsTheStatistics(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['C']);

        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
        $result = $this->refresher()->refresh($this->code);

        $this->assertSame('2023-01-01', $result->periodFrom);
        $this->assertSame('2023-01-01', substr((string) $this->map(self::CC)['period_from'], 0, 10));

        // Hodnoty použité jen v roce 2022 jsou v období nepoužité (D34).
        $entries = $this->entries(self::CC);
        $this->assertSame([1, 1, 0, 0], array_map('intval', array_column($entries, 'used_in_period')));
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['C']);
        $this->assertEquals(['count' => 0, 'countTotal' => 2, 'lastUseTotal' => '2022-11-05'], $entries['C']['stats']);
        $this->assertEquals(
            ['count' => 2, 'countTotal' => 3, 'amount' => 5500.0, 'firstUse' => '2023-02-14', 'lastUse' => '2024-01-15', 'lastUseTotal' => '2024-01-15'],
            $entries['A']['stats'],
        );
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::BA)['Z']);
    }

    /**
     * Zdroj s vybraným rozsahem (#225 D6): statistika a návrhy map běží nad
     * **používaným obdobím** (`usage_from`), ne nad prvním převáděným rokem.
     */
    public function testUsagePeriodOfAScopedSourceGivesTheStatistics(): void
    {
        $this->loadSnapshot();
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2024', 'convert_from' => '2024-01-01'], '[id] = %i', $sourceId);
        $this->registry->setScope($sourceId, ['persons', 'documents']);
        $this->registry->setUsageFrom($sourceId, '2023-01-01');

        // Doklady od roku 2024, používané od roku 2023 — statistika jako s prvním rokem 2023.
        $result = $this->refresher()->refresh($this->code);
        $this->assertSame('2023-01-01', $result->periodFrom);
        $this->assertSame('2023-01-01', substr((string) $this->map(self::CC)['period_from'], 0, 10));
        $entries = $this->entries(self::CC);
        $this->assertSame([1, 1, 0, 0], array_map('intval', array_column($entries, 'used_in_period')));
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['C']);
        $this->assertEquals(['count' => 2, 'countTotal' => 3, 'amount' => 5500.0, 'firstUse' => '2023-02-14', 'lastUse' => '2024-01-15', 'lastUseTotal' => '2024-01-15'], $entries['A']['stats']);

        // Používané za celou historii: i hodnota z roku 2022 je použitá.
        $this->registry->setUsageFrom($sourceId, null);
        $result = $this->refresher()->refresh($this->code);
        $this->assertNull($result->periodFrom);
        $this->assertNull($this->map(self::CC)['period_from']);
        $this->assertSame([1, 1, 1, 0], array_map('intval', array_column($this->entries(self::CC), 'used_in_period')));
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['C']);

        // Bez dokladů v rozsahu první rok nic neřídí — období dává jen `usage_from`.
        $this->registry->setScope($sourceId, ['persons']);
        $this->registry->setUsageFrom($sourceId, '2023-01-01');
        $this->assertSame('2023-01-01', $this->refresher()->refresh($this->code)->periodFrom);
    }

    /** Závislé záznamy hodnoty (#185 etapa 3b): měsíce jdou do položky roku, neúplný rok je blokovaný. */
    public function testFiscalYearsCarryTheirMonthsAndAnIncompleteYearIsBlocked(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);

        $years = $this->entries(self::FY);
        $this->assertSame([2022, 2023, 2024], array_keys($years));

        // 2023: otevření, 12 měsíců, uzavření — v pořadí zdroje, klíčem kód měsíce.
        $months = $years['2023']['create_children'][self::MONTHS];
        $this->assertCount(14, $months);
        $this->assertSame(
            ['key' => $this->prefix . '2023-O', 'values' => ['period_type' => 0, 'date_begin' => '2023-01-01', 'date_end' => '2023-01-01']],
            $months[0],
        );
        $this->assertSame(
            ['key' => $this->prefix . '2023-11', 'values' => ['period_type' => 1, 'date_begin' => '2023-11-01', 'date_end' => '2023-11-30']],
            $months[11],
        );
        $this->assertSame($this->prefix . '2023-C', $months[13]['key']);
        $this->assertSame($this->yearName('2023'), $years['2023']['create_values']['name']);
        $this->assertNull($years['2023']['create_blocked']);

        // 2024 je prodloužený do 30. 6. 2025: 18 měsíců.
        $this->assertSame('2025-06-30', $years['2024']['create_values']['date_end']);
        $this->assertCount(20, $years['2024']['create_children'][self::MONTHS]);

        // 2022 nemá červen: založit nejde, hodnoty ani měsíce položka nenese.
        $this->assertNull($years['2022']['create_values']);
        $this->assertNull($years['2022']['create_children']);
        $this->assertSame('Měsíce roku jsou ve zdroji neúplné.', $years['2022']['create_blocked']);
        // O rocích rozhoduje první převáděný rok — bez něj návrh nemá žádný.
        $this->assertSame(['unmapped/-/-/-', 'unmapped/-/-/-'], [$this->decisions(self::FY)['2022'], $this->decisions(self::FY)['2023']]);

        // Druhá obnova nad stejným snímkem nic nezapíše.
        $this->refresher()->refresh($this->code, self::FY);
        $this->assertEquals($years, $this->entries(self::FY));

        // Nový snímek: listopad zkrácený, přibyla jeho druhá půlka, uzavření zmizelo.
        $this->loadSnapshot('converter-next.sql');
        $this->refresher()->refresh($this->code, self::FY);
        $months = array_column($this->entries(self::FY)['2023']['create_children'][self::MONTHS], 'values', 'key');
        $this->assertCount(14, $months);
        $this->assertSame('2023-11-15', $months[$this->prefix . '2023-11']['date_end']);
        $this->assertSame('2023-11-16', $months[$this->prefix . '2023-11B']['date_begin']);
        $this->assertArrayNotHasKey($this->prefix . '2023-C', $months);
    }

    /** Klíč závislého řádku je v tabulce jedinečný přes celou mapu — stane se z něj `source_ref`. */
    public function testChildKeyMustBeUniqueAcrossTheMap(): void
    {
        foreach ([
            // Dvakrát pod stejným rokem.
            ["'{p}2023-02'" => "'{$this->prefix}2023-01'"],
            // Pod dvěma roky.
            ["'{p}2024-02'" => "'{$this->prefix}2023-02'"],
        ] as $replace) {
            $this->loadSnapshot('converter.sql', $replace);
            try {
                $this->refresher()->refresh($this->code, self::FY);
                $this->fail('Obnova měla neunikátní klíč měsíce odmítnout.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString("Map 'fiscalYears':", $e->getMessage());
                $this->assertStringContainsString('is not unique', $e->getMessage());
            }
            // Odmítnutá obnova položky mapy nezaloží (transakce mapy se vrací).
            $source = $this->sourceRow($this->code);
            $map = $this->store->findMap((int) $source['id'], self::FY);
            $this->assertSame([], $map === null ? [] : $this->store->entriesOf((int) $map['id']));
        }
    }

    /**
     * Stejný klíč ve dvou mapách nad jednou cílovou tabulkou je chyba obnovy
     * a obnova nic nezapíše (#185 D93) — oblast páruje řádky cíle podle
     * původu položek své mapy a týž řádek by patřil dvěma oblastem.
     */
    public function testKeySharedByTwoMapsOverOneTableFailsTheRefresh(): void
    {
        $this->loadSnapshot();
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $colliding = new ImportConnectors([TestSystemConnector::KIND => new WithOwnerAmongPersons()]);
        $collision = [[
            'table' => self::PERSONS,
            'maps' => ['ownPerson', 'persons'],
            'keys' => [$this->prefix . 'O'],
            'total' => 1,
        ]];

        // První obnova: nevznikne žádná mapa — ani ta, které se kolize netýká.
        try {
            $this->refresher($colliding)->refresh($this->code);
            $this->fail('Obnova měla společný klíč map odmítnout.');
        } catch (MapKeyCollision $e) {
            $this->assertSame($collision, $e->collisions);
            $this->assertStringContainsString("the value {$this->prefix}O into both maps ownPerson and persons", $e->getMessage());
        }
        foreach ([self::FY, self::CC, 'ownPerson', 'persons'] as $mapId) {
            $this->assertNull($this->store->findMap($sourceId, $mapId), $mapId);
        }

        // Mapy nad různými tabulkami stejný klíč mít smějí: středisko i osoba `<prefix>A`.
        $this->refresher()->refresh($this->code);
        $this->assertArrayHasKey('A', $this->entries(self::CC));
        $this->assertSame(['A', 'B', 'C', 'D', 'LONG'], array_keys($this->entries('persons')));
        $this->assertSame(['O'], array_keys($this->entries('ownPerson')));
        $snapshot = fn (): array => array_map(
            fn (string $mapId): array => [$this->map($mapId), $this->entries($mapId)],
            [self::FY, 'ownPerson', 'persons', self::CC, self::BA],
        );
        $before = $snapshot();

        // Celá obnova s kolizí existující mapy nezmění.
        try {
            $this->refresher($colliding)->refresh($this->code);
            $this->fail('Obnova měla společný klíč map odmítnout.');
        } catch (MapKeyCollision $e) {
            $this->assertSame($collision, $e->collisions);
        }
        $this->assertEquals($before, $snapshot());

        // Obnova jedné mapy porovnává její nové klíče s uloženými položkami ostatních map.
        try {
            $this->refresher($colliding)->refresh($this->code, 'persons');
            $this->fail('Obnova mapy osob měla klíč vlastní firmy odmítnout.');
        } catch (MapKeyCollision $e) {
            $this->assertSame($collision, $e->collisions);
        }
        $this->assertEquals($before, $snapshot());

        // Položka mimo snímek se počítá také — mapa položky nemaže.
        $this->db->updateWhere(MapStore::ENTRIES, ['present' => 0], '[id] = %i', (int) $this->entries('ownPerson')['O']['id']);
        try {
            $this->refresher($colliding)->refresh($this->code, 'persons');
            $this->fail('Obnova mapy osob měla klíč zmizelé položky vlastní firmy odmítnout.');
        } catch (MapKeyCollision $e) {
            $this->assertSame($collision, $e->collisions);
        }
        // Mapa, jejíž nové klíče s uloženými položkami ostatních nekolidují, se obnoví.
        $this->refresher($colliding)->refresh($this->code, self::CC);
        $this->assertSame(['A', 'B', 'C', 'D', 'LONG'], array_keys($this->entries('persons')));
    }

    /**
     * Odkaz v hodnotě konektoru mimo `references` oblasti a objekt, který
     * odkaz není, jsou chyba obnovy (#185 D102, D104) — zápis mapy se vrátí.
     */
    public function testBadReferenceOfAConnectorFailsTheRefresh(): void
    {
        $this->loadSnapshot();
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $outside = new ImportConnectors([TestSystemConnector::KIND => new WithBadReferences(WithBadReferences::OUTSIDE)]);
        $shape = new ImportConnectors([TestSystemConnector::KIND => new WithBadReferences(WithBadReferences::SHAPE)]);
        $violation = "Map 'bankAccounts': Source value '{$this->prefix}X': column 'accounting_account' refers to the map 'costCenters'"
            . " of the area 'costCenters', which the area 'bankAccounts' does not name in references";

        // První obnova: mapa bankovních účtů nevznikne, mapy před ní ano.
        try {
            $this->refresher($outside)->refresh($this->code);
            $this->fail('Obnova měla odkaz mimo references odmítnout.');
        } catch (\LogicException $e) {
            $this->assertSame($violation, $e->getMessage());
        }
        $this->assertNull($this->store->findMap($sourceId, self::BA));
        $this->assertNotNull($this->store->findMap($sourceId, self::CC));

        $this->refresher()->refresh($this->code);
        $maps = [self::FY, 'ownPerson', self::CC, self::BA, 'accounts', 'persons', 'itemKinds', 'items', 'places', 'numberSeries', 'vatRegistrations'];
        $snapshot = fn (): array => [$this->map(self::BA), array_map(fn (string $mapId): array => $this->entries($mapId), $maps)];
        $before = $snapshot();

        foreach ([null, self::BA] as $onlyMap) {
            try {
                $this->refresher($outside)->refresh($this->code, $onlyMap);
                $this->fail('Obnova měla odkaz mimo references odmítnout.');
            } catch (\LogicException $e) {
                $this->assertSame($violation, $e->getMessage());
            }
            $this->assertEquals($before, $snapshot());

            try {
                $this->refresher($shape)->refresh($this->code, $onlyMap);
                $this->fail('Obnova měla neplatný tvar odkazu odmítnout.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("column 'accounting_account' — an array value must be a reference", $e->getMessage());
            }
            $this->assertEquals($before, $snapshot());
        }

        // Mapa, které se chyba netýká, se obnoví.
        $this->refresher($outside)->refresh($this->code, self::CC);
        $this->assertEquals($before, $snapshot());
    }

    public function testSkippedMapIsRefreshedWithoutProposals(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);

        // Politiku mění člověk; obnova ji nevrací na výchozí hodnotu konektoru.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[id] = %i', (int) $this->map(self::CC)['id']);
        $result = $this->refresher()->refresh($this->code, self::CC);

        $this->assertCount(1, $result->maps);
        $this->assertSame('skip', $this->map(self::CC)['policy']);
        $this->assertSame(['unmapped' => 4], $result->maps[0]->byState);
        $this->assertSame(['none' => 4], $result->maps[0]->byAction);
        // Statistika zůstává podkladem pro rozhodnutí.
        $this->assertSame(3, $this->entries(self::CC)['A']['stats']['count']);
    }

    /**
     * Plán zdroje dat bez jedné oblasti — tak ho vidí zdroj dat, který nemá
     * zapnutý modul s krokem (#185 D125).
     */
    private function planWithout(string $areaId): ConversionPlan
    {
        $data = ConfigLocalizer::localize(
            JsoncParser::parseFile(__DIR__ . '/../../../modules/imports/core/config/conversionPlan.jsonc'),
            'en',
        );
        foreach ($data['steps'] as &$step) {
            $step['areas'] = array_values(array_filter(
                $step['areas'] ?? [],
                static fn (array $area): bool => $area['id'] !== $areaId,
            ));
        }
        unset($step);
        return ConversionPlan::fromArray($data)
            ->visibleFor(ConversionPlan::activeModules($this->dsConfig->getDataSourceDir()));
    }

    /** Mapa konektoru pro oblast, kterou plán zdroje dat nemá, se přeskočí (#185 D125). */
    public function testMapOfAnAreaOutsideThePlanIsSkipped(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $without = $this->planWithout(self::CC);
        $whole = ConversionPlan::forDataSource(null, $this->dsConfig);
        $status = fn (ConversionPlan $plan): ConversionStatus
            => ConversionStatus::load($this->db, $this->connectors(), $this->sourceRow($this->code), $plan);

        // Mapa, která nikdy obnovená nebyla: žádný řádek mapy, žádné položky.
        $result = $this->refresher(plan: $without)->refresh($this->code);
        $this->assertSame([['map' => self::CC, 'area' => self::CC]], $result->skipped);
        $this->assertNotContains(self::CC, array_map(static fn (MapRefreshResult $map): string => $map->mapId, $result->maps));
        $this->assertContains(self::BA, array_map(static fn (MapRefreshResult $map): string => $map->mapId, $result->maps));
        $this->assertSame(
            ['Skipped: map costCenters — the plan of the data source has no area costCenters.'],
            $result->skippedLines(null),
        );
        $this->assertSame([['map' => self::CC, 'area' => self::CC]], $result->toArray()['skipped']);
        $this->assertNull($this->store->findMap($sourceId, self::CC));
        // Stav převodu mapu mimo plán nečeká — s celým plánem by chyběla.
        $this->assertTrue($status($without)->state->mapsCurrent);
        $this->assertFalse($status($whole)->state->mapsCurrent);

        // Obnova jen té mapy: není co obnovit, a není to chyba.
        $only = $this->refresher(plan: $without)->refresh($this->code, self::CC);
        $this->assertSame([], $only->maps);
        $this->assertSame([['map' => self::CC, 'area' => self::CC]], $only->skipped);
        $this->assertNull($this->store->findMap($sourceId, self::CC));
        // Obnova jiné mapy přeskočenou nezmiňuje.
        $this->assertSame([], $this->refresher(plan: $without)->refresh($this->code, self::BA)->skipped);

        // Modul zapnutý: mapa se obnoví a člověk rozhodne.
        $this->assertSame([], $this->refresher(plan: $whole)->refresh($this->code)->skipped);
        $this->assertCount(4, $this->entries(self::CC));
        $pendingWhole = $status($whole)->state->pending();
        $this->assertGreaterThan($status($without)->state->pending(), $pendingWhole);

        // Modul vypnutý: uložené položky se nemažou ani nemění.
        $before = [$this->map(self::CC), $this->entries(self::CC)];
        $result = $this->refresher(plan: $without)->refresh($this->code);
        $this->assertSame([['map' => self::CC, 'area' => self::CC]], $result->skipped);
        $this->assertEquals($before, [$this->map(self::CC), $this->entries(self::CC)]);
        // … a k rozhodnutí se nepočítají: rozhodovat je není kde.
        $this->assertTrue($status($without)->state->mapsCurrent);
        $this->assertLessThan($pendingWhole, $status($without)->state->pending());
    }

    /** Souhrn obnovy přeskočenou mapu vypíše v konzoli i v odpovědi akce (#185 D125). */
    public function testSummaryOfTheRefreshNamesTheSkippedMap(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $refresher = $this->refresher(plan: $this->planWithout(self::CC));
        $command = new class ($refresher, $this->dsConfig, $this->db) extends ImportMapsRefreshCommand {
            public function __construct(private readonly MapRefresher $refresher, mixed ...$args)
            {
                parent::__construct(...$args);
            }

            protected function createRefresher(\Shipard\Core\Config\DataSourceConfig $config, \Shipard\Core\Database\DataSourceConnection $db): MapRefresher
            {
                return $this->refresher;
            }

            protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
            {
            }
        };

        [$exit, $display] = $this->runCommand($command, ['code' => $this->code->code()]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Skipped: map costCenters — the plan of the data source has no area costCenters.', $display);
        $this->assertStringNotContainsString('costCenters →', $display);

        [$exit, $display] = $this->runCommand($command, ['code' => $this->code->code(), '--map' => self::CC, '--json' => true]);
        $this->assertSame(0, $exit, $display);
        $data = json_decode($display, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([], $data['maps']);
        $this->assertSame([['map' => self::CC, 'area' => self::CC]], $data['skipped']);

        // Odpověď akce jazykem správce.
        $plan = $this->planWithout(self::CC);
        $action = new class ($this->connectors(), $plan) extends RefreshMapsAction {
            public function __construct(private readonly ImportConnectors $registry, private readonly ConversionPlan $scoped)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->registry;
            }

            protected function plan(RecordActionContext $context): ConversionPlan
            {
                return $this->scoped;
            }
        };
        $context = new RecordActionContext(
            RawRegistry::SOURCES,
            $this->db,
            ConfigRuntime::load($this->realDsPath, 'cs'),
            $this->dsConfig,
            'cs',
            userId: 1,
            isAdmin: true,
            tables: $this->tables,
        );
        $record = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($record);
        $message = $action->execute(RawRegistry::SOURCES, $record, new RecordActionInput([]), $context)->message;
        $this->assertStringStartsWith('Obnoveno map: ', $message);
        $this->assertStringEndsWith('Přeskočeno: mapa costCenters — oblast costCenters plán zdroje dat nemá.', $message);
    }

    /** Návrh způsobu pro oblast mimo plán zdroje dat se zahodí a řádek oblasti nemění (#185 D125). */
    public function testModeProposalOfAnAreaOutsideThePlanIsDropped(): void
    {
        $this->loadSnapshot();
        $areas = new AreaStore($this->db);
        $proposed = static function () use ($areas): array {
            $row = $areas->row(self::CC);
            return [$row['proposed_mode'] ?? null, $row['proposed_reason'] ?? null];
        };
        $connectors = new ImportConnectors([TestSystemConnector::KIND => new WithAreaModes([
            new AreaModeProposal(self::CC, AreaMode::Skip, 'Doklady se střediskem: 0.'),
        ])]);

        // Modul zapnutý: návrh se uloží.
        $result = $this->refresher($connectors)->refresh($this->code);
        $this->assertSame(1, $result->areaModeProposals);
        $this->assertSame(['skip', 'Doklady se střediskem: 0.'], $proposed());

        // Modul vypnutý: návrh se zahodí, řádek oblasti si ten dřívější nechává.
        $result = $this->refresher($connectors, $this->planWithout(self::CC))->refresh($this->code);
        $this->assertSame(0, $result->areaModeProposals);
        $this->assertSame(['skip', 'Doklady se střediskem: 0.'], $proposed());
    }

    public function testRefreshNeedsAnActiveSnapshotAConnectorAndAKnownMap(): void
    {
        try {
            $this->refresher()->refresh($this->code);
            $this->fail('zdroj bez snímku');
        } catch (RawSnapshotUnavailable $e) {
            $this->assertStringContainsString('raw-load', $e->getMessage());
        }

        $this->loadSnapshot();
        try {
            $this->refresher(new ImportConnectors())->refresh($this->code);
            $this->fail('zdroj bez konektoru');
        } catch (ConnectorMissing $e) {
            $this->assertStringContainsString("'testSystem' has no connector", $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("has no map 'projects'");
        $this->refresher()->refresh($this->code, 'projects');
    }

    public function testCommandPrintsTheResultAsJsonAndText(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $refresher = $this->refresher();
        $command = fn (): ImportMapsRefreshCommand => new class ($refresher, $this->dsConfig, $this->db) extends ImportMapsRefreshCommand {
            public function __construct(private readonly MapRefresher $refresher, mixed ...$args)
            {
                parent::__construct(...$args);
            }

            protected function createRefresher(\Shipard\Core\Config\DataSourceConfig $config, \Shipard\Core\Database\DataSourceConnection $db): MapRefresher
            {
                return $this->refresher;
            }

            protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
            {
            }
        };

        [$exit, $display] = $this->runCommand($command(), ['code' => $this->code->code(), '--json' => true]);
        $this->assertSame(0, $exit, $display);
        $data = json_decode($display, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->code->code(), $data['source']);
        $this->assertSame(['from' => null, 'to' => '2026-11-29'], $data['period']);
        $this->assertSame(
            ['map' => self::CC, 'targetTable' => 'economy_codebooks_cost_centers', 'policy' => 'block', 'entries' => 4, 'new' => 4, 'updated' => 0, 'vanished' => 0],
            array_slice($data['maps'][2], 0, 7),
        );

        [$exit, $display] = $this->runCommand($command(), ['code' => $this->code->code(), '--map' => self::BA]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('bankAccounts → economy_codebooks_bank_accounts [block]: 3 entries (new 0, updated 3, vanished 0)', $display);
        $this->assertStringNotContainsString('costCenters', $display);

        [$exit, $display] = $this->runCommand($command(), ['code' => 'testSystem-missing']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Error:', $display);
    }
}
