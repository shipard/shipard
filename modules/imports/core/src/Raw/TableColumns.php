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
    /**
     * Mapa ze sloupce JSON evidence snímku; `null` u prázdného sloupce.
     *
     * @return array<string, array<mixed>>|null
     */
    public static function fromJson(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        $data = json_decode($value, true);
        return is_array($data) ? $data : null;
    }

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
