<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Pravidlo oblasti plánu **návrh podle sloupce** (`proposeByColumn`, #225
 * D18): položce bez cíle „stejný kód“ se navrhne „zmapovat“ na **jediný**
 * živý záznam cílové tabulky, který má ve sloupci tutéž hodnotu, jakou
 * konektor poslal v hodnotách založení — druh položky téhož typu.
 *
 * Zapisuje se jménem sloupce, nebo objektem `{column, filled?}`: `filled`
 * jsou sloupce, které kandidát musí mít vyplněné (systémový záznam
 * výchozích dat má `system_code`).
 */
final readonly class ColumnRule
{
    private const string NAME = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';

    /**
     * @param string $column sloupec cílové tabulky, podle kterého se páruje
     * @param list<string> $filled sloupce, které kandidát musí mít vyplněné
     */
    public function __construct(public string $column, public array $filled = [])
    {
    }

    /**
     * @throws \InvalidArgumentException pravidlo nemá platný tvar
     */
    public static function fromArray(mixed $value, string $areaId): self
    {
        $where = "Conversion plan: area '{$areaId}': 'proposeByColumn'";
        if (is_string($value)) {
            $value = ['column' => $value];
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new \InvalidArgumentException("{$where} must be a column name or an object with 'column'");
        }
        $unknown = array_diff(array_keys($value), ['column', 'filled']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("{$where} has unknown keys: " . implode(', ', $unknown));
        }
        $column = $value['column'] ?? null;
        if (!is_string($column) || preg_match(self::NAME, $column) !== 1) {
            throw new \InvalidArgumentException("{$where} needs 'column' with a column name");
        }
        $filled = $value['filled'] ?? [];
        if (!is_array($filled) || !array_is_list($filled)) {
            throw new \InvalidArgumentException("{$where}: 'filled' must be a list of column names");
        }
        foreach ($filled as $name) {
            if (!is_string($name) || preg_match(self::NAME, $name) !== 1) {
                throw new \InvalidArgumentException("{$where}: 'filled' must be a list of column names");
            }
        }
        return new self($column, array_values($filled));
    }
}
