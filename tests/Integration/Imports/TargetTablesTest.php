<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Maps\MapStore;

/**
 * Jediné pravidlo existence cíle položky mapy (#195 D151, U1): podmínka
 * `TargetTables::targetMissingCondition()` nad celou mapou jedním dotazem
 * říká totéž co `refProblem()` nad jednou položkou — cíl existuje, když
 * má v cílové tabulce právě jeden řádek s klíčem mimo koš.
 */
class TargetTablesTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';

    /** @return list<array{key: string, missing: int, ref: ?string, state: string, action: ?string}> */
    private function evaluate(string $table, int $mapId): array
    {
        [$sql, $args] = $this->targets()->targetMissingCondition($table, 'e');
        $rows = [];
        foreach ($this->db->fetchAll(
            'SELECT e.[source_key], e.[target_ref], e.[state], e.[action], (' . $sql . ') AS [missing]'
            . ' FROM [' . MapStore::ENTRIES . '] e WHERE e.[map] = %i ORDER BY e.[source_key]',
            ...[...$args, $mapId],
        ) as $row) {
            $rows[] = [
                'key' => str_replace($this->prefix, '', (string) $row['source_key']),
                'missing' => (int) $row['missing'],
                'ref' => $row['target_ref'] === null ? null : (string) $row['target_ref'],
                'state' => (string) $row['state'],
                'action' => $row['action'] === null ? null : (string) $row['action'],
            ];
        }
        return $rows;
    }

    public function testTheConditionSaysTheSameAsRefProblemForEveryEntry(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code, self::CC);
        $mapId = (int) $this->map(self::CC)['id'];
        $p = $this->prefix;

        // Cíl V pořádku, v archivu (existuje) a v koši (neexistuje).
        $this->targetCostCenter('A');
        $this->db->insertRow(self::COST_CENTERS, ['code' => $p . 'B', 'name' => 'Archived', 'docState' => 70, 'docStateMain' => 5]);
        $this->db->insertRow(self::COST_CENTERS, ['code' => $p . 'C', 'name' => 'Trashed', 'docState' => 90, 'docStateMain' => 4]);

        // Schválené „zmapovat“ s různými cíli: klíč → cíl, čeká se „neexistuje“.
        $cases = [
            'M1' => ['@' . $p . 'A', false],        // V pořádku
            'M2' => ['@' . $p . 'B', false],        // archiv
            'M3' => ['@' . $p . 'C', true],         // koš
            'M4' => ['@' . $p . 'Z', true],         // chybí
            'M5' => ['', true],                     // prázdný
            'M6' => [null, true],                   // žádný
            'M7' => ['@', true],                    // jen zavináč
            'M8' => ['@code:' . $p . 'A', true],    // hledání sloupcem — formát mapy nezná
            'M9' => [$p . 'A', true],               // klíč bez zavináče
        ];
        foreach ($cases as $key => [$ref]) {
            $this->store->insertEntry($mapId, $p . $key, ['state' => 'approved', 'action' => 'map', 'target_ref' => $ref]);
        }
        // Co podmínka nehodnotí: jiná akce nebo jen návrh — i s cílem, který chybí.
        $this->store->insertEntry($mapId, $p . 'N1', ['state' => 'approved', 'action' => 'create', 'target_ref' => '@' . $p . 'Z']);
        $this->store->insertEntry($mapId, $p . 'N2', ['state' => 'approved', 'action' => 'skip', 'target_ref' => null]);
        $this->store->insertEntry($mapId, $p . 'N3', ['state' => 'proposed', 'action' => 'map', 'target_ref' => '@' . $p . 'Z']);

        // Položky snímku (A–D) jsou jen návrhy, N1–N3 se nehodnotí.
        $expected = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'N1' => 0, 'N2' => 0, 'N3' => 0];
        foreach ($cases as $key => [, $missing]) {
            $expected[$key] = $missing ? 1 : 0;
        }
        ksort($expected);
        $actual = [];
        foreach ($this->evaluate(self::COST_CENTERS, $mapId) as $row) {
            $actual[$row['key']] = $row['missing'];
            // Totéž pravidlo jako kontrola jedné reference (`refProblem()`): jen u hodnocených položek.
            if ($row['state'] === 'approved' && $row['action'] === 'map') {
                $this->assertSame(
                    $row['missing'] === 1,
                    $this->targets()->refProblem(self::COST_CENTERS, (string) $row['ref']) !== null,
                    "refProblem × podmínka: {$row['key']}",
                );
            }
        }
        ksort($actual);
        $this->assertSame($expected, $actual);

        // Počet pro oblast bez plánu (způsob „ručně“): jen položky ve snímku.
        $reader = new AreaDiffReader($this->db, $this->tables, ConfigRuntime::load($this->realDsPath, 'cs'));
        $this->assertSame(7, $reader->targetMissingCount($this->map(self::CC)));
        $this->db->updateWhere(MapStore::ENTRIES, ['present' => 0], '[map] = %i AND [source_key] IN %in', $mapId, [$p . 'M3', $p . 'M4']);
        $this->assertSame(5, $reader->targetMissingCount($this->map(self::CC)));

        // Tabulka bez definice nebo bez přirozeného klíče: nic k hodnocení.
        $this->assertSame(['1 = 0', []], $this->targets()->targetMissingCondition('no_such_table', 'e'));
        $this->assertSame(['1 = 0', []], $this->targets()->targetMissingCondition(MapStore::ENTRIES, 'e'));
    }

    /** Dva živé řádky s týmž klíčem = nejednoznačný cíl = neexistuje; řádek v koši vedle živého nevadí. */
    public function testTwoRecordsHoldingTheKeyMeanTheTargetDoesNotExist(): void
    {
        if (!isset($this->tables[self::PLACES])) {
            $this->markTestSkipped('Zdroj dat nemá tabulku míst.');
        }
        $kind = $this->db->fetchSingle('SELECT [id] FROM %n WHERE [docState] <> 90 ORDER BY [id] LIMIT 1', self::PLACE_KINDS);
        if ($kind === null) {
            $this->markTestSkipped('Zdroj dat nemá žádný druh místa.');
        }
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code, self::CC);
        $mapId = (int) $this->map(self::CC)['id'];
        $p = $this->prefix;

        // Kód místa je jedinečný jen mezi sourozenci — dvě živá místa s týmž kódem jsou možná.
        $place = fn (string $name, int $state): int => $this->db->insertRow(self::PLACES, [
            'code' => $p . 'X', 'name' => $name, 'kind' => (int) $kind, 'docState' => $state, 'docStateMain' => $state === 40 ? 3 : 4,
        ]);
        $first = $place('First', 40);
        $this->store->insertEntry($mapId, $p . 'X', ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $p . 'X']);
        $missing = fn (): int => array_column($this->evaluate(self::PLACES, $mapId), 'missing', 'key')['X'];
        $this->assertSame(0, $missing());
        $this->assertNull($this->targets()->refProblem(self::PLACES, '@' . $p . 'X'));

        $second = $place('Second', 40);
        $this->assertSame(1, $missing());
        $this->assertNotNull($this->targets()->refProblem(self::PLACES, '@' . $p . 'X'));

        $this->db->updateWhere(self::PLACES, ['docState' => 90, 'docStateMain' => 4], '[id] = %i', $second);
        $this->assertSame(0, $missing());
        $this->assertSame($first, (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [code] = %s AND [docState] <> 90', self::PLACES, $p . 'X'));
    }
}
