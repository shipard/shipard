<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Api\TableLoader;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordPattern;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Core\Exchange\Resolve\ReferenceException;
use Shipard\Module\Core\Exchange\Resolve\ReferenceResolver;
use Shipard\Module\Core\Exchange\Resolve\ReferenceValue;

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
     */
    public static function forDataSource(DataSourceConnection $db, DataSourceConfig $dsConfig, ?array $tables = null): self
    {
        if ($tables === null || $tables === []) {
            $tables = TableLoader::load($dsConfig, self::moduleRoots(), $dsConfig->getDefaultLanguage());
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
