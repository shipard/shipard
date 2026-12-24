<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Plán převodu oblasti čtený z databáze a stavy oblastí a kroků (#185 D66,
 * D67, D72, task U4): položky mapy proti řádkům cíle spárovaným původem
 * záznamu, dva dotazy na oblast.
 */
class PlanStatusTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const ACC = 'accounts';
    private const KIND = 'import.testSystem';
    private const USER = 7;

    private function reader(): AreaDiffReader
    {
        return new AreaDiffReader($this->db, $this->tables, ConfigRuntime::load($this->realDsPath, 'cs'));
    }

    private function diff(string $mapId): AreaDiff
    {
        return $this->reader()->read($this->map($mapId), TestSystemConnector::KIND);
    }

    private function planStatus(): PlanStatus
    {
        $source = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($source);
        return PlanStatus::load(
            $this->db,
            ConversionPlan::fromConfig(null),
            $this->connectors(),
            $this->reader(),
            $source,
            ConversionStatus::load($this->db, $this->connectors(), $source, ConversionPlan::fromConfig(null)),
        );
    }

    /** @param array<string, mixed> $values rozhodnutí položky zapsané napřímo */
    private function decide(string $mapId, string $letter, array $values): void
    {
        $this->store->updateEntry((int) $this->entries($mapId)[$letter]['id'], $values + ['state' => 'approved']);
    }

    /** Řádek cíle založený převodníkem — nese původ položky. */
    private function converted(string $table, string $letter, string $name, int $state = 40): int
    {
        return $this->db->insertRow($table, [
            'code' => $this->prefix . $letter,
            'name' => $name,
            'docState' => $state,
            'docStateMain' => $state === 40 ? 3 : 5,
            'source_kind' => self::KIND,
            'source_ref' => $this->prefix . $letter,
        ] + ($table === self::BANK_ACCOUNTS ? ['currency' => 'czk'] : []));
    }

    /** @return array<string, list<string>> skupina → písmena položek */
    private function groupKeys(AreaDiff $diff): array
    {
        $groups = [];
        foreach (AreaDiffGroup::cases() as $group) {
            if ($diff->count($group) > 0) {
                $groups[$group->value] = array_map(
                    fn (AreaDiffItem $item): string => str_replace($this->prefix, '', $item->sourceKey),
                    $diff->items($group),
                );
            }
        }
        return $groups;
    }

    /** @return array<string, string> krok → stav */
    private static function stepStates(PlanStatus $status): array
    {
        $steps = [];
        foreach ($status->steps as $step) {
            $steps[$step->step->id] = $step->state->value;
        }
        return $steps;
    }

    /** @return array<string, string> oblast → stav */
    private static function areaStates(PlanStatus $status): array
    {
        $areas = [];
        foreach ($status->areas() as $area) {
            $areas[$area->area->id] = $area->state->value;
        }
        return $areas;
    }

    public function testPlanOfAnAreaComesFromTheMapAndTheLineage(): void
    {
        $this->targetCostCenter('A');   // řádek lidí se stejným kódem
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);

        // Po obnově jen návrhy: všechno ve snímku čeká na rozhodnutí.
        $this->assertSame(['toDecide' => ['A', 'B', 'C', 'D']], $this->groupKeys($this->diff(self::CC)));

        $this->decide(self::CC, 'A', ['action' => 'create', 'target_ref' => null]);   // klíč drží řádek lidí
        $this->decide(self::CC, 'B', ['action' => 'create']);                          // založit
        $this->decide(self::CC, 'C', ['action' => 'create']);                          // řádek převodníku s jiným názvem
        $this->decide(self::CC, 'D', ['action' => 'skip']);                            // řádek převodníku, už se nepřevádí
        $idC = $this->converted(self::COST_CENTERS, 'C', 'Old name');
        $idD = $this->converted(self::COST_CENTERS, 'D', 'Nikdy nepoužité');
        // Řádek jiného druhu zdroje se stejným klíčem ve zdroji se nepáruje.
        $this->db->insertRow(self::COST_CENTERS, [
            'code' => $this->prefix . 'Q', 'name' => 'Other system', 'docState' => 40, 'docStateMain' => 3,
            'source_kind' => 'import.otherSystem', 'source_ref' => $this->prefix . 'B',
        ]);

        $diff = $this->diff(self::CC);
        $this->assertSame(['create' => ['B'], 'update' => ['C'], 'archive' => ['D'], 'conflict' => ['A']], $this->groupKeys($diff));
        $this->assertSame(
            [['code' => $this->prefix . 'B', 'name' => 'Obchod'], $this->prefix . 'B — Obchod'],
            [$diff->items(AreaDiffGroup::Create)[0]->values, $diff->items(AreaDiffGroup::Create)[0]->label],
        );
        $this->assertSame([$idC, ['name' => 'Zrušená pobočka'], 40], [$diff->items(AreaDiffGroup::Update)[0]->targetId, $diff->items(AreaDiffGroup::Update)[0]->values, $diff->items(AreaDiffGroup::Update)[0]->targetState]);
        $this->assertSame($idD, $diff->items(AreaDiffGroup::Archive)[0]->targetId);
        $this->assertSame(AreaDiffItem::REASON_KEY_TAKEN, $diff->items(AreaDiffGroup::Conflict)[0]->reason);

        // Srovnaný cíl: archivovaný a zahozený řádek převodníku se počítá jako archiv.
        $this->db->updateWhere(self::COST_CENTERS, ['name' => 'Zrušená pobočka'], '[id] = %i', $idC);
        $this->db->updateWhere(self::COST_CENTERS, ['docState' => 70, 'docStateMain' => 5], '[id] = %i', $idD);
        $this->decide(self::CC, 'A', ['action' => 'map', 'target_ref' => '@' . $this->prefix . 'A']);
        $this->converted(self::COST_CENTERS, 'B', 'Obchod');
        $this->assertSame(['unchanged' => ['B', 'C']], $this->groupKeys($this->diff(self::CC)));
        $this->assertTrue($this->diff(self::CC)->isSettled());

        // Položka se má znovu převádět: archivovaný i zahozený řádek se obnoví.
        foreach ([70, 90] as $state) {
            $this->db->updateWhere(self::COST_CENTERS, ['docState' => $state], '[id] = %i', $idD);
            $this->decide(self::CC, 'D', ['action' => 'create']);
            $restore = $this->diff(self::CC)->items(AreaDiffGroup::Restore);
            $this->assertSame([[$idD, $state, []]], array_map(static fn (AreaDiffItem $item): array => [$item->targetId, $item->targetState, $item->values], $restore));
        }
    }

    public function testStepsOpenOneAfterAnother(): void
    {
        $this->loadSnapshot();
        $store = new AreaStore($this->db);
        $modes = $this->areaModes();

        // Bez roku a způsobů: úvodní nastavení otevřené, ostatní kroky zamčené.
        $status = $this->planStatus();
        $this->assertSame(['setup' => 'undecided', 'chart' => 'locked', 'codebooks' => 'locked', 'persons' => 'locked', 'items' => 'locked', 'places' => 'locked', 'docsPrep' => 'locked', 'documents' => 'locked'], self::stepStates($status));
        $this->assertSame('setup', $status->currentStep()?->step->id);
        $this->assertFalse($status->isDone());

        // Fiskální roky ručně → připraveno; hotovo až se zámkem a rokem.
        $modes->change('fiscalYears', AreaMode::Manual, self::USER);
        $this->assertSame('ready', self::stepStates($this->planStatus())['setup']);
        $store->setLocked('fiscalYears', true, self::USER);
        $this->assertSame(['setup' => 'undecided', 'chart' => 'locked', 'codebooks' => 'locked', 'persons' => 'locked', 'items' => 'locked', 'places' => 'locked', 'docsPrep' => 'locked', 'documents' => 'locked'], self::stepStates($this->planStatus()));
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $status = $this->planStatus();
        $this->assertSame(['setup' => 'done', 'chart' => 'undecided', 'codebooks' => 'locked', 'persons' => 'locked', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], self::stepStates($status));
        $this->assertSame('chart', $status->currentStep()?->step->id);
        $this->assertTrue($status->area('fiscalYears')->hasDefinition);

        // Účty ze zdroje: bez obnovené mapy neaktuální, po obnově k rozhodnutí.
        $modes->change(self::ACC, AreaMode::Source, self::USER);
        $this->assertSame('stale', self::areaStates($this->planStatus())[self::ACC]);
        $this->refresher()->refresh($this->code);
        $status = $this->planStatus();
        $this->assertSame('toDecide', self::areaStates($status)[self::ACC]);
        $this->assertSame(6, $status->area(self::ACC)->toDecide());
        $this->assertTrue($status->area(self::ACC)->hasDefinition);
        $this->assertSame('toDecide', self::stepStates($status)['chart']);

        // Rozhodnuto: je co zakládat → k převedení. Řádky s původem v cíli → připraveno.
        foreach ($this->entries(self::ACC) as $synthetic => $entry) {
            $this->store->updateEntry((int) $entry['id'], ['state' => 'approved', 'action' => (string) $synthetic === '799' ? 'skip' : 'create', 'target_ref' => null]);
        }
        $status = $this->planStatus();
        $this->assertSame('toConvert', self::areaStates($status)[self::ACC]);
        $this->assertSame(5, $status->area(self::ACC)->diff?->count(AreaDiffGroup::Create));
        foreach ($status->area(self::ACC)->diff->items(AreaDiffGroup::Create) as $item) {
            $number = (string) $item->key;
            $this->db->insertRow(self::ACCOUNTS, $item->values + [
                'account_level' => 4, 'g1' => substr($number, 0, 1), 'g2' => substr($number, 0, 2), 'g3' => substr($number, 0, 3),
                'docState' => 40, 'docStateMain' => 3, 'source_kind' => self::KIND, 'source_ref' => $item->sourceKey,
            ]);
        }
        $this->assertSame('ready', self::areaStates($this->planStatus())[self::ACC]);
        $this->assertSame(['setup' => 'done', 'chart' => 'ready', 'codebooks' => 'locked', 'persons' => 'locked', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], self::stepStates($this->planStatus()));

        // Hotovo odemkne číselníky; krok má stav své nejhorší oblasti.
        $store->setLocked(self::ACC, true, self::USER);
        $this->assertSame(['setup' => 'done', 'chart' => 'done', 'codebooks' => 'undecided', 'persons' => 'done', 'items' => 'done', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], self::stepStates($this->planStatus()));
        $modes->change(self::CC, AreaMode::Skip, self::USER);
        $modes->change(self::BA, AreaMode::Source, self::USER);
        $status = $this->planStatus();
        $this->assertSame([self::AREA_PARAMETERS => 'done', 'fiscalYears' => 'done', self::AREA_OWN_PERSON => 'done', self::AREA_CHART_PARAMETERS => 'done', self::ACC => 'done', self::AREA_BALANCES => 'done', self::BA => 'toDecide', self::AREA_CASH_DESKS => 'done', self::CC => 'ready', self::AREA_PERSONS => 'done', self::AREA_UNITS => 'done', self::AREA_ITEM_KINDS => 'done', self::AREA_VAT_GROUPS => 'done', self::AREA_ITEMS => 'done', self::AREA_PLACE_KINDS => 'done', self::AREA_PLACES => 'done', self::AREA_DOC_KINDS => 'done', self::AREA_NUMBER_SERIES => 'done', self::AREA_VAT_REGISTRATIONS => 'done', self::AREA_DOCUMENTS => 'undecided'], self::areaStates($status));
        $this->assertSame('toDecide', self::stepStates($status)['codebooks']);
        $this->assertNull($status->area(self::CC)->diff);
        $this->assertSame('codebooks', $status->stepOf(self::BA)?->step->id);
        $this->assertSame(self::BA, $status->currentStep()?->firstOpenArea()?->area->id);

        $modes->change(self::BA, AreaMode::Manual, self::USER);
        $store->setLocked(self::BA, true, self::USER);
        $store->setLocked(self::CC, true, self::USER);
        $status = $this->planStatus();
        $this->assertFalse($status->isDone());
        $this->assertTrue(self::doneUpToRecords($status));
        $this->assertSame('documents', $status->currentStep()?->step->id);

        // Nový snímek: oblast ze zdroje je neaktuální, dokud se mapy neobnoví —
        // zamčená i odemčená; ručně plněné oblasti zůstávají hotové.
        // (Čas obnovy má rozlišení na sekundy — mapy test zestárne sám.)
        $this->loadSnapshot('converter-next.sql');
        $this->db->updateWhere(MapStore::MAPS, ['refreshed_at' => new \DateTimeImmutable('2000-01-01 00:00:00')], '[source] = %i', (int) $this->sourceRow($this->code)['id']);
        $status = $this->planStatus();
        $this->assertSame([self::AREA_PARAMETERS => 'done', 'fiscalYears' => 'done', self::AREA_OWN_PERSON => 'done', self::AREA_CHART_PARAMETERS => 'done', self::ACC => 'stale', self::AREA_BALANCES => 'done', self::BA => 'done', self::AREA_CASH_DESKS => 'done', self::CC => 'done', self::AREA_PERSONS => 'done', self::AREA_UNITS => 'done', self::AREA_ITEM_KINDS => 'done', self::AREA_VAT_GROUPS => 'done', self::AREA_ITEMS => 'done', self::AREA_PLACE_KINDS => 'done', self::AREA_PLACES => 'done', self::AREA_DOC_KINDS => 'done', self::AREA_NUMBER_SERIES => 'done', self::AREA_VAT_REGISTRATIONS => 'done', self::AREA_DOCUMENTS => 'undecided'], self::areaStates($status));
        $this->assertSame(['setup' => 'done', 'chart' => 'stale', 'codebooks' => 'locked', 'persons' => 'locked', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], self::stepStates($status));
        $store->setLocked(self::ACC, false, self::USER);
        $status = $this->planStatus();
        $this->assertSame('stale', self::areaStates($status)[self::ACC]);
        $this->assertSame(['setup' => 'done', 'chart' => 'stale', 'codebooks' => 'locked', 'persons' => 'locked', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], self::stepStates($status));
    }

    public function testLockedAreaShowsNewValuesOfTheSnapshot(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $store = new AreaStore($this->db);
        $this->areaModes()->change(self::CC, AreaMode::Source, self::USER);
        foreach ($this->entries(self::CC) as $entry) {
            $this->store->updateEntry((int) $entry['id'], ['state' => 'approved', 'action' => 'skip']);
        }
        $store->setLocked(self::CC, true, self::USER);
        $this->assertFalse($this->planStatus()->area(self::CC)->hasNewValues());

        // Druhý snímek přinesl středisko E.
        $this->loadSnapshot('converter-next.sql');
        $this->refresher()->refresh($this->code);
        $area = $this->planStatus()->area(self::CC);
        $this->assertSame([AreaState::Done, 1, true], [$area->state, $area->toDecide(), $area->hasNewValues()]);
        $this->assertSame(StepState::Locked, $this->planStatus()->stepOf(self::CC)?->state);
    }

    /**
     * Ruční způsob nemá plán převodu — položky bez cíle (#195 D151, D152)
     * počítá jeden dotaz nad mapou: oblast je k rozhodnutí, zamčená
     * k převedení, ale Převést vše ji nepočítá.
     */
    public function testManuallyFilledAreaCountsEntriesWithoutATargetFromTheMap(): void
    {
        foreach (['A', 'B', 'C'] as $letter) {
            $this->targetCostCenter($letter);
        }
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $store = new AreaStore($this->db);
        $this->areaModes()->change(self::CC, AreaMode::Manual, self::USER);
        foreach (['A', 'B', 'C'] as $letter) {
            $this->decide(self::CC, $letter, ['action' => 'map', 'target_ref' => '@' . $this->prefix . $letter]);
        }
        $this->decide(self::CC, 'D', ['action' => 'skip', 'target_ref' => null]);
        $this->assertSame(0, $this->reader()->targetMissingCount($this->map(self::CC)));
        $area = $this->planStatus()->area(self::CC);
        $this->assertSame([AreaState::Ready, null, 0, 0], [$area->state, $area->diff, $area->targetMissing(), $area->findings()]);

        // A smazané, B v archivu (existuje), C v koši (neexistuje).
        $this->db->deleteWhere(self::COST_CENTERS, '[code] = %s', $this->prefix . 'A');
        $this->db->updateWhere(self::COST_CENTERS, ['docState' => 70, 'docStateMain' => 5], '[code] = %s', $this->prefix . 'B');
        $this->db->updateWhere(self::COST_CENTERS, ['docState' => 90, 'docStateMain' => 4], '[code] = %s', $this->prefix . 'C');
        $this->assertSame(2, $this->reader()->targetMissingCount($this->map(self::CC)));
        $area = $this->planStatus()->area(self::CC);
        $this->assertSame([AreaState::ToDecide, null, 2, 2, 2, 0], [$area->state, $area->diff, $area->targetMissing(), $area->targetMissingToDecide(), $area->findings(), $area->toDecide()]);

        // Položka mimo snímek se nepočítá.
        $this->store->updateEntry((int) $this->entries(self::CC)['A']['id'], ['present' => 0]);
        $this->assertSame(1, $this->reader()->targetMissingCount($this->map(self::CC)));
        $this->store->updateEntry((int) $this->entries(self::CC)['A']['id'], ['present' => 1]);

        // Zamčená: k převedení, Převést vše ji ale nepočítá; bez nálezu hotová.
        $store->setLocked(self::CC, true, self::USER);
        $status = $this->planStatus();
        $this->assertSame(AreaState::LockedToConvert, $status->area(self::CC)->state);
        $this->assertSame([], $status->lockedToConvert());
        $this->targetCostCenter('A');
        $this->db->updateWhere(self::COST_CENTERS, ['docState' => 40, 'docStateMain' => 3], '[code] = %s', $this->prefix . 'C');
        $this->assertSame(AreaState::Done, $this->planStatus()->area(self::CC)->state);
    }

    public function testReaderNeedsTwoQueriesForSevenHundredAccounts(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code, self::ACC);
        $mapId = (int) $this->map(self::ACC)['id'];

        // 700 schválených „založit“, polovina už v cíli s původem, každý desátý s jiným názvem.
        $this->db->begin();
        for ($i = 0; $i < 700; $i++) {
            $number = sprintf('%03d', 100 + $i) . $this->prefix . 'S';
            $this->store->insertEntry($mapId, $number, [
                'source_label' => "{$number} — Synthetic {$i}",
                'state' => 'approved',
                'action' => 'create',
                'proposed_by' => 'create',
                'create_values' => ['number' => $number, 'name' => "Synthetic {$i}"],
            ]);
            if ($i % 2 === 0) {
                $this->db->insertRow(self::ACCOUNTS, [
                    'number' => $number, 'name' => $i % 10 === 0 ? 'Renamed' : "Synthetic {$i}", 'account_level' => 4,
                    'g1' => substr($number, 0, 1), 'g2' => substr($number, 0, 2), 'g3' => substr($number, 0, 3),
                    'docState' => 40, 'docStateMain' => 3, 'source_kind' => self::KIND, 'source_ref' => $number,
                ]);
            }
        }
        $this->db->commit();

        $queries = 0;
        $connection = $this->db->getDibiConnection();
        $previous = $connection->onEvent;
        $connection->onEvent[] = static function () use (&$queries): void {
            $queries++;
        };
        $reader = $this->reader();
        $map = $this->map(self::ACC);
        $queries = 0;
        try {
            $diff = $reader->read($map, TestSystemConnector::KIND);
        } finally {
            $connection->onEvent = $previous;
        }

        // Jeden dotaz na položky mapy a jeden na cílovou tabulku.
        $this->assertSame(2, $queries);
        $this->assertSame(
            ['toDecide' => 6, 'create' => 350, 'update' => 70, 'archive' => 0, 'restore' => 0, 'conflict' => 0, 'unchanged' => 280],
            array_slice($diff->counts(), 0, 7),
        );
    }
}
