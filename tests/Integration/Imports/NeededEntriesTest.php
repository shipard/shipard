<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\NeededEntries;
use Shipard\Module\Imports\Core\Maps\PendingEntries;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Které položky map převod potřebuje rozhodnout (#225 D4,
 * tasks/import-scope-rules.md U6): sloupec `need` počítá jen
 * {@see NeededEntries} z rozsahu převodu, způsobů oblastí a odkazů
 * v hodnotách položek.
 *
 * Položky fixtury: I1 (typ S), I2 (typ A, účet 501), I3 (typ X), I4 (typ A,
 * účet 518) jsou v období použité, I5 a I6 ne. Účty zdroje: 501, 518, 321,
 * 221, 395, 799.
 */
class NeededEntriesTest extends ImportMapsTestCase
{
    // Id map konektoru testu — literály: třídu fixtury zná až loader ze `setUp()`.
    private const ITEMS_MAP = 'items';
    private const KINDS_MAP = 'itemKinds';
    private const ACC = 'accounts';
    private const BA = 'bankAccounts';
    private const CC = 'costCenters';
    private const USER = 7;

    private int $sourceId;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::UNITS, self::ITEM_KINDS, self::ITEMS] as $table) {
            if (!isset($this->tables[$table])) {
                $this->markTestSkipped("Zdroj dat nemá tabulku {$table}.");
            }
        }
    }

    private function plan(): ConversionPlan
    {
        return ConversionPlan::forDataSource(null, $this->dsConfig);
    }

    private function needs(): NeededEntries
    {
        return new NeededEntries($this->db, $this->plan());
    }

    /**
     * Snímek, první rok 2023 a způsoby bez pravidel: Účty, Druhy položek
     * a Položky ze zdroje, Doklady se nepřevádějí. Rozsah převodu: Položky.
     *
     * @param list<string>|null $scope vybrané volby; `null` = rozsah nikdo nevybral
     */
    private function prepare(?array $scope = [self::AREA_ITEMS]): void
    {
        $this->loadSnapshot();
        $this->sourceId = (int) $this->sourceRow($this->code)['id'];
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $this->sourceId);
        $this->openAreas(self::AREA_ITEM_KINDS, self::AREA_ITEMS);
        $areas = new AreaStore($this->db);
        foreach ([self::ACC, self::AREA_ITEM_KINDS, self::AREA_ITEMS] as $area) {
            $areas->setMode($area, AreaMode::Source, self::USER);
        }
        $areas->setMode(self::AREA_DOCUMENTS, AreaMode::Skip, self::USER);
        if ($scope !== null) {
            $this->registry->setScope($this->sourceId, $scope);
            $this->registry->setUsageFrom($this->sourceId, '2023-01-01');
        }
        $this->refresher()->refresh($this->code);
    }

    /** @return array<string, int> klíč položky bez prefixu → potřeba */
    private function need(string $mapId): array
    {
        return array_map(static fn (array $entry): int => (int) $entry['need'], $this->entries($mapId));
    }

    /** @return array<string, ?int> klíč položky bez prefixu → kolik položek na ni odkazuje */
    private function usedBy(string $mapId): array
    {
        return array_map(static fn (array $entry): ?int => $entry['need_count'] === null ? null : (int) $entry['need_count'], $this->entries($mapId));
    }

    private function decisionsOf(): EntryDecisions
    {
        return new EntryDecisions($this->db, $this->targets(), null, $this->plan(), $this->connectors());
    }

    private function skip(string $mapId, string $key): void
    {
        $this->decisionsOf()->skip($this->entries($mapId)[$key], self::USER);
    }

    // ── testy ──────────────────────────────────────────────────────────────

    public function testChainFromItemsThroughKindsToAccounts(): void
    {
        $this->prepare();

        // Volba je potřebná celá; podklady jen tím, na co odkazují položky, které vzniknou.
        $this->assertSame(['I1' => 2, 'I2' => 2, 'I3' => 2, 'I4' => 2, 'I5' => 2, 'I6' => 2], $this->need(self::ITEMS_MAP));
        $this->assertSame(['A' => 2, 'S' => 2, 'X' => 2], $this->need(self::KINDS_MAP));
        // I5 a I6 jsou v období nepoužité („nepřevádět“) — jejich odkazy nic nedrží.
        // Účet položky smí bez Dokladů zůstat prázdný (D7): nabízí se, nečeká se na něj.
        $this->assertSame(['221' => 0, '321' => 0, '395' => 0, '501' => 1, '518' => 1, '799' => 0], $this->need(self::ACC));
        // Doplněk Dokladů je v evidenci potřebný celý, i když vybraný není — mapa se nepřevádí.
        $this->assertSame([2], array_values(array_unique($this->need(self::CC))));
        // Bankovní účty potřebují jen doklady — bez nich nic.
        $this->assertSame([0], array_values(array_unique($this->need(self::BA))));

        // „Použito v“ (#225 D9): kolik položek převáděných oblastí na položku odkazuje —
        // jen kde se potřeba počítá z odkazů; u volby a potřebného podkladu se nepočítá.
        $this->assertSame(['221' => 0, '321' => 0, '395' => 0, '501' => 1, '518' => 1, '799' => 0], $this->usedBy(self::ACC));
        $this->assertSame(['A' => 2, 'S' => 1, 'X' => 1], $this->usedBy(self::KINDS_MAP));
        $this->assertSame([null], array_values(array_unique($this->usedBy(self::ITEMS_MAP))));
        $this->assertSame([null], array_values(array_unique($this->usedBy(self::CC))));
        $this->assertSame([0], array_values(array_unique($this->usedBy(self::BA))));

        // Druhý běh nezapíše nic.
        $this->assertSame(0, $this->needs()->recompute($this->sourceId));

        // „Nepřevádět“ položku: její druh a účet už nic nepotřebuje — přepočet běží s rozhodnutím.
        $this->skip(self::ITEMS_MAP, 'I3');
        $this->assertSame(['A' => 2, 'S' => 2, 'X' => 0], $this->need(self::KINDS_MAP));
        $this->assertSame(['A' => 2, 'S' => 1, 'X' => 0], $this->usedBy(self::KINDS_MAP));
        $this->skip(self::ITEMS_MAP, 'I4');
        $this->assertSame(['501' => 1, '518' => 0], array_intersect_key($this->need(self::ACC), ['501' => 1, '518' => 1]));

        // Druh A odkazuje závislým řádkem na účet 321 — řetěz Položky → Druhy → Účty.
        $kindA = $this->entries(self::KINDS_MAP)['A'];
        $this->store->updateEntry((int) $kindA['id'], ['create_children' => [
            self::ACCOUNTING_RULES => [['key' => 'r1', 'values' => ['account' => ['map' => self::ACC, 'key' => $this->account('321')]]]],
        ]]);
        $this->assertSame(1, $this->needs()->recompute($this->sourceId));
        $this->assertSame(['321' => 1, '501' => 1, '518' => 0], array_intersect_key($this->need(self::ACC), ['321' => 1, '501' => 1, '518' => 1]));
        $this->assertSame(['321' => 1, '501' => 1, '518' => 0], array_intersect_key($this->usedBy(self::ACC), ['321' => 1, '501' => 1, '518' => 1]));

        // Poslední položka typu A pryč: druh A nikdo nepotřebuje a s ním ani jeho účty.
        $this->skip(self::ITEMS_MAP, 'I2');
        $this->assertSame(['A' => 0, 'S' => 2, 'X' => 0], $this->need(self::KINDS_MAP));
        $this->assertSame([0], array_values(array_unique($this->need(self::ACC))));

        // Zrušené rozhodnutí vrací návrh „založit“ — a potřebu.
        $definition = $this->connectors()->map(TestSystemConnector::KIND, self::ITEMS_MAP);
        $this->decisionsOf()->reset($this->entries(self::ITEMS_MAP)['I2'], $this->map(self::ITEMS_MAP), $definition);
        $this->assertSame(['A' => 2, 'S' => 2, 'X' => 0], $this->need(self::KINDS_MAP));
        $this->assertSame(['321' => 1, '501' => 1], array_intersect_key($this->need(self::ACC), ['321' => 1, '501' => 1]));
    }

    /**
     * Odkaz, který smí zůstat prázdný (#225 D7): bez Dokladů se účty položek
     * a pravidel druhů jen nabízejí; jakmile Doklady nejsou „nepřevádí se“,
     * čeká se na ně.
     */
    public function testAccountsOfItemsAreOnlyOfferedWithoutDocuments(): void
    {
        $this->prepare();
        $accounts = fn (): array => array_intersect_key($this->need(self::ACC), ['501' => 1, '518' => 1]);
        $this->assertSame(['501' => NeededEntries::OPTIONAL, '518' => NeededEntries::OPTIONAL], $accounts());
        // Nabízená položka na rozhodnutí nečeká a oblast Účty tak nic nedrží.
        $counts = $this->store->entryCounts($this->sourceId)[(int) $this->map(self::ACC)['id']];
        $this->assertSame([0, 2], [$counts->pending, $counts->optional]);

        (new AreaStore($this->db))->setMode(self::AREA_DOCUMENTS, AreaMode::Undecided, self::USER);
        $this->assertGreaterThan(0, $this->needs()->recompute($this->sourceId));
        $this->assertSame(['501' => NeededEntries::NEEDED, '518' => NeededEntries::NEEDED], $accounts());
    }

    public function testMappedEntryGivesNoReferences(): void
    {
        $this->prepare();
        // „Zmapovat“ na existující záznam: položka v cíli nevzniká, její odkazy se nevyhodnotí.
        $entry = $this->entries(self::ITEMS_MAP)['I4'];
        $this->store->updateEntry((int) $entry['id'], ['state' => 'approved', 'action' => 'map', 'target_ref' => '@whatever']);
        $this->needs()->recompute($this->sourceId);

        $this->assertSame(['501' => 1, '518' => 0], array_intersect_key($this->need(self::ACC), ['501' => 1, '518' => 1]));
        // Položka mimo snímek odkazy nedává také.
        $this->db->updateWhere(MapStore::ENTRIES, ['present' => 0], '[id] = %i', (int) $this->entries(self::ITEMS_MAP)['I2']['id']);
        $this->needs()->recompute($this->sourceId);
        $this->assertSame([0], array_values(array_unique($this->need(self::ACC))));
    }

    public function testAreaFilledManuallyCreatesNothingSoItNeedsNothing(): void
    {
        $this->prepare();
        // Položky ručně: z mapy se nezakládá — žádný odkaz se nevyhodnotí.
        (new AreaStore($this->db))->setMode(self::AREA_ITEMS, AreaMode::Manual, self::USER);
        $this->needs()->recompute($this->sourceId);

        $this->assertSame([0], array_values(array_unique($this->need(self::KINDS_MAP))));
        $this->assertSame([0], array_values(array_unique($this->need(self::ACC))));

        // Změna způsobu přes pravidla přepočítá potřebu sama.
        $this->areaModes()->change(self::AREA_ITEMS, AreaMode::Source, self::USER);
        $this->assertSame(['A' => 2, 'S' => 2, 'X' => 2], $this->need(self::KINDS_MAP));
        $this->assertSame(['501' => 1, '518' => 1], array_intersect_key($this->need(self::ACC), ['501' => 1, '518' => 1]));
    }

    public function testConvertedRecordsNeedTheirWholeUnderlay(): void
    {
        $this->prepare([self::AREA_ITEMS, self::AREA_DOCUMENTS]);
        $this->assertSame([0], array_values(array_unique($this->need(self::BA))));

        // Doklady se převádějí: co jejich záznamy potřebují, se dopředu neví.
        (new AreaStore($this->db))->setMode(self::AREA_DOCUMENTS, AreaMode::Source, self::USER);
        $this->assertGreaterThan(0, $this->needs()->recompute($this->sourceId));
        foreach ([self::ACC, self::KINDS_MAP, self::BA, self::ITEMS_MAP] as $map) {
            $this->assertSame([2], array_values(array_unique($this->need($map))), $map);
        }
    }

    public function testSourceWithoutAScopeNeedsEverything(): void
    {
        $this->prepare(null);
        foreach ([self::ACC, self::KINDS_MAP, self::BA, self::ITEMS_MAP, self::CC] as $map) {
            $this->assertSame([2], array_values(array_unique($this->need($map))), $map);
        }

        // Vybraný rozsah potřebu zúží, zrušený ji vrátí.
        $this->registry->setScope($this->sourceId, [self::AREA_ITEMS]);
        $this->assertGreaterThan(0, $this->needs()->recompute($this->sourceId));
        $this->assertSame(0, $this->need(self::ACC)['799']);
        $this->assertSame(0, $this->usedBy(self::ACC)['799']);
        $this->registry->clearScope($this->sourceId);
        $this->assertGreaterThan(0, $this->needs()->recomputeAll());
        $this->assertSame(2, $this->need(self::ACC)['799']);
        // Bez rozsahu se „Použito v“ nepočítá.
        $this->assertNull($this->usedBy(self::ACC)['799']);
        $this->assertSame(0, $this->needs()->recompute($this->sourceId));
    }

    /**
     * Na rozhodnutí čeká jen potřebná položka — predikát a podmínka SQL
     * vybírají tytéž položky; hromadné schválení bere potřebné i nabízené.
     */
    public function testPendingRuleAndBulkApprovalsReadTheNeed(): void
    {
        $this->prepare();
        // Nabízené (`need = 1`) jsou bez Dokladů účty položek 501 a 518 (D7); třetí je nabízená ručně.
        $offered = (int) $this->entries(self::ACC)['321']['id'];
        $this->db->updateWhere(MapStore::ENTRIES, [NeededEntries::COLUMN => NeededEntries::OPTIONAL], '[id] = %i', $offered);

        $plan = $this->plan();
        $mapIds = array_map(static fn (array $map): int => (int) $map['id'], $this->store->mapsOf($this->sourceId));
        [$sql, $params] = PendingEntries::condition('e', $this->store->mapsWithoutCreate($plan));
        $bySql = array_map(
            static fn ($row): int => (int) $row['id'],
            $this->db->fetchAll('SELECT e.[id] FROM [' . MapStore::ENTRIES . '] e WHERE e.[map] IN %in AND ' . $sql . ' ORDER BY e.[id]', $mapIds, ...$params),
        );
        $byPredicate = [];
        foreach ($mapIds as $mapId) {
            $allowsCreate = $this->store->allowsCreate($mapId, $plan);
            foreach ($this->store->entriesOf($mapId) as $entry) {
                if (PendingEntries::isPending($entry, $allowsCreate)) {
                    $byPredicate[] = (int) $entry['id'];
                }
            }
        }
        sort($byPredicate);
        $this->assertNotSame([], $bySql);
        $this->assertSame($byPredicate, $bySql);
        $this->assertNotContains($offered, $bySql);

        // Počty mapy účtů: čekají jen potřebné, nabízená a nepotřebné zvlášť.
        $counts = $this->store->entryCounts($this->sourceId)[(int) $this->map(self::ACC)['id']];
        $this->assertSame([0, 3, 3], [$counts->pending, $counts->optional, $counts->unneeded]);

        // Hromadné schválení: nepotřebnou položku nebere, nabízenou ano.
        $proposed = [];
        foreach ($this->entries(self::ACC) as $key => $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $proposed[$key] = (string) $entry['proposed_by'];
            }
        }
        $offeredKeys = [];
        foreach (array_unique(array_values($proposed)) as $proposer) {
            foreach ($this->store->proposedBy((int) $this->map(self::ACC)['id'], EntryProposer::from($proposer)) as $entry) {
                $offeredKeys[] = str_replace($this->prefix, '', (string) $entry['source_key']);
            }
        }
        sort($offeredKeys);
        $this->assertSame(array_values(array_intersect(['321', '501', '518'], array_keys($proposed))), $offeredKeys);
    }
}
