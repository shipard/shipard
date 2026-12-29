<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Api\TableLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\RecordPattern;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Core\Exchange\Resolve\ReferenceException;
use Shipard\Module\Core\Exchange\Resolve\ReferenceResolver;
use Shipard\Module\Core\Exchange\Resolve\ReferenceValue;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;

/**
 * Cílové tabulky map (#185 D29, task U3, U6): cíl položky je reference
 * přirozeným klíčem `@klíč` a hledá ji jediný `ReferenceResolver`. Služba
 * k němu přidává, co převodník potřebuje navíc — existenci kandidáta,
 * kontrolu ručně zadaného cíle a popisky záznamů pro obrazovky.
 */
final class TargetTables
{
    /** Strop nabídky cílů ve formuláři — víc záznamů se zadá klíčem ručně. */
    public const OPTIONS_LIMIT = 5000;

    private ?ReferenceResolver $resolver = null;

    /** @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly array $tables,
    ) {
    }

    /**
     * Služba nad definicemi tabulek zdroje dat. Kde je volající už má
     * (akce záznamu při provedení), předá je; jinak se načtou z modulů.
     *
     * @param array<string, TableDefinition>|null $tables
     * @param string|null $language jazyk názvů načtených definic (formulář
     *        dává jazyk uživatele); `null` = výchozí jazyk zdroje dat
     */
    public static function forDataSource(DataSourceConnection $db, DataSourceConfig $dsConfig, ?array $tables = null, ?string $language = null): self
    {
        if ($tables === null || $tables === []) {
            $tables = TableLoader::load($dsConfig, self::moduleRoots(), $language ?? $dsConfig->getDefaultLanguage());
        }
        return new self($db, $tables);
    }

    /** @return array<string, TableDefinition> */
    public function tables(): array
    {
        return $this->tables;
    }

    public function resolver(): ReferenceResolver
    {
        return $this->resolver ??= new ReferenceResolver($this->db->getDibiConnection(), $this->tables);
    }

    /** Sloupec přirozeného klíče cílové tabulky; null = tabulka ho nemá nebo není aktivní. */
    public function keyColumn(string $table): ?string
    {
        return ($this->tables[$table] ?? null)?->exchangeKey;
    }

    /**
     * Existuje v cílové tabulce právě jeden živý záznam s tímto klíčem?
     * Nenalezený i nejednoznačný klíč znamená „ne“ — návrh „stejný kód“ na
     * něj vzniknout nesmí.
     */
    public function exists(string $table, string $key): bool
    {
        try {
            $this->resolver()->resolveByKey($table, $key);
            return true;
        } catch (ReferenceException $e) {
            if (in_array($e->errorCode, [ReferenceException::NOT_FOUND, ReferenceException::AMBIGUOUS, ReferenceException::INVALID], true)) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Kandidát návrhu „stejný kód“: živý záznam s tímto klíčem, který
     * převodník **nezaložil z téže položky** (#185 D68). Vlastní řádek
     * položky kandidát není — položka by se převáděla sama na sebe a Převést
     * by řádek vzápětí archivovalo.
     *
     * @param string|null $sourceKind druh zdroje převodu; null = bez ohledu na původ
     */
    public function candidateExists(string $table, string $key, ?string $sourceKind, string $sourceKey): bool
    {
        if (!$this->exists($table, $key)) {
            return false;
        }
        $definition = $this->tables[$table] ?? null;
        if ($sourceKind === null || $definition === null || !RecordLineage::has($table, $definition)) {
            return true;
        }
        $row = $this->db->fetchRow(
            'SELECT [' . RecordLineage::KIND_COLUMN . '], [' . RecordLineage::REF_COLUMN . '] FROM %n WHERE [id] = %i',
            $table,
            $this->resolver()->resolveByKey($table, $key),
        );
        return $row === null
            || (string) ($row[RecordLineage::KIND_COLUMN] ?? '') !== RecordLineage::importKind($sourceKind)
            || (string) ($row[RecordLineage::REF_COLUMN] ?? '') !== $sourceKey;
    }

    /**
     * Živé záznamy cílové tabulky seskupené podle předpony přirozeného
     * klíče (#225 D5) — podklad návrhu „jediný záznam pod předponou“
     * ({@see PrefixProposals}). **Jeden dotaz na mapu**, ne po položkách.
     * Živý = mimo archiv i koš: návrh na archivovaný účet by se schválil
     * a pak se na něj neúčtovalo.
     *
     * @param int $length délka předpony ve znacích
     * @param array<string, int|string> $where sloupec → hodnota; sloupec,
     *        který tabulka nemá, znamená žádné kandidáty
     * @param ConfigRuntime|null $config konfigurace zdroje dat — sada stavů
     *        tabulky; bez ní výchozí stavy archivu a koše
     * @return array<string, list<array{key: string, kind: ?string, ref: ?string}>>
     *         předpona → záznamy pod ní (klíč a původ záznamu)
     */
    public function prefixCandidates(string $table, int $length, array $where, ?ConfigRuntime $config = null): array
    {
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($definition === null || $keyColumn === null || $keyColumn === '' || $length < 1) {
            return [];
        }
        $known = [];
        foreach ($definition->columns as $column) {
            $known[$column->id] = true;
        }
        $conditions = [];
        $params = [];
        foreach ($where as $column => $value) {
            if (!isset($known[$column])) {
                return [];
            }
            $conditions[] = '[' . $column . '] = ' . (is_int($value) ? '%i' : '%s');
            $params[] = $value;
        }
        $dead = (new AreaDiffReader($this->db, $this->tables, $config))->archivedStates($definition);
        if ($definition->docStates !== null && $dead !== []) {
            $conditions[] = '[' . $definition->docStates->stateColumn . '] NOT IN %in';
            $params[] = $dead;
        }
        $lineage = RecordLineage::has($table, $definition);
        $columns = $lineage ? [$keyColumn, RecordLineage::KIND_COLUMN, RecordLineage::REF_COLUMN] : [$keyColumn];

        $byPrefix = [];
        foreach ($this->db->fetchAll(
            'SELECT %n FROM %n' . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions)) . ' ORDER BY [' . $keyColumn . ']',
            $columns,
            $table,
            ...$params,
        ) as $row) {
            $key = (string) ($row[$keyColumn] ?? '');
            if (mb_strlen($key) < $length) {
                continue;
            }
            $byPrefix[mb_substr($key, 0, $length)][] = [
                'key'  => $key,
                'kind' => $lineage && $row[RecordLineage::KIND_COLUMN] !== null ? (string) $row[RecordLineage::KIND_COLUMN] : null,
                'ref'  => $lineage && $row[RecordLineage::REF_COLUMN] !== null ? (string) $row[RecordLineage::REF_COLUMN] : null,
            ];
        }
        return $byPrefix;
    }

    /**
     * Živé záznamy cílové tabulky seskupené podle hodnoty sloupce (#225
     * D18) — podklad návrhu „jediný záznam se stejnou hodnotou“
     * ({@see ColumnProposals}). **Jeden dotaz na mapu**; živý = mimo archiv
     * i koš, jako u {@see prefixCandidates()}.
     *
     * @param string $column sloupec, podle kterého se páruje
     * @param list<string> $filled sloupce, které kandidát musí mít vyplněné;
     *        sloupec, který tabulka nemá, znamená žádné kandidáty
     * @return array<string, list<array{key: string, kind: ?string, ref: ?string}>>
     *         hodnota sloupce → záznamy s ní (klíč a původ záznamu)
     */
    public function columnCandidates(string $table, string $column, array $filled = [], ?ConfigRuntime $config = null): array
    {
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($definition === null || $keyColumn === null || $keyColumn === '') {
            return [];
        }
        $known = [];
        foreach ($definition->columns as $columnDef) {
            $known[$columnDef->id] = true;
        }
        if (!isset($known[$column])) {
            return [];
        }
        $conditions = ['[' . $column . '] IS NOT NULL'];
        $params = [];
        foreach ($filled as $name) {
            if (!isset($known[$name])) {
                return [];
            }
            $conditions[] = "COALESCE([{$name}], '') <> ''";
        }
        $dead = (new AreaDiffReader($this->db, $this->tables, $config))->archivedStates($definition);
        if ($definition->docStates !== null && $dead !== []) {
            $conditions[] = '[' . $definition->docStates->stateColumn . '] NOT IN %in';
            $params[] = $dead;
        }
        $lineage = RecordLineage::has($table, $definition);
        $columns = $lineage ? [$keyColumn, $column, RecordLineage::KIND_COLUMN, RecordLineage::REF_COLUMN] : [$keyColumn, $column];

        $byValue = [];
        foreach ($this->db->fetchAll(
            'SELECT %n FROM %n WHERE ' . implode(' AND ', $conditions) . ' ORDER BY [' . $keyColumn . ']',
            array_values(array_unique($columns)),
            $table,
            ...$params,
        ) as $row) {
            $key = (string) ($row[$keyColumn] ?? '');
            if ($key === '') {
                continue;
            }
            $byValue[(string) $row[$column]][] = [
                'key'  => $key,
                'kind' => $lineage && $row[RecordLineage::KIND_COLUMN] !== null ? (string) $row[RecordLineage::KIND_COLUMN] : null,
                'ref'  => $lineage && $row[RecordLineage::REF_COLUMN] !== null ? (string) $row[RecordLineage::REF_COLUMN] : null,
            ];
        }
        return $byValue;
    }

    /**
     * Řádky cílové tabulky, které převodník založil z položek zdroje —
     * hledají se podle původu záznamu (D70), ne podle klíče. Jeden dotaz;
     * archivovaný i zahozený řádek se vrací (Převést ho obnoví).
     *
     * @param list<string> $sourceKeys klíče položek ve zdroji
     * @return array<string, array{key: string, name: string, label: string}> klíč položky → řádek cíle
     */
    public function lineageRows(string $table, string $sourceKind, array $sourceKeys, string $language = 'en'): array
    {
        $sourceKeys = array_values(array_unique(array_filter($sourceKeys, static fn (string $key): bool => $key !== '')));
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($sourceKeys === [] || $definition === null || $keyColumn === null || $keyColumn === '' || !RecordLineage::has($table, $definition)) {
            return [];
        }
        [$columns, $pattern, $hasName] = $this->labelColumns($definition, $keyColumn);
        if ($hasName && !in_array('name', $columns, true)) {
            $columns[] = 'name';
        }
        $columns[] = RecordLineage::REF_COLUMN;

        $rows = [];
        foreach ($this->db->fetchAll(
            'SELECT %n FROM %n WHERE [' . RecordLineage::KIND_COLUMN . '] = %s AND [' . RecordLineage::REF_COLUMN . '] IN %in ORDER BY [id]',
            $columns,
            $table,
            RecordLineage::importKind($sourceKind),
            $sourceKeys,
        ) as $row) {
            $key = (string) ($row[$keyColumn] ?? '');
            $label = $pattern?->render($row, '', $language) ?? $key;
            $rows[(string) $row[RecordLineage::REF_COLUMN]] = [
                'key' => $key,
                'name' => $hasName ? (string) ($row['name'] ?? '') : $label,
                'label' => $label,
            ];
        }
        return $rows;
    }

    /**
     * Kontrola ručně zadaného cíle: musí to být reference přirozeným klíčem
     * (`@klíč`) na právě jeden živý záznam. Id se nepřijímá — po přestavbě
     * zdroje dat neplatí (D29).
     *
     * @return string|null kód chyby (`ReferenceException::*`), nebo null = v pořádku
     */
    public function refProblem(string $table, string $ref): ?string
    {
        $definition = $this->tables[$table] ?? null;
        if ($definition === null) {
            return ReferenceException::TABLE_UNKNOWN;
        }
        try {
            $value = ReferenceValue::parse($ref, $definition);
            if ($value->kind !== ReferenceValue::KIND_KEY) {
                return ReferenceException::INVALID;
            }
            $this->resolver()->resolve($table, $ref);
            return null;
        } catch (ReferenceException $e) {
            return $e->errorCode;
        }
    }

    /**
     * Podmínka „schválené „zmapovat“, jehož cíl neexistuje“ nad aliasem
     * tabulky položek mapy (#195 D151, U1) — poddotaz do cílové tabulky
     * týmž pravidlem jako {@see ReferenceResolver::findByColumn()}
     * a {@see refProblem()}: cíl existuje, když má v cílové tabulce **právě
     * jeden** řádek s tímto klíčem mimo koš (archivovaný se počítá, koš ne,
     * dva řádky = nejednoznačný = neexistuje). Prázdný nebo neplatný
     * `target_ref` (ne `@…`) je také „neexistuje“; `@sloupec:hodnota`
     * (hledání sloupcem) odmítá `refProblem()` jako neplatný a poddotaz
     * hledá klíč `sloupec:hodnota` — výsledek je týž. Jeden dotaz na celou
     * mapu: plán oblasti, obnova map i filtr vieweru si ho skládají do
     * svého dotazu, nikdy `refProblem()` po položkách.
     *
     * Porovnání jde v collation sloupce klíče: `COLLATE` se přidá jen tam,
     * kde má sloupec klíče v definici vlastní collation — jinak mají obě
     * strany výchozí collation tabulky a index klíče zůstává použitelný.
     * Tabulka bez `exchangeKey` nemá co hodnotit (mapa by neprošla
     * `MapDefinitionRules`) — podmínka nikdy neplatí.
     *
     * @param string $entryAlias alias tabulky položek mapy v dotazu volajícího
     * @return array{0: string, 1: list<mixed>} SQL (Dibi) a jeho parametry
     */
    public function targetMissingCondition(string $table, string $entryAlias): array
    {
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($definition === null || $keyColumn === null || $keyColumn === '') {
            return ['1 = 0', []];
        }
        $collation = null;
        foreach ($definition->columns as $column) {
            if ($column->id === $keyColumn) {
                $collation = $column->collation;
            }
        }
        $e = $entryAlias;
        $key = 'SUBSTRING(' . $e . '.[target_ref], 2)' . ($collation === null ? '' : ' COLLATE ' . $collation);
        $count = 'SELECT COUNT(*) FROM %n t WHERE t.[' . $keyColumn . '] = (' . $key . ')'
            . ($definition->docStates === null ? '' : ' AND t.[' . $definition->docStates->stateColumn . '] <> 90');
        return [
            '(' . $e . '.[state] = %s AND ' . $e . '.[action] = %s AND (' . $e . '.[target_ref] IS NULL'
            . ' OR ' . $e . '.[target_ref] NOT LIKE %s OR (' . $count . ') <> 1))',
            [EntryState::Approved->value, EntryAction::Map->value, '@_%', $table],
        ];
    }

    /**
     * Id živých záznamů cílové tabulky podle referencí `@klíč` (#225 D9) —
     * jeden dotaz pro celou stránku seznamu; výběr v řádku nese id, mapa
     * klíč. Reference, kterou tabulka nezná nebo ji drží víc záznamů, ve
     * výsledku chybí.
     *
     * @param list<string> $refs
     * @return array<string, int> reference → id
     */
    public function ids(string $table, array $refs): array
    {
        $keys = [];
        foreach ($refs as $ref) {
            if (str_starts_with($ref, '@') && strlen($ref) > 1) {
                $keys[substr($ref, 1)] = true;
            }
        }
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($keys === [] || $definition === null || $keyColumn === null || $keyColumn === '') {
            return [];
        }
        $sql = ['SELECT [id], %n AS [ref_key] FROM %n WHERE %n IN %in', $keyColumn, $table, $keyColumn, array_map('strval', array_keys($keys))];
        if ($definition->docStates !== null) {
            $sql[] = 'AND [' . $definition->docStates->stateColumn . '] <> 90';
        }
        $ids = [];
        $twice = [];
        foreach ($this->db->fetchAll(...$sql) as $row) {
            $ref = '@' . (string) $row['ref_key'];
            if (isset($ids[$ref])) {
                $twice[$ref] = true;
            }
            $ids[$ref] = (int) $row['id'];
        }
        return array_diff_key($ids, $twice);
    }

    /**
     * Reference `@klíč` záznamu cílové tabulky podle id (#225 D9) — lookup
     * vrací id, mapa ukládá klíč. `null` = záznam není, je v koši, nebo
     * nemá hodnotu klíče; jestli je klíč jednoznačný, ověří až
     * {@see refProblem()}.
     */
    public function refOf(string $table, int $id): ?string
    {
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($definition === null || $keyColumn === null || $keyColumn === '') {
            return null;
        }
        $sql = ['SELECT %n AS [ref_key] FROM %n WHERE [id] = %i', $keyColumn, $table, $id];
        if ($definition->docStates !== null) {
            $sql[] = 'AND [' . $definition->docStates->stateColumn . '] <> 90';
        }
        $row = $this->db->fetchRow(...$sql);
        $key = $row === null ? '' : (string) ($row['ref_key'] ?? '');
        return $key === '' ? null : '@' . $key;
    }

    /**
     * Popisky záznamů cílové tabulky podle referencí `@klíč` — jeden dotaz
     * pro celou stránku seznamu. Reference, kterou tabulka nezná, ve
     * výsledku chybí.
     *
     * @param list<string> $refs
     * @return array<string, string> reference → popisek
     */
    public function labels(string $table, array $refs, string $language = 'en'): array
    {
        $keys = [];
        foreach ($refs as $ref) {
            if (str_starts_with($ref, '@') && strlen($ref) > 1) {
                $keys[substr($ref, 1)] = true;
            }
        }
        if ($keys === []) {
            return [];
        }
        $labels = [];
        foreach ($this->records($table, array_map('strval', array_keys($keys)), null, $language) as $key => $label) {
            $labels['@' . $key] = $label;
        }
        return $labels;
    }

    /**
     * Názvy záznamů cílové tabulky podle přirozeného klíče — sloupec `name`,
     * u tabulky bez něj popisek podle `displayPattern`. Jeden dotaz; klíč,
     * který tabulka nezná (nebo je v koši), ve výsledku chybí. Čte převodní
     * můstek účtů: číslo účtu má řádek ve vlastním sloupci, popisek
     * `číslo — název` by ho opakoval.
     *
     * @param list<string> $keys
     * @return array<string, string> klíč → název
     */
    public function names(string $table, array $keys, string $language = 'en'): array
    {
        $keys = array_values(array_unique(array_filter($keys, static fn (string $key): bool => $key !== '')));
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($keys === [] || $definition === null || $keyColumn === null || $keyColumn === '') {
            return [];
        }
        $hasName = false;
        foreach ($definition->columns as $column) {
            $hasName = $hasName || $column->id === 'name';
        }
        if (!$hasName) {
            return $this->records($table, $keys, null, $language);
        }

        $sql = ['SELECT %n, [name] FROM %n WHERE %n IN %in', $keyColumn, $table, $keyColumn, $keys];
        if ($definition->docStates !== null) {
            $sql[] = 'AND [' . $definition->docStates->stateColumn . '] <> 90';
        }
        $names = [];
        foreach ($this->db->fetchAll(...$sql) as $row) {
            $names[(string) $row[$keyColumn]] = (string) ($row['name'] ?? '');
        }
        return $names;
    }

    /**
     * Nabídka cílů pro formulář: hodnota `@klíč`, popisek podle
     * `displayPattern` tabulky.
     *
     * @return list<array{value: string, label: string}>
     */
    public function options(string $table, string $language = 'en'): array
    {
        $options = [];
        foreach ($this->records($table, null, self::OPTIONS_LIMIT, $language) as $key => $label) {
            $options[] = ['value' => '@' . $key, 'label' => $label];
        }
        return $options;
    }

    /**
     * @param list<string>|null $keys jen tyto klíče, null = všechny
     * @return array<string, string> klíč → popisek, řazeno podle klíče
     */
    private function records(string $table, ?array $keys, ?int $limit, string $language): array
    {
        $definition = $this->tables[$table] ?? null;
        $keyColumn = $definition?->exchangeKey;
        if ($definition === null || $keyColumn === null || $keyColumn === '') {
            return [];
        }

        [$columns, $pattern] = $this->labelColumns($definition, $keyColumn);

        $sql = ['SELECT %n', $columns, 'FROM %n', $table, 'WHERE [' . $keyColumn . '] IS NOT NULL'];
        if ($definition->docStates !== null) {
            $sql[] = 'AND [' . $definition->docStates->stateColumn . '] <> 90';
        }
        if ($keys !== null) {
            $sql[] = 'AND [' . $keyColumn . '] IN %in';
            $sql[] = $keys;
        }
        $sql[] = 'ORDER BY [' . $keyColumn . ']';
        if ($limit !== null) {
            $sql[] = 'LIMIT %i';
            $sql[] = $limit;
        }

        $records = [];
        foreach ($this->db->fetchAll(...$sql) as $row) {
            $key = (string) $row[$keyColumn];
            if ($key === '') {
                continue;
            }
            $records[$key] = $pattern?->render($row, '', $language) ?? $key;
        }
        return $records;
    }

    /**
     * Sloupce, ze kterých se skládá popisek záznamu podle `displayPattern`.
     *
     * @return array{list<string>, ?RecordPattern, bool} sloupce, vzor a zda má tabulka sloupec `name`
     */
    private function labelColumns(TableDefinition $definition, string $keyColumn): array
    {
        $known = [];
        foreach ($definition->columns as $column) {
            $known[$column->id] = true;
        }
        $pattern = $definition->displayPattern !== null && $definition->displayPattern !== ''
            ? new RecordPattern($definition->displayPattern)
            : null;
        $columns = [$keyColumn];
        foreach ($pattern?->columns() ?? [] as $column) {
            if (isset($known[$column]) && !in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }
        return [$columns, $pattern, isset($known['name'])];
    }

    private static function moduleRoots(): ModulePathResolver
    {
        $main = dirname(__DIR__, 4);
        try {
            $serverConfig = new ServerConfig();
            $serverConfig->load();
            return ModulePathResolver::fromServerConfig($serverConfig, $main);
        } catch (\Throwable) {
            return new ModulePathResolver([$main]);
        }
    }
}
