<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Database\RecordLineage;

/**
 * Strom účtů z plochých řádků osnovy (#185 D101) — čisté funkce nad polem
 * řádků, bez databáze.
 *
 * Rodič účtu se hledá podle úrovně: skupina pod třídou (`g1`), syntetika
 * pod skupinou (`g2`), analytika pod syntetikou (`g3`). Účet, jehož rodič
 * v osnově chybí, je kořen — nikam výš se nezavěšuje.
 */
final class AccountTree
{
    /** Sloupec rodiče, který {@see withParents()} k řádkům přidá. */
    public const PARENT = '_parent';

    private function __construct()
    {
    }

    /**
     * Řádky doplněné o id rodiče ({@see PARENT}; `null` = kořen).
     *
     * @param list<array<string, mixed>> $rows řádky s `id`, `number`, `account_level`, `g1`–`g3`
     * @return list<array<string, mixed>>
     */
    public static function withParents(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[(string) ($row['number'] ?? '')] = (int) $row['id'];
        }
        foreach ($rows as &$row) {
            $parent = self::parentNumber($row);
            $row[self::PARENT] = $parent === null ? null : ($ids[$parent] ?? null);
        }
        unset($row);
        return $rows;
    }

    /** Číslo účtu, pod který řádek patří; `null` = třída (kořen). */
    public static function parentNumber(array $row): ?string
    {
        $number = (string) ($row['number'] ?? '');
        // Úroveň se dopočítává z délky čísla; řádek bez ní se zařadí stejně.
        $level = (int) ($row['account_level'] ?? 0) ?: strlen($number);
        $parent = match (true) {
            $level <= 1 => null,
            $level === 2 => $row['g1'] ?? null,
            $level === 3 => $row['g2'] ?? null,
            default => $row['g3'] ?? null,
        };
        $parent = $parent === null ? '' : (string) $parent;
        return $parent === '' || $parent === $number ? null : $parent;
    }

    /** Pořadí sourozenců: podle čísla účtu. */
    public static function compare(array $a, array $b): int
    {
        return strcmp((string) ($a['number'] ?? ''), (string) ($b['number'] ?? ''))
            ?: ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
    }

    /**
     * Staré účty, které na účet vedou: klíče zdroje zmapované na číslo
     * účtu a klíč, ze kterého převod řádek založil.
     *
     * @param list<array<string, mixed>> $rows řádky s `id`, `number` a sloupci původu
     * @param array<string, list<string>> $mapped číslo účtu → klíče zdroje zmapované na účet
     * @param string $lineageKind druh původu řádků založených převodem z tohoto zdroje
     * @return array<int, list<string>> id řádku → seřazené klíče zdroje; účet bez starých účtů tu není
     */
    public static function oldAccounts(array $rows, array $mapped, string $lineageKind): array
    {
        $old = [];
        foreach ($rows as $row) {
            $keys = $mapped[(string) ($row['number'] ?? '')] ?? [];
            $created = (string) ($row[RecordLineage::REF_COLUMN] ?? '');
            if ($created !== '' && (string) ($row[RecordLineage::KIND_COLUMN] ?? '') === $lineageKind) {
                $keys[] = $created;
            }
            $keys = array_values(array_unique(array_map(strval(...), $keys)));
            if ($keys !== []) {
                sort($keys, SORT_STRING);
                $old[(int) $row['id']] = $keys;
            }
        }
        return $old;
    }
}
