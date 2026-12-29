<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ValueReference;

/**
 * Kandidáti návrhu **doplněno u záznamů** jedné mapy (#225 D15): dokud se
 * Doklady nepřeváděly, směl odkaz položky na účet zůstat prázdný
 * (`emptyReferences`) a člověk účet doplnil ručně u položky. Jakmile
 * pravidlo přestane platit, rozhoduje o účtu položky mapa účtů — ruční
 * hodnota se proto bere jako návrh pro starý účet, aby ji rozhodnutí
 * v mapě nepřepsalo jinou.
 *
 * Pro mapu oblasti, na kterou míří `emptyReferences` jiné oblasti, jejíž
 * pravidlo **už neplatí** ({@see \Shipard\Module\Imports\Core\Areas\PlanArea::softReferences()}):
 * z položek map odkazujících oblastí se vezmou odkazy `{map, key}` na tuto
 * mapu a u živých řádků cíle s původem těch položek se přečte hodnota
 * téhož sloupce. Mají-li všechny vyplněné řádky jedné položky mapy stejnou
 * hodnotu, je to návrh „zmapovat“ na ni; různé hodnoty návrh nedají.
 *
 * Čtou se jen sloupce hlavního řádku — závislé řádky (pravidla účtování)
 * bez Dokladů nevznikají. Dokud pravidlo platí, nenavrhuje se nic: ruční
 * hodnota zůstává, jak je. Načtení jednou na mapu; obnova map i zrušení
 * rozhodnutí se ptají téže instance po položkách.
 */
final class FilledInProposals
{
    /** @param array<string, list<string>> $byKey klíč položky mapy → rozlišné klíče záznamů cíle */
    private function __construct(private readonly array $byKey)
    {
    }

    /** Mapa bez pravidla, nebo pravidlo ještě platí — nenavrhuje se nic. */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Oblasti, jejichž odkaz do oblasti směl zůstat prázdný a už nesmí —
     * z jejich záznamů se návrh bere. Prázdný seznam = oblast pravidlo
     * nemá, nebo ještě platí (ruční hodnotu pak nic nepřepisuje). Čisté:
     * volající podle něj pozná, jestli má načtení smysl.
     *
     * @param \Closure(string): AreaMode $modeOf způsob oblasti podle id
     * @return list<string>
     */
    public static function referringAreas(ConversionPlan $plan, \Closure $modeOf, string $areaId): array
    {
        $referring = [];
        foreach ($plan->areas() as $area) {
            $rule = $area->emptyReferences;
            if ($rule === null || !in_array($areaId, $rule->to, true) || !in_array($areaId, $area->references, true)) {
                continue;
            }
            if (!in_array($areaId, $area->softReferences($modeOf), true)) {
                $referring[] = $area->id;
            }
        }
        return $referring;
    }

    /**
     * @param array<string, mixed> $map řádek mapy, pro kterou se navrhuje
     * @param \Closure(string): AreaMode $modeOf způsob oblasti podle id
     * @param ConfigRuntime|null $config konfigurace zdroje dat (sada stavů
     *        cílových tabulek); bez ní výchozí stavy archivu a koše
     */
    public static function load(
        DataSourceConnection $db,
        TargetTables $targets,
        ConversionPlan $plan,
        \Closure $modeOf,
        array $map,
        string $sourceKind,
        ?ConfigRuntime $config = null,
    ): self {
        $areaId = (string) ($map['area'] ?? '');
        $mapId = (string) ($map['map_id'] ?? '');
        $table = (string) ($map['target_table'] ?? '');
        if ($areaId === '' || $mapId === '' || $table === '') {
            return self::none();
        }
        $referring = self::referringAreas($plan, $modeOf, $areaId);
        if ($referring === []) {
            return self::none();
        }

        $store = new MapStore($db);
        $tables = $targets->tables();
        $reader = new AreaDiffReader($db, $tables, $config);
        $lineageKind = RecordLineage::importKind($sourceKind);
        /** @var array<string, array<int, true>> $ids klíč položky této mapy → id záznamů cíle */
        $ids = [];
        foreach ($store->mapsOf((int) $map['source']) as $other) {
            $otherTable = (string) $other['target_table'];
            $definition = $tables[$otherTable] ?? null;
            if (!in_array((string) ($other['area'] ?? ''), $referring, true)
                || $definition === null || !RecordLineage::has($otherTable, $definition)) {
                continue;
            }
            $known = [];
            foreach ($definition->columns as $column) {
                $known[$column->id] = true;
            }
            // Sloupec → klíč položky odkazující mapy → klíč položky této mapy.
            $wanted = [];
            foreach ($store->entriesOf((int) $other['id']) as $sourceKey => $entry) {
                if ((int) ($entry['present'] ?? 1) !== 1 || !is_array($entry['create_values'] ?? null)) {
                    continue;
                }
                foreach ($entry['create_values'] as $column => $value) {
                    $reference = isset($known[$column]) ? ValueReference::parse($value) : null;
                    if ($reference !== null && $reference->isMap() && $reference->map === $mapId && $reference->key !== null) {
                        $wanted[(string) $column][(string) $sourceKey] = $reference->key;
                    }
                }
            }
            if ($wanted === []) {
                continue;
            }
            $sql = 'SELECT %n FROM %n WHERE [' . RecordLineage::KIND_COLUMN . '] = %s AND [' . RecordLineage::REF_COLUMN . '] IN ('
                . 'SELECT [source_key] FROM [' . MapStore::ENTRIES . '] WHERE [map] = %i)';
            $args = [[RecordLineage::REF_COLUMN, ...array_keys($wanted)], $otherTable, $lineageKind, (int) $other['id']];
            // Jen živé řádky: archivovaná položka o účtu nerozhoduje.
            $dead = $reader->archivedStates($definition);
            if ($definition->docStates !== null && $dead !== []) {
                $sql .= ' AND [' . $definition->docStates->stateColumn . '] NOT IN %in';
                $args[] = $dead;
            }
            foreach ($db->fetchAll($sql, ...$args) as $row) {
                $ref = (string) $row[RecordLineage::REF_COLUMN];
                foreach ($wanted as $column => $keys) {
                    $id = (int) ($row[$column] ?? 0);
                    if ($id > 0 && isset($keys[$ref])) {
                        $ids[$keys[$ref]][$id] = true;
                    }
                }
            }
        }

        // Id → přirozený klíč: mapa ukládá `@klíč`, id po přestavbě neplatí.
        $refs = [];
        $byKey = [];
        foreach ($ids as $key => $found) {
            $targetKeys = [];
            foreach (array_keys($found) as $id) {
                $ref = $refs[$id] ??= $targets->refOf($table, $id) ?? '';
                // Záznam v koši nebo bez klíče návrh nedává — ani „různé hodnoty“.
                if ($ref !== '') {
                    $targetKeys[substr($ref, 1)] = true;
                }
            }
            if ($targetKeys !== []) {
                $byKey[(string) $key] = array_map(strval(...), array_keys($targetKeys));
            }
        }
        return new self($byKey);
    }

    /**
     * Klíč záznamu cíle, který mají u položky mapy všechny vyplněné
     * odkazující záznamy; `null` = žádný ho vyplněný nemá, nebo se liší.
     */
    public function targetFor(string $sourceKey): ?string
    {
        $keys = $this->byKey[$sourceKey] ?? [];
        return count($keys) === 1 ? $keys[0] : null;
    }

    /** Mají odkazující záznamy položky mapy vyplněné **různé** hodnoty? */
    public function differs(string $sourceKey): bool
    {
        return count($this->byKey[$sourceKey] ?? []) > 1;
    }

    /**
     * Klíče záznamů cíle vyplněné u odkazujících záznamů položky mapy.
     *
     * @return list<string>
     */
    public function keysFor(string $sourceKey): array
    {
        return $this->byKey[$sourceKey] ?? [];
    }
}
