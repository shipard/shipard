<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Společné klíče map nad jednou cílovou tabulkou (#185 D93) — čistý
 * výpočet, nic nečte.
 *
 * Oblast páruje řádky cíle podle původu položek **své** mapy (D79); stejný
 * klíč ve dvou mapách nad jednou tabulkou by týž řádek přisoudil dvěma
 * oblastem. Konektor ho dodat nesmí (mapa osob nenese vlastní firmu)
 * a obnova map s takovou kolizí nic nezapíše ({@see MapRefresher}).
 *
 * Klíče se porovnávají přesně, jako sloupec `source_key` (binární
 * collation). Mapy nad různými tabulkami stejný klíč mít smějí.
 */
final class MapKeyCollisions
{
    /** Kolik klíčů kolize nese — text chyby je pro člověka. */
    public const SHOWN_KEYS = 5;

    /**
     * @param array<string, string> $tables id mapy → cílová tabulka
     * @param array<string, iterable<int|string>> $keys id mapy → klíče hodnot
     * @param string|null $only jen dvojice s touto mapou (obnova jedné mapy —
     *        ostatní mapy se mezi sebou neporovnávají)
     * @return list<array{table: string, maps: array{0: string, 1: string}, keys: list<string>, total: int}>
     *         kolize v pořadí map; `keys` nejvýš {@see SHOWN_KEYS}, `total` všechny
     */
    public static function find(array $tables, array $keys, ?string $only = null): array
    {
        $sets = [];
        foreach ($tables as $map => $table) {
            $set = [];
            foreach ($keys[$map] ?? [] as $key) {
                $set[(string) $key] = true;
            }
            $sets[(string) $map] = $set;
        }

        $collisions = [];
        $maps = array_map('strval', array_keys($tables));
        foreach ($maps as $i => $first) {
            foreach (array_slice($maps, $i + 1) as $second) {
                if ($tables[$first] !== $tables[$second] || ($only !== null && $first !== $only && $second !== $only)) {
                    continue;
                }
                // Prochází se menší sada — mapa osob proti mapě vlastní firmy.
                [$small, $large] = count($sets[$first]) <= count($sets[$second])
                    ? [$sets[$first], $sets[$second]]
                    : [$sets[$second], $sets[$first]];
                $shared = [];
                foreach ($small as $key => $_) {
                    if (isset($large[$key])) {
                        $shared[] = (string) $key;
                    }
                }
                if ($shared === []) {
                    continue;
                }
                sort($shared, SORT_STRING);
                $collisions[] = [
                    'table' => $tables[$first],
                    'maps' => [$first, $second],
                    'keys' => array_slice($shared, 0, self::SHOWN_KEYS),
                    'total' => count($shared),
                ];
            }
        }
        return $collisions;
    }
}
