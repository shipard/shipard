<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanChild;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Areas\ValueReferences;
use Shipard\Module\Imports\Core\Maps\MapStore;

/**
 * Vyhodnocení odkazů v hodnotách konektoru (#185 D102, task U4): tvar `map`
 * podle rozhodnutí položky odkazované mapy, tvar `ref` přirozeným klíčem —
 * a hromadně, počet dotazů nezávisí na počtu položek.
 */
class ValueReferencesTest extends ImportMapsTestCase
{
    private const ACC = 'accounts';
    private const KIND = 'import.testSystem';
    private const COLUMN = 'accounting_account';

    private ConfigRuntime $config;
    private int $sourceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $this->sourceId = (int) $this->sourceRow($this->code)['id'];
    }

    private function service(): ValueReferences
    {
        return ValueReferences::forTables($this->db, $this->tables, $this->config);
    }

    /** @param array<string, mixed> $values rozhodnutí položky mapy účtů zapsané napřímo */
    private function decide(string $account, array $values): void
    {
        $this->store->updateEntry((int) $this->entries(self::ACC)[$account]['id'], $values);
    }

    /** Řádek cíle s původem položky mapy účtů — to, co po sobě nechá Převést. */
    private function converted(string $account, int $state = 40): int
    {
        $number = $this->account($account);
        return $this->db->insertRow(self::ACCOUNTS, [
            'number' => $number, 'name' => 'Converted account', 'account_level' => 4,
            'g1' => substr($number, 0, 1), 'g2' => substr($number, 0, 2), 'g3' => substr($number, 0, 3),
            'docState' => $state, 'docStateMain' => $state === 40 ? 3 : 5,
            'source_kind' => self::KIND, 'source_ref' => $number,
        ]);
    }

    /**
     * Položka mapy oblasti se schváleným „založit“ a odkazem na účet.
     *
     * @param array<string, mixed>|null $reference odkaz ve sloupci účtu
     * @return array<string, mixed>
     */
    private function entry(string $key, ?array $reference, string $state = 'approved', string $action = 'create', int $present = 1): array
    {
        return [
            'id' => 1,
            'source_key' => $key,
            'state' => $state,
            'action' => $action,
            'present' => $present,
            'create_values' => ['code' => $key, 'name' => "Name {$key}"] + ($reference === null ? [] : [self::COLUMN => $reference]),
            'create_children' => null,
        ];
    }

    /** @return array<string, mixed> odkaz mapou na účet fixtury */
    private function byMap(string $account, string $map = self::ACC): array
    {
        return ['map' => $map, 'key' => $this->account($account)];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array{0: array<string, mixed>, 1: array<string, string>} hodnota sloupce účtu a důvod podle klíče položky
     */
    private function resolve(array $entries, bool $onlyApprovedCreates = true): array
    {
        [$resolved, $unresolved] = $this->service()->resolve(
            $entries,
            self::BANK_ACCOUNTS,
            [],
            $this->sourceId,
            'testSystem',
            $onlyApprovedCreates,
        );
        $values = [];
        foreach ($resolved as $entry) {
            $values[(string) $entry['source_key']] = $entry['create_values'][self::COLUMN] ?? null;
        }
        $reasons = [];
        foreach ($unresolved as $key => $of) {
            $this->assertSame([], $of['children']);
            $reasons[(string) $key] = implode(',', array_map(static fn (UnresolvedReference $open): string => $open->reason, $of['values']));
        }
        return [$values, $reasons];
    }

    public function testReferenceThroughAMapFollowsTheDecisionOfTheEntry(): void
    {
        $this->targetAccount($this->account('221'));
        $mapped = (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s', self::ACCOUNTS, $this->account('221'));
        $this->decide('221', ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->account('221')]);
        $this->decide('321', ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->account('999')]);
        $this->decide('501', ['state' => 'approved', 'action' => 'create']);
        $created = $this->converted('501');
        $this->decide('518', ['state' => 'approved', 'action' => 'create']);
        $this->decide('395', ['state' => 'approved', 'action' => 'create']);
        $this->converted('395', 90);
        $this->decide('799', ['state' => 'approved', 'action' => 'skip']);

        [$values, $reasons] = $this->resolve([
            $this->entry('MAP', $this->byMap('221')),
            $this->entry('GONE', $this->byMap('321')),
            $this->entry('NEW', $this->byMap('501')),
            $this->entry('WAIT', $this->byMap('518')),
            $this->entry('TRASH', $this->byMap('395')),
            $this->entry('SKIP', $this->byMap('799')),
            $this->entry('NONE', $this->byMap('000')),
            $this->entry('NOMAP', $this->byMap('221', 'nowhere')),
            $this->entry('PLAIN', null),
            // Co plán převodu nezapisuje, se nevyhodnocuje.
            $this->entry('PROPOSED', $this->byMap('799'), state: 'proposed'),
            $this->entry('MAPPED', $this->byMap('799'), action: 'map'),
            $this->entry('ABSENT', $this->byMap('799'), present: 0),
        ]);

        $this->assertSame([
            'GONE' => UnresolvedReference::TARGET_MISSING,
            'WAIT' => UnresolvedReference::NOT_CREATED,
            'TRASH' => UnresolvedReference::NOT_CREATED,
            'SKIP' => UnresolvedReference::NOT_CONVERTED,
            'NONE' => UnresolvedReference::MISSING,
            'NOMAP' => UnresolvedReference::MISSING,
        ], $reasons);
        $this->assertSame([$mapped, $created, null], [$values['MAP'], $values['NEW'], $values['PLAIN']]);
        // Nevyřešený odkaz zůstává v hodnotách, jak ho dal konektor.
        $this->assertSame($this->byMap('321'), $values['GONE']);
        $this->assertSame($this->byMap('799'), $values['PROPOSED']);

        // Detail položky mapy čte odkazy bez ohledu na rozhodnutí položky.
        [, $reasons] = $this->resolve([$this->entry('PROPOSED', $this->byMap('799'), state: 'proposed')], false);
        $this->assertSame(['PROPOSED' => UnresolvedReference::NOT_CONVERTED], $reasons);
    }

    public function testUndecidedAbsentAndSkippedEntriesAreNotResolved(): void
    {
        $this->decide('501', ['state' => 'proposed', 'action' => 'create']);
        $this->decide('518', ['state' => 'unmapped', 'action' => null]);
        $this->decide('395', ['state' => 'approved', 'action' => 'create', 'present' => 0]);
        $this->converted('395');
        $entries = [
            $this->entry('A', $this->byMap('501')),
            $this->entry('B', $this->byMap('518')),
            $this->entry('C', $this->byMap('395')),
        ];

        [, $reasons] = $this->resolve($entries);
        $this->assertSame([
            'A' => UnresolvedReference::UNDECIDED,
            'B' => UnresolvedReference::UNDECIDED,
            // Položka mimo snímek neplatí, i když její řádek v cíli ještě je.
            'C' => UnresolvedReference::NOT_IN_SNAPSHOT,
        ], $reasons);

        // Mapa oblasti, která se nepřevádí: nic z ní nevznikne, ať je rozhodnutí jakékoli.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[id] = %i', (int) $this->map(self::ACC)['id']);
        [, $reasons] = $this->resolve([$this->entry('A', $this->byMap('501')), $this->entry('C', $this->byMap('395'))]);
        $this->assertSame(['A' => UnresolvedReference::NOT_CONVERTED, 'C' => UnresolvedReference::NOT_IN_SNAPSHOT], $reasons);
    }

    public function testReferenceByNaturalKey(): void
    {
        $this->targetAccount($this->account('221'));
        $id = (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s', self::ACCOUNTS, $this->account('221'));

        [$values, $reasons] = $this->resolve([
            $this->entry('A', ['ref' => '@' . $this->account('221')]),
            $this->entry('B', ['ref' => '@' . $this->account('000')]),
            $this->entry('C', ['ref' => '@name:Target account']),
        ]);
        $this->assertSame($id, $values['A']);
        $this->assertSame(['B' => UnresolvedReference::NOT_FOUND, 'C' => UnresolvedReference::NOT_FOUND], $reasons);

        // Nejednoznačná reference — dvě osoby se stejným IČO.
        foreach (['M', 'N'] as $letter) {
            $this->db->insertRow(self::PERSONS, [
                'person_id' => $this->prefix . $letter, 'person_type' => 2, 'full_name' => 'Firma ' . $letter, 'last_name' => 'Firma ' . $letter,
                'first_name' => '', 'company_id' => '9' . $this->prefix, 'is_own' => 0, 'docState' => 40, 'docStateMain' => 3,
            ]);
        }
        $entry = static fn (string $key, string $ref): array => [
            'source_key' => $key, 'state' => 'approved', 'action' => 'create', 'present' => 1,
            'create_values' => ['person' => ['ref' => $ref], 'city' => 'Praha'], 'create_children' => null,
        ];
        [$resolved, $unresolved] = $this->service()->resolve(
            [$entry('ONE', '@' . $this->prefix . 'M'), $entry('TWO', '@company_id:9' . $this->prefix)],
            self::ADDRESSES,
            [],
            $this->sourceId,
            'testSystem',
        );
        $this->assertIsInt($resolved[0]['create_values']['person']);
        $this->assertSame(['TWO'], array_keys($unresolved));
        $open = $unresolved['TWO']['values'][0];
        $this->assertSame(['person', UnresolvedReference::AMBIGUOUS, self::PERSONS], [$open->column, $open->reason, $open->table]);
    }

    public function testReferencesOfChildRowsAreResolvedByTheirOwnTable(): void
    {
        $this->decide('501', ['state' => 'approved', 'action' => 'create']);
        $created = $this->converted('501');
        $this->decide('799', ['state' => 'approved', 'action' => 'skip']);

        $entry = $this->entry('P', null);
        $entry['create_children'] = [self::BANK_ACCOUNTS => [
            ['key' => 'P-1', 'values' => ['code' => 'P1', self::COLUMN => $this->byMap('501')]],
            ['key' => 'P-2', 'values' => ['code' => 'P2', self::COLUMN => $this->byMap('799')]],
            ['key' => 'P-3', 'values' => ['code' => 'P3']],
        ]];
        [$resolved, $unresolved] = $this->service()->resolve(
            [$entry],
            self::COST_CENTERS,
            [new PlanChild(self::BANK_ACCOUNTS, 'cost_center')],
            $this->sourceId,
            'testSystem',
        );

        $rows = $resolved[0]['create_children'][self::BANK_ACCOUNTS];
        $this->assertSame($created, $rows[0]['values'][self::COLUMN]);
        $this->assertSame($this->byMap('799'), $rows[1]['values'][self::COLUMN]);
        $this->assertSame([], $unresolved['P']['values']);
        $this->assertSame(['P-2'], array_keys($unresolved['P']['children'][self::BANK_ACCOUNTS]));
        $open = $unresolved['P']['children'][self::BANK_ACCOUNTS]['P-2'][0];
        $this->assertSame(
            [self::COLUMN, UnresolvedReference::NOT_CONVERTED, self::ACCOUNTS, self::ACC],
            [$open->column, $open->reason, $open->table, $open->area],
        );
    }

    /**
     * Plán, ve kterém oblast Účty je (nebo není) volitelná.
     */
    private static function accountsPlan(bool $optional): ConversionPlan
    {
        return ConversionPlan::fromArray(['steps' => [[
            'id' => 'chart',
            'name' => 'Chart',
            'areas' => [['id' => self::ACC, 'name' => 'Accounts', 'table' => self::ACCOUNTS, 'optional' => $optional]],
        ]]]);
    }

    public function testNotConvertedEntryOfAnOptionalAreaIsAnEmptyValue(): void
    {
        $this->decide('799', ['state' => 'approved', 'action' => 'skip']);
        $this->decide('501', ['state' => 'proposed', 'action' => 'create']);
        $entry = $this->entry('P', $this->byMap('799'));
        $entry['create_children'] = [self::BANK_ACCOUNTS => [
            ['key' => 'P-1', 'values' => ['code' => 'P1', self::COLUMN => $this->byMap('799')]],
            ['key' => 'P-2', 'values' => ['code' => 'P2', self::COLUMN => $this->byMap('501')]],
        ]];
        $resolve = fn (?ConversionPlan $plan): array => $this->service()->resolve(
            [$entry],
            self::COST_CENTERS,
            [new PlanChild(self::BANK_ACCOUNTS, 'cost_center')],
            $this->sourceId,
            'testSystem',
            plan: $plan,
        );

        // Volitelná oblast: „Nepřevádět“ je prázdná hodnota v položce i v závislém řádku.
        [$resolved, $unresolved] = $resolve(self::accountsPlan(true));
        $this->assertArrayHasKey(self::COLUMN, $resolved[0]['create_values']);
        $this->assertNull($resolved[0]['create_values'][self::COLUMN]);
        $this->assertNull($resolved[0]['create_children'][self::BANK_ACCOUNTS][0]['values'][self::COLUMN]);
        // Nerozhodnutá položka zůstává nálezem i u volitelné oblasti.
        $this->assertSame([], $unresolved['P']['values']);
        $this->assertSame(['P-2'], array_keys($unresolved['P']['children'][self::BANK_ACCOUNTS]));
        $this->assertSame(UnresolvedReference::UNDECIDED, $unresolved['P']['children'][self::BANK_ACCOUNTS]['P-2'][0]->reason);

        // Povinná oblast i čtení bez plánu: nález.
        foreach ([self::accountsPlan(false), null] as $plan) {
            [, $unresolved] = $resolve($plan);
            $this->assertSame(UnresolvedReference::NOT_CONVERTED, $unresolved['P']['values'][0]->reason ?? null);
            $this->assertSame(['P-1', 'P-2'], array_keys($unresolved['P']['children'][self::BANK_ACCOUNTS]));
        }

        // Oblast, která se nepřevádí (politika `skip`): prázdná hodnota u každé položky.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[id] = %i', (int) $this->map(self::ACC)['id']);
        [$resolved, $unresolved] = $resolve(self::accountsPlan(true));
        $this->assertNull($resolved[0]['create_values'][self::COLUMN]);
        $this->assertNull($resolved[0]['create_children'][self::BANK_ACCOUNTS][1]['values'][self::COLUMN]);
        $this->assertSame([], $unresolved);
    }

    /** Hromadně: dva dotazy na odkazovanou mapu, ať odkazuje jedna položka nebo stovky. */
    public function testNumberOfQueriesDoesNotGrowWithTheEntries(): void
    {
        $this->decide('501', ['state' => 'approved', 'action' => 'create']);
        $this->converted('501');
        $this->decide('518', ['state' => 'approved', 'action' => 'create']);
        $this->decide('799', ['state' => 'approved', 'action' => 'skip']);
        $this->decide('395', ['state' => 'proposed', 'action' => 'create']);
        $accounts = ['501', '518', '799', '395'];

        $queries = function (int $count) use ($accounts): int {
            $entries = [];
            for ($i = 0; $i < $count; $i++) {
                $entries[] = $this->entry('K' . $i, $this->byMap($accounts[$i % count($accounts)]));
            }
            $seen = 0;
            $connection = $this->db->getDibiConnection();
            $before = $connection->onEvent;
            $connection->onEvent[] = static function () use (&$seen): void {
                $seen++;
            };
            try {
                [, $reasons] = $this->resolve($entries);
            } finally {
                $connection->onEvent = $before;
            }
            $this->assertCount($count - intdiv($count + 3, 4), $reasons);
            return $seen;
        };

        $few = $queries(4);
        $this->assertSame(2, $few);
        $this->assertSame($few, $queries(400));
    }
}
