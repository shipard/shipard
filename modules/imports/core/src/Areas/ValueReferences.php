<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Core\Exchange\Resolve\ReferenceException;
use Shipard\Module\Core\Exchange\Resolve\ReferenceResolver;
use Shipard\Module\Imports\Core\Connector\ValueReference;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Maps\MapStore;

/**
 * Vyhodnocení odkazů v hodnotách konektoru (#185 D102) — z odkazu
 * ({@see ValueReference}) udělá id záznamu cíle, nebo řekne, proč to nejde
 * ({@see UnresolvedReference}). Vyřešené id se nikam neukládá: počítá se při
 * každém čtení plánu převodu, takže změna rozhodnutí v odkazované mapě se
 * projeví jako aktualizace řádku.
 *
 * **Tvar `map`** — položka `key` mapy `map` téhož zdroje převodu:
 *
 * | Stav položky | Výsledek |
 * |---|---|
 * | v mapě není (ani mapa) | `missing` |
 * | mimo snímek | `notInSnapshot` |
 * | mapa oblasti, která se nepřevádí (politika `skip`) | `notConverted` |
 * | bez schváleného rozhodnutí | `undecided` |
 * | schválené „zmapovat“ | `target_ref` v cílové tabulce mapy; nenalezený nebo nejednoznačný = `targetMissing` |
 * | schválené „založit“ | živý řádek cílové tabulky mapy s původem položky; žádný, archivovaný nebo v koši = `notCreated`. U položky **držené v archivu** (`create_archived`, D142) platí i řádek v archivu — jen koš je `notCreated` |
 * | schválené „Nepřevádět“ | `notConverted` |
 *
 * **Tvar `ref`** — `ReferenceResolver` nad tabulkou, na kterou sloupec
 * odkazuje: `notFound`, `ambiguous`; jiná chyba reference = `notFound`
 * s textem resolveru.
 *
 * **Volitelná oblast, která se nepřevádí** (D115, D159): odkaz do
 * volitelné oblasti (`optional`) s výsledkem `notConverted` — oblast se
 * nepřevádí, nebo položka „Nepřevádět“ — **není nález, ale prázdná
 * hodnota** sloupce ({@see emptiesValue()}). Jedno pravidlo pro hodnoty
 * map, závislé řádky i záznamy ({@see Records\RecordReferences}). Co prázdná
 * hodnota znamená pro cíl, hlídá dokument cílové tabulky (řada s pevným
 * druhem dokladu bez druhu neprojde). Výjimkou je sloupec stromu do vlastní
 * mapy — nadřazené místo, které se nepřevádí, je dál nález (D123).
 *
 * **Oblast se stromem** (D123): odkaz ve sloupci stromu do **vlastní** mapy,
 * který by byl `notCreated`, není nevyřešený, ale **čekající**
 * ({@see PendingReference}) — nadřazený záznam může vzniknout v tomtéž
 * běhu. Co s ním bude, rozhodne {@see AreaDiff}. Ostatní výsledky beze změny.
 *
 * **Hromadně:** na odkazovanou mapu dva dotazy — její položky s použitými
 * klíči a živé řádky s původem jejích schválených „založit“ (poddotazem nad
 * položkami mapy). Reference přirozeným klíčem jedním dotazem na rozlišnou
 * hodnotu. Počet dotazů nezávisí na počtu položek oblasti.
 *
 * **Instance žije jedno čtení plánu oblasti** — výsledky si pamatuje a Převést
 * čte plán znovu po zápisech v téže transakci.
 *
 * **Oblast záznamů** (D113) odkazy nevyhodnocuje po položkách mapy, ale po
 * záznamech z konektoru, jeden za druhým: odkazovanou mapu si proto načte
 * **celou a jednou** ({@see mapOutcomes()}) a instance žije celý běh převodu
 * — oblasti, na které záznamy odkazují, se během něj nemění.
 */
final class ValueReferences
{
    /** Nad kolik klíčů se položky odkazované mapy čtou celé místo seznamem v dotazu. */
    private const KEYS_IN_QUERY = 1000;

    private readonly ReferenceResolver $resolver;

    /** @var array<string, array<string, int|array{0: string, 1: ?string}>> tabulka → reference → id | [důvod, text resolveru] */
    private array $refs = [];

    /** @var array<string, array{table: string, area: ?string, keys: array<string, int|array{0: string, 1: ?string}>, labels: array<string, string>}> celé mapy podle zdroje a id mapy */
    private array $wholeMaps = [];

    /**
     * @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat
     * @param \Closure(TableDefinition): list<int> $archivedStates stavy, ve
     *        kterých řádek tabulky není živý ({@see AreaDiffReader::archivedStates()})
     * @param \Closure(TableDefinition): list<int> $trashStates stavy koše —
     *        jejich podmnožina ({@see AreaDiffReader::trashStates()})
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly array $tables,
        private readonly \Closure $archivedStates,
        private readonly \Closure $trashStates,
    ) {
        $this->resolver = new ReferenceResolver($db->getDibiConnection(), $tables);
    }

    /**
     * Služba se stavy archivu a koše podle sad stavů zdroje dat.
     *
     * @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat
     */
    public static function forTables(DataSourceConnection $db, array $tables, ?ConfigRuntime $config): self
    {
        $reader = new AreaDiffReader($db, $tables, $config);
        return new self($db, $tables, $reader->archivedStates(...), $reader->trashStates(...));
    }

    /**
     * Položky mapy s id místo vyřešených odkazů a nevyřešené odkazy po
     * položce a závislém řádku. Nevyřešený odkaz v hodnotách zůstává, jak
     * ho dal konektor — položka se s ním nezapisuje. Čekající odkaz
     * oblasti se stromem jde do hodnot jako {@see PendingReference}.
     *
     * @param list<array<string, mixed>> $entries položky mapy (`create_values`
     *        a `create_children` jako pole)
     * @param string $table cílová tabulka oblasti
     * @param list<PlanChild> $children závislé tabulky oblasti
     * @param int $sourceId zdroj převodu, jehož mapy se čtou
     * @param string $sourceKind druh zdroje převodu (id konektoru)
     * @param bool $onlyApprovedCreates jen položky se schváleným „založit“
     *        ve snímku — ostatní plán převodu nezapisuje; detail položky
     *        mapy čte odkazy bez ohledu na rozhodnutí
     * @param string|null $treeColumn sloupec stromu oblasti (D123)
     * @param string|null $ownMap id mapy oblasti (`map_id`) — jen odkaz
     *        sloupce stromu do ní smí čekat
     * @param ConversionPlan|null $plan plán převodu — volitelnost
     *        odkazovaných oblastí ({@see emptiesValue()}); `null` = každý
     *        nevyřešený odkaz je nález
     * @param list<string> $soft oblasti, do kterých smí odkaz teď zůstat
     *        prázdný ({@see PlanArea::softReferences()}, #225 D7): odkaz
     *        bez rozhodnutí se z hodnot **vynechá** a položka si ho pamatuje
     *        v {@see AreaDiff::SOFT_EMPTY}, vyřešený jde do
     *        {@see AreaDiff::FILL_ONLY} (zapíše se jen do prázdného
     *        sloupce), závislý řádek bez odkazu se vypustí
     *        ({@see AreaDiff::SKIPPED_CHILDREN})
     * @return array{0: list<array<string, mixed>>, 1: array<string, array{values: list<UnresolvedReference>, children: array<string, array<string, list<UnresolvedReference>>>}>}
     *         položky a nevyřešené odkazy podle klíče položky (závislé
     *         řádky podle tabulky a klíče řádku)
     */
    public function resolve(
        array $entries,
        string $table,
        array $children,
        int $sourceId,
        string $sourceKind,
        bool $onlyApprovedCreates = true,
        ?string $treeColumn = null,
        ?string $ownMap = null,
        ?ConversionPlan $plan = null,
        array $soft = [],
    ): array {
        // 1. Sebrat odkazy: [položka, závislá tabulka, řádek, sloupec, odkaz].
        $found = [];
        $mapKeys = [];
        foreach ($entries as $index => $entry) {
            if ($onlyApprovedCreates && !self::isApprovedCreate($entry)) {
                continue;
            }
            foreach (self::referencesIn($entry['create_values'] ?? null) as $column => $reference) {
                $found[] = [$index, null, null, $column, $reference];
            }
            foreach ($children as $child) {
                $rows = is_array($entry['create_children'][$child->table] ?? null) ? $entry['create_children'][$child->table] : [];
                foreach ($rows as $position => $row) {
                    foreach (self::referencesIn($row['values'] ?? null) as $column => $reference) {
                        $found[] = [$index, $child->table, $position, $column, $reference];
                    }
                }
            }
        }
        if ($found === []) {
            return [$entries, []];
        }
        foreach ($found as [, , , , $reference]) {
            if ($reference->isMap()) {
                $mapKeys[(string) $reference->map][(string) $reference->key] = true;
            }
        }

        // 2. Načíst odkazované mapy — hromadně.
        $maps = [];
        foreach ($mapKeys as $mapId => $keys) {
            $maps[$mapId] = $this->loadMap((string) $mapId, array_map(strval(...), array_keys($keys)), $sourceId, $sourceKind);
        }

        // 3. Dosadit id, nebo zapsat důvod.
        $columns = [$table => $this->referenceColumns($table)];
        foreach ($children as $child) {
            $columns[$child->table] = $this->referenceColumns($child->table);
        }
        $unresolved = [];
        $skipped = [];
        foreach ($found as [$index, $childTable, $position, $column, $reference]) {
            $outcome = $reference->isMap()
                ? $this->throughMap($column, $reference, $maps[(string) $reference->map])
                : $this->byKey($column, $reference, $columns[$childTable ?? $table][$column] ?? null);
            $sourceKey = (string) $entries[$index]['source_key'];
            $softArea = $soft !== [] && $reference->isMap()
                && in_array((string) ($maps[(string) $reference->map]['area'] ?? ''), $soft, true);
            if ($softArea && $outcome instanceof UnresolvedReference && self::maySkip($outcome)) {
                // Odkaz, který smí zůstat prázdný (#225 D7): sloupec se vynechá,
                // závislý řádek se nezapisuje — a není to nález.
                if ($childTable === null) {
                    unset($entries[$index]['create_values'][$column]);
                    $entries[$index][AreaDiff::SOFT_EMPTY][$column] = true;
                } else {
                    $skipped[$index][$childTable][$position] = true;
                }
                continue;
            }
            if ($softArea && $childTable === null && !$outcome instanceof UnresolvedReference) {
                $entries[$index][AreaDiff::FILL_ONLY][$column] = true;
            }
            $ownTree = $childTable === null
                && $treeColumn !== null && $column === $treeColumn
                && $reference->isMap() && (string) $reference->map === $ownMap;
            if ($outcome instanceof UnresolvedReference && !$ownTree && $plan !== null && self::emptiesValue($outcome, $plan)) {
                // Volitelná oblast, která se nepřevádí: prázdná hodnota, ne nález (D159).
                $outcome = null;
            }
            if ($ownTree && $outcome instanceof UnresolvedReference && $outcome->reason === UnresolvedReference::NOT_CREATED) {
                // Nadřazený záznam může vzniknout v tomtéž běhu — rozhodne plán převodu.
                $key = (string) $reference->key;
                $entries[$index]['create_values'][$column] = new PendingReference(
                    $reference,
                    $key,
                    ($maps[$ownMap]['labels'][$key] ?? '') ?: $key,
                    $outcome->table,
                    $outcome->area,
                );
                continue;
            }
            if ($childTable === null) {
                if ($outcome instanceof UnresolvedReference) {
                    $unresolved[$sourceKey]['values'][] = $outcome;
                } else {
                    $entries[$index]['create_values'][$column] = $outcome;
                }
                continue;
            }
            if ($outcome instanceof UnresolvedReference) {
                $childKey = (string) ($entries[$index]['create_children'][$childTable][$position]['key'] ?? '');
                $unresolved[$sourceKey]['children'][$childTable][$childKey][] = $outcome;
            } else {
                $entries[$index]['create_children'][$childTable][$position]['values'][$column] = $outcome;
            }
        }
        foreach ($skipped as $index => $tables) {
            $sourceKey = (string) $entries[$index]['source_key'];
            foreach ($tables as $childTable => $positions) {
                foreach (array_keys($positions) as $position) {
                    $childKey = (string) ($entries[$index]['create_children'][$childTable][$position]['key'] ?? '');
                    $entries[$index][AreaDiff::SKIPPED_CHILDREN][$childTable][$childKey] = true;
                    // Nález jiného odkazu téhož řádku s ním zaniká — řádek se nezapisuje.
                    unset($unresolved[$sourceKey]['children'][$childTable][$childKey], $entries[$index]['create_children'][$childTable][$position]);
                }
                $entries[$index]['create_children'][$childTable] = array_values($entries[$index]['create_children'][$childTable]);
            }
        }
        foreach ($unresolved as $sourceKey => $of) {
            $unresolved[$sourceKey] = ['values' => $of['values'] ?? [], 'children' => array_filter($of['children'] ?? [])];
        }
        return [$entries, array_filter($unresolved, static fn (array $of): bool => $of['values'] !== [] || $of['children'] !== [])];
    }

    /**
     * Smí odkaz s tímto výsledkem zůstat prázdný (#225 D7)? Jen položka bez
     * rozhodnutí a položka (nebo oblast), která se nepřevádí; ostatní
     * výsledky (`missing`, `notCreated`, `targetMissing`, …) jsou nález
     * i tam, kde pravidlo platí.
     */
    public static function maySkip(UnresolvedReference $reference): bool
    {
        return in_array($reference->reason, [UnresolvedReference::UNDECIDED, UnresolvedReference::NOT_CONVERTED], true);
    }

    /**
     * Je nevyřešený odkaz **prázdná hodnota** místo nálezu? Ano, když vede do
     * volitelné oblasti plánu a jeho výsledek je `notConverted` — oblast se
     * nepřevádí, nebo položka „Nepřevádět“ (D115, D159). Ostatní výsledky
     * (`undecided`, `notCreated`, `missing`, …) zůstávají nálezem i u
     * volitelné oblasti. Jediné místo pravidla pro oblasti s tabulkou
     * i záznamy.
     */
    public static function emptiesValue(UnresolvedReference $reference, ConversionPlan $plan): bool
    {
        return $reference->reason === UnresolvedReference::NOT_CONVERTED
            && $reference->area !== null
            && $plan->area($reference->area)?->optional === true;
    }

    /**
     * Celá odkazovaná mapa — co je s každou její položkou. Čte se jednou na
     * instanci (dva dotazy), další volání jdou z paměti.
     *
     * @return array{table: string, area: ?string, keys: array<string, int|array{0: string, 1: ?string}>, labels: array<string, string>}
     *         cílová tabulka a oblast mapy; klíč → id záznamu | [důvod, cíl
     *         „zmapovat“]; klíč → popis položky ve zdroji. Mapa, kterou
     *         zdroj nemá, je bez položek.
     */
    public function mapOutcomes(string $mapId, int $sourceId, string $sourceKind): array
    {
        return $this->wholeMaps[$sourceId . ':' . $mapId] ??= $this->loadMap($mapId, null, $sourceId, $sourceKind);
    }

    /**
     * Přirozený klíč záznamu podle id — pro popisek vyřešeného odkazu.
     * `null` = záznam není, nemá klíč, nebo ho tabulka nemá.
     */
    public function keyOf(string $table, int $id): ?string
    {
        try {
            return $this->resolver->keyOf($table, $id);
        } catch (ReferenceException) {
            return null;
        }
    }

    /**
     * Tabulka, na kterou sloupec odkazuje — podle definice tabulky.
     *
     * @return array<string, string> sloupec → tabulka
     */
    public function referenceColumns(string $table): array
    {
        $columns = [];
        foreach (($this->tables[$table] ?? null)?->columns ?? [] as $column) {
            if ($column->reference !== null && $column->reference !== '') {
                $columns[$column->id] = $column->reference;
            }
        }
        return $columns;
    }

    /** @param array<string, mixed> $entry */
    private static function isApprovedCreate(array $entry): bool
    {
        return !empty($entry['present'])
            && (string) ($entry['state'] ?? '') === EntryState::Approved->value
            && (string) ($entry['action'] ?? '') === EntryAction::Create->value;
    }

    /**
     * Odkazy mezi hodnotami sloupců. Pole, které odkaz není, se nechává
     * být — tvar hlídá `SourceValue` při obnově map.
     *
     * @return array<string, ValueReference> sloupec → odkaz
     */
    public static function referencesIn(mixed $values): array
    {
        $references = [];
        foreach (is_array($values) ? $values : [] as $column => $value) {
            if (!is_array($value)) {
                continue;
            }
            try {
                $reference = ValueReference::parse($value);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if ($reference !== null) {
                $references[(string) $column] = $reference;
            }
        }
        return $references;
    }

    /**
     * Odkazovaná mapa: co je s položkami použitých klíčů.
     *
     * @param list<string>|null $keys klíče položek, na které hodnoty odkazují;
     *        `null` = všechny položky mapy
     * @return array{table: string, area: ?string, keys: array<string, int|array{0: string, 1: ?string}>, labels: array<string, string>}
     *         cílová tabulka a oblast mapy; klíč → id záznamu | [důvod, cíl
     *         „zmapovat“]; klíč → popis položky ve zdroji
     */
    private function loadMap(string $mapId, ?array $keys, int $sourceId, string $sourceKind): array
    {
        // Mapa i její položky jedním dotazem; mapa bez položek dá jeden řádek bez klíče.
        $on = 'e.[map] = m.[id]';
        $args = [];
        if ($keys !== null && count($keys) <= self::KEYS_IN_QUERY) {
            $on .= ' AND e.[source_key] IN %in';
            $args[] = $keys;
        }
        $rows = $this->db->fetchAll(
            'SELECT m.[id] AS [map], m.[policy], m.[area], m.[target_table],'
            . ' e.[source_key], e.[source_label], e.[state], e.[action], e.[present], e.[target_ref], e.[create_archived]'
            . ' FROM [' . MapStore::MAPS . '] m LEFT JOIN [' . MapStore::ENTRIES . '] e ON ' . $on
            . ' WHERE m.[source] = %i AND m.[map_id] = %s',
            ...[...$args, $sourceId, $mapId],
        );
        $outcomes = [];
        if ($rows === []) {
            foreach ($keys ?? [] as $key) {
                $outcomes[$key] = [UnresolvedReference::MISSING, null];
            }
            return ['table' => '', 'area' => null, 'keys' => $outcomes, 'labels' => []];
        }
        $map = $rows[0];
        $table = (string) $map['target_table'];
        $skipped = (string) $map['policy'] === MapPolicy::Skip->value;
        $entries = [];
        $labels = [];
        foreach ($rows as $row) {
            if ($row['source_key'] !== null) {
                $entries[(string) $row['source_key']] = $row;
                $labels[(string) $row['source_key']] = (string) ($row['source_label'] ?? '');
            }
        }
        $keys ??= array_map(strval(...), array_keys($entries));

        $creates = [];
        $held = [];
        foreach ($keys as $key) {
            $entry = $entries[$key] ?? null;
            $action = (string) ($entry['action'] ?? '');
            $outcomes[$key] = match (true) {
                $entry === null => [UnresolvedReference::MISSING, null],
                (int) $entry['present'] !== 1 => [UnresolvedReference::NOT_IN_SNAPSHOT, null],
                // Oblast, která se nepřevádí, drží politiku mapy `skip`.
                $skipped => [UnresolvedReference::NOT_CONVERTED, null],
                (string) $entry['state'] !== EntryState::Approved->value => [UnresolvedReference::UNDECIDED, null],
                $action === EntryAction::Map->value => $this->mapped($table, (string) ($entry['target_ref'] ?? '')),
                $action === EntryAction::Skip->value => [UnresolvedReference::NOT_CONVERTED, null],
                // Živý řádek se dohledá hromadně níž.
                $action === EntryAction::Create->value => [UnresolvedReference::NOT_CREATED, null],
                default => [UnresolvedReference::UNDECIDED, null],
            };
            if (isset($entry) && $outcomes[$key] === [UnresolvedReference::NOT_CREATED, null]) {
                $creates[] = $key;
                if (!empty($entry['create_archived'])) {
                    $held[$key] = true;
                }
            }
        }
        foreach ($creates === [] ? [] : $this->liveRows($table, (int) $map['map'], $sourceKind, $creates, $held) as $key => $id) {
            if (isset($outcomes[$key])) {
                $outcomes[$key] = $id;
            }
        }
        return ['table' => $table, 'area' => $map['area'] === null ? null : (string) $map['area'], 'keys' => $outcomes, 'labels' => $labels];
    }

    /**
     * Cíl schváleného „zmapovat“ položky odkazované mapy.
     *
     * @return int|array{0: string, 1: ?string}
     */
    private function mapped(string $table, string $targetRef): int|array
    {
        $found = $targetRef === '' ? null : $this->find($table, $targetRef);
        return is_int($found) ? $found : [UnresolvedReference::TARGET_MISSING, $targetRef === '' ? null : $targetRef];
    }

    /**
     * Živé řádky cílové tabulky mapy s původem jejích schválených „založit“
     * — jeden dotaz, poddotazem nad položkami mapy. U položky držené
     * v archivu (D142) platí i řádek v archivu, jen ne v koši; živý řádek
     * má přednost.
     *
     * @param list<string> $keys klíče položek, které hodnoty potřebují
     * @param array<string, true> $held klíče položek držených v archivu
     * @return array<string, int> klíč položky → id použitelného řádku
     */
    private function liveRows(string $table, int $mapId, string $sourceKind, array $keys, array $held = []): array
    {
        $definition = $this->tables[$table] ?? null;
        if ($definition === null || !RecordLineage::has($table, $definition)) {
            return [];
        }
        $stateColumn = $definition->docStates?->stateColumn;
        $columns = ['id', RecordLineage::REF_COLUMN];
        if ($stateColumn !== null) {
            $columns[] = $stateColumn;
        }
        $sql = 'SELECT %n FROM %n WHERE [' . RecordLineage::KIND_COLUMN . '] = %s AND [' . RecordLineage::REF_COLUMN . '] IN ('
            . 'SELECT [source_key] FROM [' . MapStore::ENTRIES . '] WHERE [map] = %i AND [present] = 1 AND [state] = %s AND [action] = %s)';
        $args = [$columns, $table, RecordLineage::importKind($sourceKind), $mapId, EntryState::Approved->value, EntryAction::Create->value];
        if (count($keys) <= self::KEYS_IN_QUERY) {
            $sql .= ' AND [' . RecordLineage::REF_COLUMN . '] IN %in';
            $args[] = $keys;
        }
        $archived = $stateColumn === null ? [] : ($this->archivedStates)($definition);
        $trash = $stateColumn === null || $held === [] ? [] : ($this->trashStates)($definition);

        $live = [];
        $inArchive = [];
        foreach ($this->db->fetchAll($sql . ' ORDER BY [id]', ...$args) as $row) {
            $ref = (string) $row[RecordLineage::REF_COLUMN];
            $state = $stateColumn === null ? null : (int) ($row[$stateColumn] ?? 0);
            if ($state === null || !in_array($state, $archived, true)) {
                $live[$ref] ??= (int) $row['id'];
            } elseif (isset($held[$ref]) && !in_array($state, $trash, true)) {
                $inArchive[$ref] ??= (int) $row['id'];
            }
        }
        return $live + $inArchive;
    }

    /**
     * @param array{table: string, area: ?string, keys: array<string, int|array{0: string, 1: ?string}>, labels?: array<string, string>} $map
     */
    private function throughMap(string $column, ValueReference $reference, array $map): int|UnresolvedReference
    {
        $outcome = $map['keys'][(string) $reference->key] ?? [UnresolvedReference::MISSING, null];
        return is_int($outcome)
            ? $outcome
            : new UnresolvedReference(
                $column,
                $reference,
                $outcome[0],
                $map['table'],
                target: $outcome[1],
                area: $map['area'],
                // Popiskem jmenuje odkazovanou položku každý důvod (#225 D19).
                label: (string) ($map['labels'][(string) $reference->key] ?? '') ?: null,
            );
    }

    /** @param string|null $table tabulka, na kterou sloupec odkazuje */
    private function byKey(string $column, ValueReference $reference, ?string $table): int|UnresolvedReference
    {
        if ($table === null) {
            return new UnresolvedReference($column, $reference, UnresolvedReference::NOT_FOUND, detail: "column '{$column}' references no table");
        }
        $outcome = $this->find($table, (string) $reference->ref);
        return is_int($outcome)
            ? $outcome
            : new UnresolvedReference($column, $reference, $outcome[0], $table, detail: $outcome[1]);
    }

    /**
     * Záznam podle reference `@klíč` / `@sloupec:hodnota` — jedno hledání
     * na rozlišnou hodnotu, i neúspěšné.
     *
     * @return int|array{0: string, 1: ?string} id | [důvod, text resolveru]
     */
    private function find(string $table, string $ref): int|array
    {
        if (isset($this->refs[$table][$ref])) {
            return $this->refs[$table][$ref];
        }
        try {
            $outcome = $this->resolver->resolve($table, $ref);
        } catch (ReferenceException $e) {
            $outcome = match ($e->errorCode) {
                ReferenceException::NOT_FOUND => [UnresolvedReference::NOT_FOUND, null],
                ReferenceException::AMBIGUOUS => [UnresolvedReference::AMBIGUOUS, null],
                default => [UnresolvedReference::NOT_FOUND, $e->getMessage()],
            };
        }
        return $this->refs[$table][$ref] = $outcome;
    }
}
