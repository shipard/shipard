<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Jména uživatelů pro Úkoly (#199 U7, U10): řešitel v seznamu, autoři
 * v časové ose, zakladatel v hlavičce. Jméno je `full_name`, bez něj
 * `login`; z něj se tvoří iniciály avataru.
 */
final class TaskUsers
{
    public const TABLE = 'core_system_users';

    /**
     * Jména uživatelů jedním dotazem. Uživatel, který už neexistuje,
     * ve výsledku chybí — volající ho vypíše jako neznámého.
     *
     * @param list<int|null> $ids
     * @return array<int, string> id → jméno
     */
    public static function names(DataSourceConnection $db, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0,
        )));
        if ($ids === []) {
            return [];
        }

        $names = [];
        $rows = $db->fetchAll('SELECT [id], [full_name], [login] FROM %n WHERE [id] IN %in', self::TABLE, $ids);
        foreach ($rows as $row) {
            $label = self::label($row['full_name'] ?? null, $row['login'] ?? null);
            if ($label !== '') {
                $names[(int) $row['id']] = $label;
            }
        }
        return $names;
    }

    /** Jméno uživatele: `full_name`, bez něj `login`; prázdné, když chybí obojí. */
    public static function label(mixed $fullName, mixed $login): string
    {
        $name = trim((string) ($fullName ?? ''));
        return $name !== '' ? $name : trim((string) ($login ?? ''));
    }

    /**
     * Iniciály avataru: první písmeno prvního a posledního slova jména,
     * u jednoslovného jména první dvě písmena.
     */
    public static function initials(string $label): string
    {
        $words = preg_split('/\s+/u', trim($label), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return '';
        }
        $initials = count($words) === 1
            ? mb_substr($words[0], 0, 2)
            : mb_substr($words[0], 0, 1) . mb_substr($words[count($words) - 1], 0, 1);
        return mb_strtoupper($initials);
    }
}
