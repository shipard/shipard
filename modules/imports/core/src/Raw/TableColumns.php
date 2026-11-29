<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/**
 * Pomocné funkce nad mapou „tabulka → sloupce“ (sloupce s tajemstvím
 * v manifestu a v evidenci snímku, #185 D39). Klíče mapy bere jako text —
 * PHP z názvu tabulky `123` udělá číselný klíč.
 */
final class TableColumns
{
    /** @param array<string, array<mixed>> $map */
    public static function count(array $map): int
    {
        return array_sum(array_map('count', $map));
    }

    /**
     * @param array<string, list<string>> $map
     * @return list<string> `tabulka.sloupec`
     */
    public static function qualified(array $map): array
    {
        $names = [];
        foreach ($map as $table => $columns) {
            foreach ($columns as $column) {
                $names[] = $table . '.' . $column;
            }
        }
        return $names;
    }
}
