<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PendingReference;
use Shipard\Module\Imports\Core\Areas\PlanChild;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Connector\ValueReference;
use Shipard\Module\Imports\Core\Maps\PendingEntries;

/**
 * Plán převodu oblasti (#185 D68, D70–D72, task U4): skupiny podle
 * rozhodnutí položek a řádků cíle spárovaných původem.
 */
class AreaDiffTest extends TestCase
{
    private const KIND = 'import.testSystem';

    private int $ids = 0;

    /**
     * @param string|null $targetRef cíl „zmapovat“ (`@klíč`)
     * @param int $targetMissing příznak čtečky: cíl v cílové tabulce není (#195 D151)
     * @return array<string, mixed> položka mapy se schváleným „založit“
     */
    private function entry(string $key, ?array $values = null, string $state = 'approved', ?string $action = 'create', int $present = 1, ?string $targetRef = null, int $targetMissing = 0): array
    {
        return [
            'id' => ++$this->ids,
            'source_key' => $key,
            'source_label' => "Label {$key}",
            'state' => $state,
            'action' => $action,
            'present' => $present,
            'target_ref' => $targetRef,
            'target_missing' => $targetMissing,
            'create_values' => $values ?? ['code' => $key, 'name' => "Name {$key}"],
        ];
    }

    /** @return array<string, mixed> řádek cíle; bez `$ref` patří lidem */
    private function row(int $id, string $code, ?string $ref = null, string $name = '', int $state = 40, string $kind = self::KIND): array
    {
        return [
            'id' => $id,
            'code' => $code,
            'name' => $name === '' ? "Name {$code}" : $name,
            'docState' => $state,
            'source_kind' => $ref === null ? null : $kind,
            'source_ref' => $ref,
        ];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $rows
     */
    private function diff(array $entries, array $rows): AreaDiff
    {
        return AreaDiff::compute($entries, $rows, self::KIND, 'code', 'docState', [70, 90]);
    }

    /** @return array<string, list<string>> skupina → klíče položek */
    private static function keys(AreaDiff $diff): array
    {
        $keys = [];
        foreach (AreaDiffGroup::cases() as $group) {
            if ($diff->count($group) > 0) {
                $keys[$group->value] = array_map(static fn (AreaDiffItem $item): string => $item->sourceKey, $diff->items($group));
            }
        }
        return $keys;
    }

    public function testApprovedCreateWithoutRequiredInputIsAConflictAndWaits(): void
    {
        // Položky bez povinného vstupu založení (#185 D127): nová i už převedená.
        $missing = [PendingEntries::INPUT_MISSING => ['currency', 'kind']];
        $diff = $this->diff([
            $this->entry('A') + $missing,
            $this->entry('B', ['code' => 'B', 'name' => 'New name']) + $missing,
            $this->entry('C') + [PendingEntries::INPUT_MISSING => []],
            // Jiná akce vstupy nepotřebuje.
            $this->entry('K', action: 'map') + $missing,
        ], [
            $this->row(2, 'B', 'B', 'Old name'),
        ]);

        $this->assertSame(['toDecide' => ['A', 'B'], 'create' => ['C'], 'conflict' => ['A', 'B']], self::keys($diff));
        $conflicts = $diff->items(AreaDiffGroup::Conflict);
        $this->assertSame(
            [[AreaDiffItem::REASON_INPUT_MISSING, ['currency', 'kind'], null], [AreaDiffItem::REASON_INPUT_MISSING, ['currency', 'kind'], 2]],
            array_map(static fn (AreaDiffItem $item): array => [$item->reason, array_keys($item->values), $item->targetId], $conflicts),
        );
        // Řádek, který už v cíli je, se bez vstupu nemění — ani nearchivuje.
        $this->assertSame([0, 0], [$diff->count(AreaDiffGroup::Update), $diff->count(AreaDiffGroup::Archive)]);
        $this->assertFalse($diff->isSettled());
        $this->assertSame(
            'Fill in currency, kind in the entry — the record cannot be created without it.',
            ConvertTelling::conflict(null, $conflicts[0]),
        );
    }

    public function testEveryGroupOfThePlan(): void
    {
        $diff = $this->diff([
            $this->entry('A'),                                         // založit
            $this->entry('B', ['code' => 'B', 'name' => 'New name']),  // aktualizovat
            $this->entry('C'),                                         // beze změny
            $this->entry('D'),                                         // obnovit z archivu
            $this->entry('E'),                                         // konflikt s řádkem lidí
            $this->entry('F', state: 'proposed'),                      // k rozhodnutí
            $this->entry('G', state: 'unmapped', action: null),        // k rozhodnutí
            $this->entry('H', action: 'skip'),                         // nepřevádět → archivovat řádek
            $this->entry('I', present: 0),                             // zmizelo ze snímku → archivovat
            $this->entry('J', state: 'proposed', present: 0),          // zmizelo, rozhodnutí nepotřebuje
            $this->entry('K', action: 'map'),                          // převod na existující záznam
        ], [
            $this->row(2, 'B', 'B', 'Old name'),
            $this->row(3, 'C', 'C'),
            $this->row(4, 'D', 'D', state: 70),
            $this->row(5, 'E'),
            $this->row(8, 'H', 'H'),
            $this->row(9, 'I', 'I'),
            $this->row(10, 'Z', 'Z'),            // klíč mimo mapu — řádek jiné oblasti (D79), nic
            $this->row(11, 'Y', 'Y', state: 70), // už archivovaný — nic
        ]);

        $this->assertSame([
            'toDecide' => ['F', 'G'],
            'create' => ['A'],
            'update' => ['B'],
            'archive' => ['H', 'I'],
            'restore' => ['D'],
            'conflict' => ['E'],
            'unchanged' => ['C'],
        ], self::keys($diff));
        $this->assertSame(
            [
                'toDecide' => 2, 'create' => 1, 'update' => 1, 'archive' => 2, 'restore' => 1, 'conflict' => 1, 'unchanged' => 1,
                'childCreate' => 0, 'childUpdate' => 0, 'childGone' => 0, 'blocked' => 0, 'unresolved' => 0, 'childUnresolved' => 0, 'targetMissing' => 0,
            ],
            $diff->counts(),
        );
        $this->assertSame(5, $diff->operations());
        $this->assertFalse($diff->isSettled());

        // Založit nese celé hodnoty, aktualizovat jen rozdíl a id řádku.
        $create = $diff->items(AreaDiffGroup::Create)[0];
        $this->assertSame([null, 'A', ['code' => 'A', 'name' => 'Name A'], 'Label A'], [$create->targetId, $create->key, $create->values, $create->label]);
        $update = $diff->items(AreaDiffGroup::Update)[0];
        $this->assertSame([2, ['name' => 'New name'], 40], [$update->targetId, $update->values, $update->targetState]);
        $restore = $diff->items(AreaDiffGroup::Restore)[0];
        $this->assertSame([4, [], 70], [$restore->targetId, $restore->values, $restore->targetState]);
        $conflict = $diff->items(AreaDiffGroup::Conflict)[0];
        $this->assertSame([5, AreaDiffItem::REASON_KEY_TAKEN], [$conflict->targetId, $conflict->reason]);
        // Archivovat: řádek nese popisek své položky — i položky mimo snímek.
        $archive = $diff->items(AreaDiffGroup::Archive);
        $this->assertSame(['Label H', 8], [$archive[0]->label, $archive[0]->targetId]);
        $this->assertSame(['Label I', 9], [$archive[1]->label, $archive[1]->targetId]);
    }

    // ── Závislé záznamy (#185 etapa 3b) ─────────────────────────────────────

    private const MONTHS = 'fiscal_months';

    /** @return array{key: string, values: array<string, mixed>} závislý řádek od konektoru */
    private static function month(string $key, string $begin, string $end, int $type = 1): array
    {
        return ['key' => $key, 'values' => ['period_type' => $type, 'date_begin' => $begin, 'date_end' => $end]];
    }

    /** @return array<string, mixed> řádek závislé tabulky v cíli; bez `$ref` patří lidem */
    private static function monthRow(int $id, int $year, ?string $ref, string $begin, string $end, int $type = 1, string $kind = self::KIND): array
    {
        return [
            'id' => $id,
            'fiscal_year' => $year,
            'period_type' => $type,
            'date_begin' => new \DateTimeImmutable($begin),
            'date_end' => new \DateTimeImmutable($end),
            'source_kind' => $ref === null ? null : $kind,
            'source_ref' => $ref,
        ];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $months
     */
    private function diffWithMonths(array $entries, array $rows, array $months): AreaDiff
    {
        return AreaDiff::compute(
            $entries,
            $rows,
            self::KIND,
            'code',
            'docState',
            [70, 90],
            [new PlanChild(self::MONTHS, 'fiscal_year')],
            [self::MONTHS => $months],
        );
    }

    /** @return array<string, list<string>> skupina závislých řádků → `klíč položky/klíč řádku` */
    private static function childKeys(AreaDiff $diff): array
    {
        $keys = [];
        foreach (AreaDiffGroup::children() as $group) {
            foreach ($diff->items($group) as $item) {
                $keys[$group->value][] = $item->sourceKey . '/' . $item->childKey;
            }
        }
        return $keys;
    }

    public function testChildRowsOfANewRecordAreAllCreated(): void
    {
        $entry = $this->entry('A') + ['create_children' => [self::MONTHS => [
            self::month('A-01', '2023-01-01', '2023-01-31'),
            self::month('A-02', '2023-02-01', '2023-02-28'),
        ]]];
        // Řádky se stejným klíčem pod jiným rokem se nepárují — rok A v cíli ještě není.
        $diff = $this->diffWithMonths([$entry], [], [self::monthRow(50, 9, 'A-01', '2023-01-01', '2023-01-31')]);

        $this->assertSame(['childCreate' => ['A/A-01', 'A/A-02']], self::childKeys($diff));
        $create = $diff->items(AreaDiffGroup::ChildCreate)[0];
        $this->assertSame([self::MONTHS, 'A-01', null, null], [$create->childTable, $create->childKey, $create->parentId, $create->targetId]);
        $this->assertSame(['period_type' => 1, 'date_begin' => '2023-01-01', 'date_end' => '2023-01-31'], $create->values);
        // Položka plánu se jmenuje po nadřazeném záznamu — nález se ukáže u roku.
        $this->assertSame(['Label A', 'A', 'A-01'], [$create->label, $create->key, $create->childKey]);
        $this->assertSame(3, $diff->operations());
        $this->assertSame([self::MONTHS => ['childCreate' => 2]], $diff->childCounts());
    }

    /** Závislý řádek v koši člověk smazal: zmizelý není nález, dodávaný se páruje dál. */
    public function testTrashedChildRowIsNotAVanishedOne(): void
    {
        $entry = $this->entry('A') + ['create_children' => [self::MONTHS => [
            self::month('A-01', '2023-01-01', '2023-01-31'),
            self::month('A-02', '2023-02-01', '2023-02-15'),
        ]]];
        $months = [
            self::monthRow(10, 2, 'A-01', '2023-01-01', '2023-01-31') + ['docState' => 90],   // v koši, zdroj ho dodává
            self::monthRow(11, 2, 'A-02', '2023-02-01', '2023-02-28') + ['docState' => 90],   // v koši, zdroj ho dodává jinak
            self::monthRow(12, 2, 'A-C', '2023-12-31', '2023-12-31', 2) + ['docState' => 90], // v koši, zdroj ho nedodává
            self::monthRow(13, 2, 'A-D', '2023-12-30', '2023-12-30', 2) + ['docState' => 70], // v archivu, zdroj ho nedodává
            self::monthRow(14, 2, 'A-E', '2023-12-29', '2023-12-29', 2) + ['docState' => 40], // živý, zdroj ho nedodává
        ];
        $compute = fn (array $childTrash): AreaDiff => AreaDiff::compute(
            [$entry],
            [$this->row(2, 'A', 'A')],
            self::KIND,
            'code',
            'docState',
            [70, 90],
            [new PlanChild(self::MONTHS, 'fiscal_year')],
            [self::MONTHS => $months],
            childTrash: $childTrash,
        );

        // Řádek v koši se nezakládá znovu a zmizelý v koši nález není; archiv koš není.
        $diff = $compute([self::MONTHS => ['column' => 'docState', 'states' => [90]]]);
        $this->assertSame(['childUpdate' => ['A/A-02'], 'childGone' => ['A/A-D', 'A/A-E']], self::childKeys($diff));
        $this->assertSame([1, 2], [$diff->operations(), $diff->findings()]);

        // Tabulka bez koše: zmizelý řádek je nález v jakémkoli stavu.
        $this->assertSame(
            ['childUpdate' => ['A/A-02'], 'childGone' => ['A/A-C', 'A/A-D', 'A/A-E']],
            self::childKeys($compute([])),
        );
    }

    public function testChildRowsArePairedByLineageUnderTheirParent(): void
    {
        $children = [self::MONTHS => [
            self::month('A-O', '2023-01-01', '2023-01-01', 0),      // beze změny
            self::month('A-01', '2023-01-01', '2023-01-15'),        // zkrácený → aktualizovat
            self::month('A-01B', '2023-01-16', '2023-01-31'),       // nový → založit
        ]];
        $rows = [$this->row(2, 'A', 'A'), $this->row(3, 'B', 'B', 'Old name'), $this->row(4, 'C', 'C', state: 70), $this->row(5, 'D', 'D')];
        $months = [
            self::monthRow(10, 2, 'A-O', '2023-01-01', '2023-01-01', 0),
            self::monthRow(11, 2, 'A-01', '2023-01-01', '2023-01-31'),
            self::monthRow(12, 2, 'A-C', '2023-12-31', '2023-12-31', 2),   // zdroj ho už nedodává
            self::monthRow(13, 2, null, '2023-06-01', '2023-06-30'),       // ručně doplněný — ignoruje se
            self::monthRow(14, 2, 'A-X', '2023-07-01', '2023-07-31', 1, 'import.other'), // cizí původ — ignoruje se
            self::monthRow(20, 3, 'B-01', '2024-01-01', '2024-01-31'),
            self::monthRow(40, 5, 'D-01', '2022-01-01', '2022-01-31'),
        ];
        $diff = $this->diffWithMonths([
            $this->entry('A') + ['create_children' => $children],
            // Aktualizovaný nadřazený záznam: měsíc beze změny, druhý chybí v cíli.
            $this->entry('B', ['code' => 'B', 'name' => 'New name']) + ['create_children' => [self::MONTHS => [
                self::month('B-01', '2024-01-01', '2024-01-31'),
                self::month('B-02', '2024-02-01', '2024-02-29'),
            ]]],
            // Obnovovaný nadřazený záznam se srovnává také.
            $this->entry('C') + ['create_children' => [self::MONTHS => [self::month('C-01', '2025-01-01', '2025-01-31')]]],
            // Archivovaný nadřazený záznam (položka už není „založit“) své řádky nesrovnává.
            $this->entry('D', action: 'skip') + ['create_children' => null],
        ], $rows, $months);

        $this->assertSame([
            'childCreate' => ['A/A-01B', 'B/B-02', 'C/C-01'],
            'childUpdate' => ['A/A-01'],
            'childGone' => ['A/A-C'],
        ], self::childKeys($diff));
        $this->assertSame(['update' => ['B'], 'archive' => ['D'], 'restore' => ['C'], 'unchanged' => ['A']], array_diff_key(self::keys($diff), self::childKeys($diff)));

        $update = $diff->items(AreaDiffGroup::ChildUpdate)[0];
        $this->assertSame([11, 2, ['date_end' => '2023-01-15']], [$update->targetId, $update->parentId, $update->values]);
        $gone = $diff->items(AreaDiffGroup::ChildGone)[0];
        $this->assertSame([12, 2, 'A-C', self::MONTHS], [$gone->targetId, $gone->parentId, $gone->childKey, $gone->childTable]);
        $this->assertSame(2, $diff->items(AreaDiffGroup::ChildCreate)[0]->parentId);

        $this->assertSame([self::MONTHS => ['childCreate' => 3, 'childUpdate' => 1, 'childGone' => 1]], $diff->childCounts());
        // Zápisy: aktualizace B, archivace D, obnova C + 4 závislé řádky; zmizelý řádek je nález.
        $this->assertSame(7, $diff->operations());
        $this->assertSame(1, $diff->findings());
    }

    /** Zmizelý závislý řádek sám drží oblast nevyrovnanou — Převést ho nemaže. */
    public function testGoneChildRowKeepsTheAreaUnsettled(): void
    {
        $entry = $this->entry('A') + ['create_children' => [self::MONTHS => [self::month('A-01', '2023-01-01', '2023-01-31')]]];
        $rows = [$this->row(2, 'A', 'A')];

        $settled = $this->diffWithMonths([$entry], $rows, [self::monthRow(10, 2, 'A-01', '2023-01-01', '2023-01-31')]);
        $this->assertTrue($settled->isSettled());
        $this->assertSame([], $settled->childCounts());

        $gone = $this->diffWithMonths([$entry], $rows, [
            self::monthRow(10, 2, 'A-01', '2023-01-01', '2023-01-31'),
            self::monthRow(11, 2, 'A-02', '2023-02-01', '2023-02-28'),
        ]);
        $this->assertSame([0, 1], [$gone->operations(), $gone->findings()]);
        $this->assertFalse($gone->isSettled());

        // Oblast bez závislých tabulek v plánu řádky nečte ani nesrovnává.
        $plain = AreaDiff::compute([$entry], $rows, self::KIND, 'code', 'docState', [70, 90]);
        $this->assertTrue($plain->isSettled());
    }

    // ── Odkaz, který smí zůstat prázdný (#225 D7) ──────────────────────────

    public function testReferenceThatMayStayEmptyNeverOverwritesAFilledColumn(): void
    {
        $withAccount = fn (array $entry, ?int $account, array $marks): array => ['create_values' => $entry['create_values'] + ($account === null ? [] : ['account' => $account])] + $marks + $entry;
        $row = fn (int $id, string $code, ?int $account): array => $this->row($id, $code, $code) + ['account' => $account];

        // Bez rozhodnutí: sloupec v hodnotách není — nový řádek ho má prázdný,
        // existující se neporovnává; vyplněný účet je hodnota doplněná ručně.
        $undecided = [AreaDiff::SOFT_EMPTY => ['account' => true]];
        $diff = $this->diff([
            $withAccount($this->entry('A'), null, $undecided),
            $withAccount($this->entry('B'), null, $undecided),
            $withAccount($this->entry('C'), null, $undecided),
        ], [$row(2, 'B', null), $row(3, 'C', 77)]);
        $this->assertSame(['create' => ['A'], 'unchanged' => ['B', 'C']], self::keys($diff));
        $this->assertArrayNotHasKey('account', $diff->items(AreaDiffGroup::Create)[0]->values);
        $this->assertSame(1, $diff->keptValues());

        // Vyřešený odkaz: zapíše se při založení a do prázdného sloupce;
        // vyplněný sloupec se nemění — ani když rozhodnutí říká jiný účet.
        $resolved = [AreaDiff::FILL_ONLY => ['account' => true]];
        $diff = $this->diff([
            $withAccount($this->entry('A'), 5, $resolved),
            $withAccount($this->entry('B'), 5, $resolved),
            $withAccount($this->entry('C'), 5, $resolved),
            $withAccount($this->entry('D'), 5, $resolved),
        ], [$row(2, 'B', null), $row(3, 'C', 77), $row(4, 'D', 5)]);
        $this->assertSame(['create' => ['A'], 'update' => ['B'], 'unchanged' => ['C', 'D']], self::keys($diff));
        $this->assertSame(5, $diff->items(AreaDiffGroup::Create)[0]->values['account']);
        $this->assertSame(['account' => 5], $diff->items(AreaDiffGroup::Update)[0]->values);
        $this->assertSame(1, $diff->keptValues(), 'jen účet, který se od rozhodnutí liší');

        // Bez značky se účet srovnává jako každá jiná hodnota.
        $plain = $this->diff([$withAccount($this->entry('C'), 5, [])], [$row(3, 'C', 77)]);
        $this->assertSame(['update' => ['C']], self::keys($plain));
        $this->assertSame([0, 0], [$plain->keptValues(), $plain->skippedChildren()]);
    }

    public function testChildRowSkippedForAnEmptyReferenceIsNeitherCreatedNorGone(): void
    {
        // Řádek A-02 konektor dodal, ale jeho odkaz smí zůstat prázdný a rozhodnutý není:
        // čtečka ho z hodnot vypustila a položka si ho pamatuje.
        $entry = $this->entry('A') + [
            'create_children' => [self::MONTHS => [self::month('A-01', '2023-01-01', '2023-01-31')]],
            AreaDiff::SKIPPED_CHILDREN => [self::MONTHS => ['A-02' => true]],
        ];
        $rows = [$this->row(2, 'A', 'A')];

        // V cíli ještě není — nezakládá se a není to nález.
        $fresh = $this->diffWithMonths([$entry], $rows, [self::monthRow(10, 2, 'A-01', '2023-01-01', '2023-01-31')]);
        $this->assertTrue($fresh->isSettled());
        $this->assertSame(1, $fresh->skippedChildren());

        // V cíli už je (odkaz býval rozhodnutý) — zůstává a „nezmizel“.
        $kept = $this->diffWithMonths([$entry], $rows, [
            self::monthRow(10, 2, 'A-01', '2023-01-01', '2023-01-31'),
            self::monthRow(11, 2, 'A-02', '2023-02-01', '2023-02-28'),
        ]);
        $this->assertTrue($kept->isSettled());
        $this->assertSame([], self::childKeys($kept));

        // Nový nadřazený záznam: zakládá se jen řádek s odkazem.
        $new = $this->diffWithMonths([$entry], [], []);
        $this->assertSame(['childCreate' => ['A/A-01']], self::childKeys($new));
        $this->assertSame(1, $new->skippedChildren());
    }

    public function testBlockedCreateIsAFindingWithTheTextOfTheConnector(): void
    {
        $blocked = ['create_values' => null, 'create_blocked' => 'Months are incomplete.'];
        $diff = $this->diffWithMonths([
            array_merge($this->entry('A'), $blocked),                  // v cíli ještě není
            array_merge($this->entry('B'), $blocked),                  // v cíli už je — řádek zůstává
            array_merge($this->entry('C', action: 'skip'), $blocked),  // nepřevádí se — blokace nevadí
            array_merge($this->entry('D', state: 'proposed'), $blocked),
        ], [$this->row(3, 'B', 'B')], [self::monthRow(10, 3, 'B-01', '2023-01-01', '2023-01-31')]);

        $this->assertSame(['toDecide' => ['D'], 'blocked' => ['A', 'B']], self::keys($diff));
        [$a, $b] = $diff->items(AreaDiffGroup::Blocked);
        $this->assertSame([null, 'Months are incomplete.'], [$a->targetId, $a->reason]);
        $this->assertSame(3, $b->targetId);
        // Blokace není zápis ani konflikt, ale oblast s ní vyrovnaná není.
        $this->assertSame([0, 0, 2], [$diff->operations(), $diff->count(AreaDiffGroup::Conflict), $diff->findings()]);
        $this->assertFalse($diff->isSettled());
    }

    // ── Odkazy v hodnotách (#185 D102, D103) ────────────────────────────────

    private static function open(string $column, string $key, string $reason = UnresolvedReference::NOT_CONVERTED): UnresolvedReference
    {
        return new UnresolvedReference($column, ValueReference::parse(['map' => 'accounts', 'key' => $key]), $reason, 'accounts', area: 'accounts');
    }

    /** Vyřešený odkaz je id: shodné s řádkem = beze změny, jiné = aktualizace. */
    public function testResolvedReferenceIsComparedAsAnId(): void
    {
        $rows = [
            $this->row(1, 'A', 'A') + ['account' => 7],
            $this->row(2, 'B', 'B') + ['account' => '7'],
            $this->row(3, 'C', 'C') + ['account' => 8],
            $this->row(4, 'D', 'D') + ['account' => null],
        ];
        $entry = fn (string $key): array => $this->entry($key, ['code' => $key, 'name' => "Name {$key}", 'account' => 7]);
        $diff = $this->diff([$entry('A'), $entry('B'), $entry('C'), $entry('D')], $rows);

        $this->assertSame(['update' => ['C', 'D'], 'unchanged' => ['A', 'B']], self::keys($diff));
        $this->assertSame(['account' => 7], $diff->items(AreaDiffGroup::Update)[0]->values);
    }

    /** Položka s nevyřešeným odkazem se nezakládá ani neaktualizuje a její řádek zůstává. */
    public function testUnresolvedReferenceIsAFindingAndTheRowStays(): void
    {
        $reference = ['map' => 'accounts', 'key' => '799'];
        $values = static fn (string $key, string $name): array => ['code' => $key, 'name' => $name, 'account' => $reference];
        $diff = AreaDiff::compute(
            [
                $this->entry('A', $values('A', 'Name A')),      // v cíli ještě není
                $this->entry('B', $values('B', 'New name')),    // v cíli je a liší se — zůstává
                $this->entry('C', $values('C', 'Name C'), action: 'skip'),   // nepřevádí se — odkaz nevadí
                $this->entry('D', $values('D', 'Name D'), state: 'proposed'),
                $this->entry('E'),
            ],
            [$this->row(2, 'B', 'B', 'Old name') + ['account' => 5], $this->row(3, 'C', 'C')],
            self::KIND,
            'code',
            'docState',
            [70, 90],
            unresolved: [
                'A' => ['values' => [self::open('account', '799')], 'children' => []],
                'B' => ['values' => [self::open('account', '799'), self::open('other', '800', UnresolvedReference::UNDECIDED)], 'children' => []],
            ],
        );

        $this->assertSame(
            ['toDecide' => ['D'], 'create' => ['E'], 'archive' => ['C'], 'unresolved' => ['A', 'B']],
            self::keys($diff),
        );
        [$a, $b] = $diff->items(AreaDiffGroup::Unresolved);
        $this->assertSame([null, 'A', 1], [$a->targetId, $a->key, count($a->unresolved)]);
        $this->assertSame([2, 'B', ['account', 'other']], [$b->targetId, $b->key, array_map(static fn (UnresolvedReference $open): string => $open->column, $b->unresolved)]);
        $this->assertSame([], $b->values);
        // Nález není zápis ani konflikt, ale oblast s ním vyrovnaná není.
        $this->assertSame([2, 0, 2], [$diff->operations(), $diff->count(AreaDiffGroup::Conflict), $diff->findings()]);
        $this->assertFalse($diff->isSettled());
    }

    /** Závislý řádek s nevyřešeným odkazem se přeskočí, ostatní řádky položky se srovnají. */
    public function testUnresolvedChildRowIsSkippedAndTheOthersAreCompared(): void
    {
        $children = [self::MONTHS => [
            self::month('A-01', '2023-01-01', '2023-01-15'),   // v cíli je a liší se — zůstává
            self::month('A-02', '2023-02-01', '2023-02-28'),   // v cíli není — nezakládá se
            self::month('A-03', '2023-03-01', '2023-03-15'),   // bez odkazu → aktualizovat
            self::month('A-04', '2023-04-01', '2023-04-30'),   // bez odkazu → založit
        ]];
        $open = [self::MONTHS => ['A-01' => [self::open('account', '799')], 'A-02' => [self::open('account', '799')]]];
        $diff = AreaDiff::compute(
            [$this->entry('A') + ['create_children' => $children], $this->entry('B') + ['create_children' => [self::MONTHS => [
                self::month('B-01', '2024-01-01', '2024-01-31'),
            ]]]],
            [$this->row(2, 'A', 'A')],
            self::KIND,
            'code',
            'docState',
            [70, 90],
            [new PlanChild(self::MONTHS, 'fiscal_year')],
            [self::MONTHS => [
                self::monthRow(10, 2, 'A-01', '2023-01-01', '2023-01-31'),
                self::monthRow(11, 2, 'A-03', '2023-03-01', '2023-03-31'),
            ]],
            // Řádek nové položky: nadřazený záznam se založí, řádek s odkazem ne.
            ['A' => ['values' => [], 'children' => $open], 'B' => ['children' => [self::MONTHS => ['B-01' => [self::open('account', '799')]]]]],
        );

        $this->assertSame([
            'childCreate' => ['A/A-04'],
            'childUpdate' => ['A/A-03'],
            'childUnresolved' => ['A/A-01', 'A/A-02', 'B/B-01'],
        ], self::childKeys($diff));
        $this->assertSame(['create' => ['B'], 'unchanged' => ['A']], array_diff_key(self::keys($diff), self::childKeys($diff)));
        [$first, $second, $third] = $diff->items(AreaDiffGroup::ChildUnresolved);
        // Řádek, který v cíli je, není „zmizelý“ — jen se nesrovnává.
        $this->assertSame([10, 2, self::MONTHS, 'A-01'], [$first->targetId, $first->parentId, $first->childTable, $first->childKey]);
        $this->assertSame([null, 2], [$second->targetId, $second->parentId]);
        $this->assertSame([null, null, 1], [$third->targetId, $third->parentId, count($third->unresolved)]);
        $this->assertSame([3, 3], [$diff->operations(), $diff->findings()]);
        $this->assertSame([self::MONTHS => ['childCreate' => 1, 'childUpdate' => 1, 'childUnresolved' => 3]], $diff->childCounts());
    }

    /** Blokace konektoru má přednost — nevyřešený odkaz blokované položky se nehlásí. */
    public function testBlockedEntryDoesNotReportItsUnresolvedReferences(): void
    {
        $diff = AreaDiff::compute(
            [array_merge($this->entry('A'), ['create_blocked' => 'Months are incomplete.'])],
            [],
            self::KIND,
            'code',
            'docState',
            [70, 90],
            unresolved: ['A' => ['values' => [self::open('account', '799')], 'children' => []]],
        );

        $this->assertSame(['blocked' => ['A']], self::keys($diff));
        $this->assertSame(1, $diff->findings());
    }

    public function testSettledAreaHasNothingToWrite(): void
    {
        $diff = $this->diff(
            [$this->entry('A'), $this->entry('B', action: 'skip'), $this->entry('C', action: 'map')],
            [$this->row(1, 'A', 'A'), $this->row(2, 'B')],
        );

        $this->assertSame(['unchanged' => ['A']], self::keys($diff));
        $this->assertSame(0, $diff->operations());
        $this->assertTrue($diff->isSettled());
        // Prázdná oblast je srovnaná také.
        $this->assertTrue($this->diff([], [])->isSettled());
    }

    public function testRowsArePairedByLineageNotByKey(): void
    {
        $diff = $this->diff(
            [$this->entry('1', ['code' => 'A', 'name' => 'Name A']), $this->entry('2', ['code' => 'B', 'name' => 'Name B'])],
            [
                $this->row(1, 'A', '1'),
                // Stejný klíč ve zdroji, jiný druh zdroje — řádek převodníku tohoto zdroje to není.
                $this->row(2, 'B', '2', kind: 'import.otherSystem'),
            ],
        );

        $this->assertSame(['conflict' => ['2'], 'unchanged' => ['1']], self::keys($diff));
        $this->assertSame(AreaDiffItem::REASON_KEY_TAKEN, $diff->items(AreaDiffGroup::Conflict)[0]->reason);
    }

    public function testAreaPairsOnlyRowsOfItsOwnMap(): void
    {
        // Dvě mapy nad jednou tabulkou s disjunktními klíči (D79): vlastní
        // firma (klíč 1) a ostatní osoby (klíče 2, 3). Cíl je společný.
        $rows = [
            $this->row(1, 'OWN', '1'),
            $this->row(2, 'P2', '2'),
            $this->row(3, 'P3', '3', 'Old name'),
        ];
        $own = $this->diff([$this->entry('1', ['code' => 'OWN', 'name' => 'Name OWN'])], $rows);
        $others = $this->diff([
            $this->entry('2', ['code' => 'P2', 'name' => 'Name P2']),
            $this->entry('3', ['code' => 'P3', 'name' => 'Name P3']),
        ], $rows);

        // Každá oblast vidí jen své řádky a žádná nenavrhne archivovat cizí.
        $this->assertSame(['unchanged' => ['1']], self::keys($own));
        $this->assertTrue($own->isSettled());
        $this->assertSame(['update' => ['3'], 'unchanged' => ['2']], self::keys($others));
        $this->assertSame(0, $others->count(AreaDiffGroup::Archive));

        // Mapa bez položek nemá žádné řádky s původem.
        $this->assertTrue($this->diff([], $rows)->isSettled());

        // Cizí řádek, který drží klíč „založit“ této oblasti, je konflikt — ne archivace.
        $taken = $this->diff([$this->entry('9', ['code' => 'OWN', 'name' => 'Name OWN'])], $rows);
        $this->assertSame(['conflict' => ['9']], self::keys($taken));
        $this->assertSame([AreaDiffItem::REASON_KEY_TAKEN, 1], [
            $taken->items(AreaDiffGroup::Conflict)[0]->reason,
            $taken->items(AreaDiffGroup::Conflict)[0]->targetId,
        ]);

        // Položka mimo snímek zůstává položkou mapy — její řádek se archivuje.
        $gone = $this->diff([$this->entry('1', present: 0)], $rows);
        $this->assertSame(['archive' => ['1']], self::keys($gone));
    }

    public function testConflicts(): void
    {
        $diff = $this->diff([
            $this->entry('A'),                                       // klíč drží řádek v koši bez původu
            $this->entry('B', ['code' => 'B2', 'name' => 'Name B']), // řádek položky má jiný klíč
            $this->entry('C', ['name' => 'No key']),                 // konektor nedal klíč
            $this->entry('D', ['code' => 'X', 'name' => 'First']),
            $this->entry('E', ['code' => 'X', 'name' => 'Second']),  // dvě položky zakládají stejný klíč
            $this->entry('F', ['code' => 'G', 'name' => 'Name']),    // klíč drží řádek jiné oblasti
        ], [
            $this->row(1, 'A', state: 90),
            $this->row(2, 'B', 'B'),
            $this->row(7, 'G', 'G'),
        ]);

        $reasons = [];
        foreach ($diff->items(AreaDiffGroup::Conflict) as $item) {
            $reasons[$item->sourceKey] = [$item->reason, $item->targetId];
        }
        $this->assertSame([
            'A' => [AreaDiffItem::REASON_KEY_TAKEN, 1],
            'B' => [AreaDiffItem::REASON_KEY_CHANGED, 2],
            'C' => [AreaDiffItem::REASON_NO_VALUES, null],
            'E' => [AreaDiffItem::REASON_KEY_TAKEN, null],
            'F' => [AreaDiffItem::REASON_KEY_TAKEN, 7],
        ], $reasons);
        // První z dvojice se založí; řádek s klíčem mimo mapu oblasti nepatří (D79).
        $this->assertSame(['D'], self::keys($diff)['create']);
        $this->assertArrayNotHasKey('archive', self::keys($diff));
        $this->assertFalse($diff->isSettled());
    }

    public function testTrashedRowOfTheConverterIsRestoredNotCreatedAgain(): void
    {
        $diff = $this->diff(
            [$this->entry('A', ['code' => 'A', 'name' => 'Renamed']), $this->entry('B', action: 'skip')],
            [$this->row(1, 'A', 'A', state: 90), $this->row(2, 'B', 'B', state: 90)],
        );

        // Koš se bere jako archiv: obnova nese i změněné hodnoty, zahozený nechtěný řádek je v klidu.
        $this->assertSame(['restore' => ['A']], self::keys($diff));
        $this->assertSame(['name' => 'Renamed'], $diff->items(AreaDiffGroup::Restore)[0]->values);
    }

    /**
     * Položka držená v archivu (#185 D142) — zdroj hodnotu vede v archivu.
     *
     * @return array<string, mixed>
     */
    private function held(string $key, ?array $values = null): array
    {
        return ['create_archived' => 1] + $this->entry($key, $values);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $rows
     */
    private function diffWithTrash(array $entries, array $rows): AreaDiff
    {
        return AreaDiff::compute($entries, $rows, self::KIND, 'code', 'docState', [70, 90], trashStates: [90]);
    }

    public function testValueHeldInTheArchiveIsCreatedThere(): void
    {
        $diff = $this->diffWithTrash([$this->held('A'), $this->entry('B')], []);

        $this->assertSame(['create' => ['A', 'B']], self::keys($diff));
        [$a, $b] = $diff->items(AreaDiffGroup::Create);
        $this->assertTrue($a->archived);
        $this->assertFalse($b->archived);
    }

    public function testArchivedRowOfAHeldValueIsNotRestored(): void
    {
        $diff = $this->diffWithTrash(
            [$this->held('A'), $this->held('B', ['code' => 'B', 'name' => 'Renamed'])],
            [$this->row(1, 'A', 'A', state: 70), $this->row(2, 'B', 'B', state: 70)],
        );

        // V archivu je řádek doma: beze změny, nebo jen aktualizace hodnot.
        $this->assertSame(['update' => ['B'], 'unchanged' => ['A']], self::keys($diff));
        $this->assertSame(['name' => 'Renamed'], $diff->items(AreaDiffGroup::Update)[0]->values);
        $this->assertSame(70, $diff->items(AreaDiffGroup::Update)[0]->targetState);
        // Vyrovnaný je jen cíl bez aktualizace.
        $this->assertTrue($this->diffWithTrash([$this->held('A')], [$this->row(1, 'A', 'A', state: 70)])->isSettled());
    }

    public function testLiveRowOfAHeldValueIsArchivedWithItsChanges(): void
    {
        $diff = $this->diffWithTrash(
            [$this->held('A'), $this->held('B', ['code' => 'B', 'name' => 'Renamed'])],
            [$this->row(1, 'A', 'A'), $this->row(2, 'B', 'B', state: 80)],
        );

        $this->assertSame(['archive' => ['A', 'B']], self::keys($diff));
        [$a, $b] = $diff->items(AreaDiffGroup::Archive);
        $this->assertSame([], $a->values);
        $this->assertSame(40, $a->targetState);
        $this->assertTrue($a->archived);
        $this->assertSame(['name' => 'Renamed'], $b->values);
        $this->assertSame(80, $b->targetState);
        $this->assertFalse($diff->isSettled());
    }

    public function testTrashedRowOfAHeldValueGoesBackToTheArchive(): void
    {
        $diff = $this->diffWithTrash(
            [$this->held('A', ['code' => 'A', 'name' => 'Renamed'])],
            [$this->row(1, 'A', 'A', state: 90)],
        );

        $this->assertSame(['restore' => ['A']], self::keys($diff));
        $item = $diff->items(AreaDiffGroup::Restore)[0];
        $this->assertTrue($item->archived);
        $this->assertSame(90, $item->targetState);
        $this->assertSame(['name' => 'Renamed'], $item->values);
    }

    public function testValueNotHeldInTheArchiveBehavesAsBefore(): void
    {
        // Bez příznaku se archivovaný řádek i řádek v koši obnovuje a živý zůstává.
        $diff = $this->diffWithTrash(
            [$this->entry('A'), $this->entry('B'), $this->entry('C'), ['create_archived' => 0] + $this->entry('D')],
            [$this->row(1, 'A', 'A', state: 70), $this->row(2, 'B', 'B', state: 90), $this->row(3, 'C', 'C'), $this->row(4, 'D', 'D', state: 70)],
        );

        $this->assertSame(['restore' => ['A', 'B', 'D'], 'unchanged' => ['C']], self::keys($diff));
        foreach ($diff->items(AreaDiffGroup::Restore) as $item) {
            $this->assertFalse($item->archived);
        }
    }

    public function testHeldValueThatIsNoLongerWantedStaysInTheArchive(): void
    {
        // Rozhodnutí „nepřevádět“: živý řádek se archivuje, archivovaný je v klidu.
        $skip = fn (string $key): array => ['create_archived' => 1] + $this->entry($key, action: 'skip');
        $diff = $this->diffWithTrash(
            [$skip('A'), $skip('B')],
            [$this->row(1, 'A', 'A'), $this->row(2, 'B', 'B', state: 70)],
        );

        $this->assertSame(['archive' => ['A']], self::keys($diff));
        $this->assertFalse($diff->items(AreaDiffGroup::Archive)[0]->archived);
    }

    public function testTableWithoutStatesNeverArchivesTwice(): void
    {
        $diff = AreaDiff::compute([$this->entry('A', action: 'skip')], [$this->row(1, 'A', 'A')], self::KIND, 'code');

        $this->assertSame(['archive' => ['A']], self::keys($diff));
        $this->assertNull($diff->items(AreaDiffGroup::Archive)[0]->targetState);
    }

    public function testValuesAreComparedLoosely(): void
    {
        $same = [
            ['Name', 'Name'], [' Name ', 'Name'], ['', null], [null, ''], [null, null],
            [5, '5'], ['5', 5], [1.5, '1.50'], [true, 1], [false, 0], [0, '0'],
            ['2024-01-01', new \DateTimeImmutable('2024-01-01 00:00:00')],
            ['2024-01-01 10:20:30', new \DateTimeImmutable('2024-01-01 10:20:30')],
            ['czk', 'czk'],
        ];
        foreach ($same as [$wanted, $stored]) {
            $this->assertTrue(AreaDiff::same($wanted, $stored), var_export([$wanted, $stored], true));
        }
        $different = [
            ['Name', 'name'], ['0100', '100'], ['5', '5.0'], [0, null], [false, null], ['A', null],
            ['2024-01-02', new \DateTimeImmutable('2024-01-01')], [1, 2],
        ];
        foreach ($different as [$wanted, $stored]) {
            $this->assertFalse(AreaDiff::same($wanted, $stored), var_export([$wanted, $stored], true));
        }

        // Rozdíl jen ve sloupcích, které řádek má; klíč a id se neporovnávají.
        $this->assertSame(
            ['name' => 'New', 'order_pos' => 20],
            AreaDiff::changes(
                ['id' => 99, 'code' => 'B', 'name' => 'New', 'order_pos' => 20, 'currency' => 'czk', 'unknown' => 'x'],
                ['id' => 1, 'code' => 'A', 'name' => 'Old', 'order_pos' => '10', 'currency' => 'czk'],
                'code',
            ),
        );
    }

    // ── Oblast se stromem (#185 D123) ───────────────────────────────────────

    /** Čekající odkaz sloupce stromu na položku vlastní mapy, která se teprve založí. */
    private static function pending(string $key): PendingReference
    {
        return new PendingReference(ValueReference::parse(['map' => 'places', 'key' => $key]), $key, "Label {$key}", 'places', 'places');
    }

    /** @return array<string, mixed> položka stromu se schváleným „založit“ */
    private function node(string $key, int|PendingReference|null $parent = null, string $name = ''): array
    {
        return $this->entry($key, ['code' => $key, 'name' => $name === '' ? "Name {$key}" : $name, 'parent' => $parent]);
    }

    /** @return array<string, mixed> řádek stromu v cíli s původem položky */
    private function nodeRow(int $id, string $key, ?int $parent = null, int $state = 40): array
    {
        return $this->row($id, $key, $key, state: $state) + ['parent' => $parent];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param list<array<string, mixed>> $rows
     * @param array<string, array{values?: list<UnresolvedReference>}> $unresolved
     */
    private function tree(array $entries, array $rows = [], array $unresolved = []): AreaDiff
    {
        return AreaDiff::compute($entries, $rows, self::KIND, 'code', 'docState', [70, 90], unresolved: $unresolved, treeColumn: 'parent');
    }

    /** @return array<string, array{0: string, 1: string}> klíč položky → [důvod, popisek nadřazené] */
    private static function treeFindings(AreaDiff $diff): array
    {
        $findings = [];
        foreach ($diff->items(AreaDiffGroup::Unresolved) as $item) {
            $findings[$item->sourceKey] = [$item->unresolved[0]->reason, (string) $item->unresolved[0]->label];
        }
        return $findings;
    }

    public function testChildOfARecordBeingCreatedKeepsWaitingForItsId(): void
    {
        $diff = $this->tree([$this->node('B'), $this->node('B1', self::pending('B')), $this->node('B1a', self::pending('B1'))]);

        $this->assertSame(['create' => ['B', 'B1', 'B1a']], self::keys($diff));
        [$root, $floor, $room] = $diff->items(AreaDiffGroup::Create);
        $this->assertNull($root->treeParent);
        $this->assertNull($root->values['parent']);
        $this->assertInstanceOf(PendingReference::class, $floor->values['parent']);
        $this->assertSame('B', $floor->treeParent?->key);
        $this->assertSame('B1', $room->treeParent?->key);
        $this->assertFalse($diff->isSettled());
    }

    public function testChildOfARestoredRecordGetsItsId(): void
    {
        $diff = $this->tree(
            [
                $this->node('B'),
                $this->node('new', self::pending('B')),
                $this->node('same', self::pending('B')),
                $this->node('moved', self::pending('B'), 'Renamed'),
                $this->node('alsoArchived', self::pending('B')),
            ],
            [
                $this->nodeRow(5, 'B', state: 70),
                $this->nodeRow(6, 'same', 5),
                $this->nodeRow(7, 'moved', 9),
                $this->nodeRow(8, 'alsoArchived', 5, 90),
            ],
        );

        $this->assertSame(
            ['create' => ['new'], 'update' => ['moved'], 'restore' => ['B', 'alsoArchived'], 'unchanged' => ['same']],
            self::keys($diff),
        );
        // Čekající odkaz je pryč — id obnovovaného řádku je běžná hodnota.
        $this->assertSame(5, $diff->items(AreaDiffGroup::Create)[0]->values['parent']);
        $this->assertSame(5, $diff->items(AreaDiffGroup::Create)[0]->treeParent);
        $this->assertSame(['name' => 'Renamed', 'parent' => 5], $diff->items(AreaDiffGroup::Update)[0]->values);
        $this->assertSame([], $diff->items(AreaDiffGroup::Restore)[1]->values);
        $this->assertSame(5, $diff->items(AreaDiffGroup::Unchanged)[0]->treeParent);
        $this->assertSame([], self::treeFindings($diff));
    }

    public function testExistingRowMovedUnderARecordBeingCreatedIsAnUpdate(): void
    {
        $diff = $this->tree(
            [$this->node('B'), $this->node('live', self::pending('B')), $this->node('archived', self::pending('B'))],
            [$this->nodeRow(6, 'live'), $this->nodeRow(7, 'archived', state: 70)],
        );

        $this->assertSame(['create' => ['B'], 'update' => ['live'], 'restore' => ['archived']], self::keys($diff));
        // Čekající odkaz je vždy změna — a jen ta.
        $update = $diff->items(AreaDiffGroup::Update)[0];
        $this->assertSame(['parent'], array_keys($update->values));
        $this->assertSame('B', $update->treeParent?->key);
        $this->assertSame('B', $diff->items(AreaDiffGroup::Restore)[0]->values['parent']->key);
    }

    public function testParentThatWillNotBeCreatedTakesItsWholeSubtree(): void
    {
        $account = static fn (string $key): array => ['values' => [self::open('kind', $key)]];
        $diff = $this->tree(
            [
                ['create_blocked' => 'No.'] + $this->node('blocked'),
                $this->node('open'),
                $this->node('taken'),
                $this->node('ok'),
                $this->node('b1', self::pending('blocked')),
                $this->node('b2', self::pending('b1')),
                $this->node('b3', self::pending('b2')),
                $this->node('o1', self::pending('open')),
                $this->node('t1', self::pending('taken')),
                $this->node('ok1', self::pending('ok')),
            ],
            [
                // Klíč `taken` drží řádek lidí; `o1` v cíli už je a zůstává, jak je.
                $this->row(1, 'taken') + ['parent' => null],
                $this->nodeRow(2, 'o1', 9),
            ],
            ['open' => $account('x')],
        );

        $this->assertSame([
            'create' => ['ok', 'ok1'],
            'conflict' => ['taken'],
            'blocked' => ['blocked'],
            'unresolved' => ['open', 'b1', 'b2', 'b3', 'o1', 't1'],
        ], self::keys($diff));
        $this->assertSame([
            'open' => [UnresolvedReference::NOT_CONVERTED, ''],
            'b1' => [UnresolvedReference::PARENT_NOT_CREATED, 'Label blocked'],
            'b2' => [UnresolvedReference::PARENT_NOT_CREATED, 'Label b1'],
            'b3' => [UnresolvedReference::PARENT_NOT_CREATED, 'Label b2'],
            'o1' => [UnresolvedReference::PARENT_NOT_CREATED, 'Label open'],
            't1' => [UnresolvedReference::PARENT_NOT_CREATED, 'Label taken'],
        ], self::treeFindings($diff));

        $kept = $diff->items(AreaDiffGroup::Unresolved)[4];
        $this->assertSame(['o1', 2, 'o1', 'parent'], [$kept->sourceKey, $kept->targetId, $kept->key, $kept->unresolved[0]->column]);
        $this->assertSame(0, $diff->count(AreaDiffGroup::Archive), 'řádek nevyřešené položky se nearchivuje');
    }

    public function testChildRowsOfAnUnresolvedTreeItemAreNotWritten(): void
    {
        $months = static fn (array $entry, string $key): array => $entry + ['create_children' => [self::MONTHS => [self::month($key, '2024-01-01', '2024-01-31')]]];
        $diff = AreaDiff::compute(
            [
                ['create_blocked' => 'No.'] + $this->node('blocked'),
                $months($this->node('child', self::pending('blocked')), 'child/1'),
                $months($this->node('ok'), 'ok/1'),
            ],
            [],
            self::KIND,
            'code',
            'docState',
            [70, 90],
            [new PlanChild(self::MONTHS, 'fiscal_year')],
            treeColumn: 'parent',
        );

        $this->assertSame(
            ['create' => ['ok'], 'childCreate' => ['ok'], 'blocked' => ['blocked'], 'unresolved' => ['child']],
            self::keys($diff),
        );
    }

    public function testChainThatReturnsToItselfIsACycle(): void
    {
        $diff = $this->tree([
            $this->node('A', self::pending('B')),
            $this->node('B', self::pending('A')),
            $this->node('self', self::pending('self')),
            $this->node('tail', self::pending('A')),
            $this->node('tail2', self::pending('tail')),
            $this->node('ok'),
        ]);

        $this->assertSame(['create' => ['ok'], 'unresolved' => ['A', 'B', 'self', 'tail', 'tail2']], self::keys($diff));
        $this->assertSame([
            'A' => [UnresolvedReference::CYCLE, 'Label B'],
            'B' => [UnresolvedReference::CYCLE, 'Label A'],
            'self' => [UnresolvedReference::CYCLE, 'Label self'],
            // Položka pod cyklem na něm není — její nadřazená jen nevznikne.
            'tail' => [UnresolvedReference::PARENT_NOT_CREATED, 'Label A'],
            'tail2' => [UnresolvedReference::PARENT_NOT_CREATED, 'Label tail'],
        ], self::treeFindings($diff));
    }

    public function testArchivedRowRemembersItsStoredParent(): void
    {
        $diff = $this->tree(
            [$this->node('B', null) , $this->entry('gone', action: 'skip'), $this->entry('gone1', action: 'skip')],
            [$this->nodeRow(1, 'B'), $this->nodeRow(2, 'gone', 1), $this->nodeRow(3, 'gone1', 2)],
        );

        $this->assertSame(['archive' => ['gone', 'gone1'], 'unchanged' => ['B']], self::keys($diff));
        $this->assertSame([1, 2], array_map(static fn (AreaDiffItem $item): mixed => $item->treeParent, $diff->items(AreaDiffGroup::Archive)));
    }

    public function testAreaWithoutATreeIgnoresTheTreeParent(): void
    {
        $diff = $this->diff([$this->entry('A')], [$this->row(1, 'A', 'A') + ['parent' => 5]]);
        $this->assertNull($diff->items(AreaDiffGroup::Unchanged)[0]->treeParent);
    }

    // ── Cíl neexistuje (#195 D151) ──────────────────────────────────────────

    /**
     * Schválené „zmapovat“, jehož cíl v cílové tabulce není, je nález:
     * Převést ho nevyřeší, oblast není vyrovnaná. Příznak dává čtečka;
     * položka mimo snímek ani návrh nález nedávají.
     */
    public function testApprovedMapToAMissingTargetIsAFinding(): void
    {
        $diff = $this->diff([
            $this->entry('K', action: 'map', targetRef: '@K', targetMissing: 1),             // cíl zmizel
            $this->entry('L', action: 'map', targetRef: '@L'),                               // cíl existuje
            $this->entry('M', action: 'map', targetRef: '@M', present: 0, targetMissing: 1), // mimo snímek — nepřevádí se
            $this->entry('N', action: 'map', targetRef: '', targetMissing: 1),               // bez platného cíle
            $this->entry('O', state: 'proposed', action: 'map', targetRef: '@O', targetMissing: 1), // jen návrh — k rozhodnutí
            $this->entry('P'),                                                               // „založit“ příznak nemá
        ], []);

        $this->assertSame(['toDecide' => ['O'], 'create' => ['P'], 'targetMissing' => ['K', 'N']], self::keys($diff));
        [$k, $n] = $diff->items(AreaDiffGroup::TargetMissing);
        $this->assertSame(['K', 'Label K', 1, null], [$k->key, $k->label, $k->entryId, $k->targetId]);
        $this->assertNull($n->key);
        $this->assertSame([1, 2], [$diff->operations(), $diff->findings()]);
        $this->assertFalse($diff->isSettled());
        $this->assertContains(AreaDiffGroup::TargetMissing, AreaDiffGroup::findings());

        // Text nálezu jmenuje cíl, ne položku (ta stojí v tabulce plánu vedle něj).
        $this->assertSame(
            'The target @K is not in the target table (or two records hold its key) — decide the entry again.',
            ConvertTelling::targetMissing(null, $k),
        );
        $this->assertSame('The entry has no valid target — decide it again.', ConvertTelling::targetMissing(null, $n));

        // Jen nálezy: oblast nemá co zapsat, vyrovnaná ale není.
        $only = $this->diff([$this->entry('K', action: 'map', targetRef: '@K', targetMissing: 1)], []);
        $this->assertSame([0, 1, false], [$only->operations(), $only->findings(), $only->isSettled()]);
    }
}
