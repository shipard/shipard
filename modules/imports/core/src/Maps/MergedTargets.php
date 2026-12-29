<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Položky mapy, které se v cíli sloučí (#225 D13): dvě a víc nabízených
 * nebo vybraných položek míří na jeden cíl. **Jediné místo pravidla** —
 * čte ho upozornění nad seznamem Položky map i akce Založit je zvlášť
 * a Nechat sloučené.
 *
 * Do skupiny patří položka ve snímku s akcí „zmapovat“ a cílem: schválená
 * (záložka Vybrané), nebo navržená, která se nabízí (záložka S návrhem).
 * Skupinu, kterou někdo nechal sloučenou, upozornění neukazuje — dokud do
 * ní nepřibude položka: u mapy je ve sloupci `merge_ok` k cíli seznam
 * klíčů položek, které ve skupině byly.
 *
 * Nic neblokuje a nic nenavrhuje: je to jen čtení a jeden zápis seznamu.
 */
final class MergedTargets
{
    /** Sloupec mapy se skupinami, které někdo nechal sloučené: `{cíl: [klíč zdroje, …]}`. */
    public const string COLUMN = 'merge_ok';

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    /**
     * Skupiny mapy, na které se má upozornit — největší první.
     *
     * @param array<string, mixed> $map řádek mapy
     * @return list<MergedGroup>
     */
    public function groups(array $map): array
    {
        $rows = $this->db->fetchAll(
            'SELECT e.* FROM [' . MapStore::ENTRIES . '] e WHERE e.[map] = %i AND ' . self::member('e')
            . ' AND e.[target_ref] IN (SELECT g.[target_ref] FROM [' . MapStore::ENTRIES . '] g WHERE g.[map] = %i AND ' . self::member('g')
            . ' GROUP BY g.[target_ref] HAVING COUNT(*) >= 2) ORDER BY e.[source_key]',
            (int) $map['id'],
            EntryAction::Map->value,
            EntryState::Approved->value,
            EntryState::Proposed->value,
            (int) $map['id'],
            EntryAction::Map->value,
            EntryState::Approved->value,
            EntryState::Proposed->value,
        );
        return self::compose(array_map(static fn (mixed $row): array => (array) $row, $rows), self::kept($map));
    }

    /**
     * Skupina, do které položka patří a na kterou se upozorňuje.
     *
     * @param array<string, mixed> $map řádek mapy
     */
    public function groupOf(array $map, int $entryId): ?MergedGroup
    {
        foreach ($this->groups($map) as $group) {
            if ($group->has($entryId)) {
                return $group;
            }
        }
        return null;
    }

    /**
     * Nechat sloučené: zapamatuje si položky skupiny — upozornění se
     * ukáže znovu, až do ní přibude další.
     *
     * @param array<string, mixed> $map řádek mapy
     */
    public function keep(array $map, MergedGroup $group): void
    {
        $kept = self::kept($map);
        $kept[$group->targetRef] = $group->sourceKeys();
        $this->db->updateWhere(
            MapStore::MAPS,
            [self::COLUMN => json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated' => new \DateTimeImmutable()],
            '[id] = %i',
            (int) $map['id'],
        );
    }

    /**
     * Jak se cíle skupin jmenují ve větě: „602100 Tržby z prodeje služeb“ —
     * klíč a název záznamu, bez záznamu jen klíč. Jeden dotaz.
     *
     * @param list<string> $refs reference `@klíč`
     * @return array<string, string> reference → text
     */
    public static function targetTexts(TargetTables $targets, string $table, array $refs, string $language): array
    {
        $keys = array_map(static fn (string $ref): string => ltrim($ref, '@'), $refs);
        $names = $targets->names($table, $keys, $language);
        $texts = [];
        foreach ($refs as $index => $ref) {
            $key = $keys[$index];
            $name = trim((string) ($names[$key] ?? ''));
            // Popisek podle vzoru tabulky klíč nést může — neopakuje se.
            $texts[$ref] = match (true) {
                $name === '' => $key,
                str_contains($name, $key) => $name,
                default => $key . ' ' . $name,
            };
        }
        return $texts;
    }

    /**
     * Čisté složení skupin z řádků položek — bez databáze.
     *
     * @param list<array<string, mixed>> $rows položky, které do skupin patří ({@see member()})
     * @param array<string, list<string>> $kept cíl → klíče položek, které někdo nechal sloučené
     * @return list<MergedGroup> skupiny o dvou a víc položkách, na které se upozorňuje; největší první
     */
    public static function compose(array $rows, array $kept): array
    {
        $byTarget = [];
        foreach ($rows as $row) {
            $byTarget[(string) $row['target_ref']][] = $row;
        }
        $groups = [];
        foreach ($byTarget as $target => $entries) {
            if (count($entries) < 2) {
                continue;
            }
            usort($entries, static fn (array $a, array $b): int => strnatcasecmp((string) $a['source_key'], (string) $b['source_key']));
            $group = new MergedGroup((string) $target, $entries);
            // Skupina někým ponechaná se ukáže znovu, jen když do ní přibyla položka.
            if (!isset($kept[(string) $target]) || array_diff($group->sourceKeys(), $kept[(string) $target]) !== []) {
                $groups[] = $group;
            }
        }
        usort($groups, static fn (MergedGroup $a, MergedGroup $b): int => [$b->count(), $a->targetRef] <=> [$a->count(), $b->targetRef]);
        return $groups;
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, list<string>> cíl → klíče položek ponechaných sloučené
     */
    public static function kept(array $map): array
    {
        $value = $map[self::COLUMN] ?? null;
        $decoded = is_string($value) && $value !== '' ? json_decode($value, true) : $value;
        if (!is_array($decoded)) {
            return [];
        }
        $kept = [];
        foreach ($decoded as $target => $keys) {
            if (is_array($keys)) {
                $kept[(string) $target] = array_values(array_map(strval(...), $keys));
            }
        }
        return $kept;
    }

    /**
     * Podmínka členství ve skupině: položka ve snímku s akcí „zmapovat“
     * a cílem, schválená, nebo navržená a nabízená. Parametry v pořadí:
     * akce, stav schváleno, stav navrženo.
     */
    private static function member(string $alias): string
    {
        return "{$alias}.[present] = 1 AND {$alias}.[action] = %s AND COALESCE({$alias}.[target_ref], '') <> ''"
            . " AND ({$alias}.[state] = %s OR ({$alias}.[state] = %s AND {$alias}.[" . NeededEntries::COLUMN . '] > ' . NeededEntries::NONE . '))';
    }
}
