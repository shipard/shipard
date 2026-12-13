<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy;

use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyShape;

/**
 * Adresní klíče řádku starého zdroje dat (#191 D29, §5.3c) — **jediné
 * místo**, které ví, z čeho se skládají: `source_id` (`sourceId`), `web_id`
 * (`webId`) a aliasy (`alias`), všechny malými písmeny, bez duplicit.
 * Používá je dokument (zápis do registru), vlastník klíčů, import a zdroj
 * lookupu. Pravidla tvaru jsou v registru ({@see AddressKeyShape}).
 */
final class LegacyKeys
{
    public const string TABLE = 'hosting_legacy_data_sources';

    public const string OWNER = 'legacyDataSources';

    /** Sloupce, ze kterých se klíče skládají. */
    public const array COLUMNS = ['source_id', 'web_id', 'aliases'];

    private function __construct()
    {
    }

    /**
     * Seznam aliasů ze sloupce (čárkami) nebo pole: normalizovaný, bez
     * prázdných a duplicit, v původním pořadí.
     *
     * @return list<string>
     */
    public static function parseAliases(mixed $value): array
    {
        $parts = is_array($value) ? $value : explode(',', (string) $value);
        $aliases = [];
        foreach ($parts as $part) {
            $alias = AddressKeyShape::normalize((string) $part);
            if ($alias !== '') {
                $aliases[$alias] = true;
            }
        }
        // Číselný alias (gid starého systému) by jako klíč pole byl int.
        return array_map('strval', array_keys($aliases));
    }

    /** @param list<string> $aliases */
    public static function formatAliases(array $aliases): ?string
    {
        return $aliases === [] ? null : implode(',', $aliases);
    }

    /**
     * @param list<string> $aliases
     * @return list<string> aliasy, které nesplní tvar aliasu registru
     */
    public static function invalidAliases(array $aliases): array
    {
        return array_values(array_filter(
            $aliases,
            static fn (string $alias): bool => AddressKeyShape::check(AddressKeyShape::KIND_ALIAS, $alias) !== null,
        ));
    }

    /**
     * Klíče řádku pro registr — `source_id` a `web_id` před aliasy; alias
     * shodný s některým z nich se vynechá.
     *
     * @param array<string, mixed> $row se sloupci COLUMNS (chybějící = prázdné)
     * @return list<array{kind: string, key: string}>
     */
    public static function keysOf(array $row): array
    {
        $keys = [];
        $seen = [];
        $sourceId = AddressKeyShape::normalize((string) ($row['source_id'] ?? ''));
        if ($sourceId !== '') {
            $keys[] = ['kind' => AddressKeyShape::KIND_SOURCE_ID, 'key' => $sourceId];
            $seen[$sourceId] = true;
        }
        $webId = AddressKeyShape::normalize((string) ($row['web_id'] ?? ''));
        if ($webId !== '' && !isset($seen[$webId])) {
            $keys[] = ['kind' => AddressKeyShape::KIND_WEB_ID, 'key' => $webId];
            $seen[$webId] = true;
        }
        foreach (self::parseAliases($row['aliases'] ?? '') as $alias) {
            if (!isset($seen[$alias])) {
                $keys[] = ['kind' => AddressKeyShape::KIND_ALIAS, 'key' => $alias];
                $seen[$alias] = true;
            }
        }
        return $keys;
    }

    /**
     * Sloupec řádku, ke kterému druh klíče patří (nález validace a importu).
     */
    public static function columnOf(string $kind): string
    {
        return match ($kind) {
            AddressKeyShape::KIND_SOURCE_ID => 'source_id',
            AddressKeyShape::KIND_WEB_ID => 'web_id',
            default => 'aliases',
        };
    }
}
