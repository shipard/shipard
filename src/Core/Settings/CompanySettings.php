<?php

declare(strict_types=1);

namespace Shipard\Core\Settings;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Nastavení firmy (#56 D13, U18) — klíče `core_system_settings`, které říkají,
 * **čí** zdroj dat je a jak firma účtuje: název, účtová osnova, začátek
 * fiskálního roku, domácí měna, agenda DPH a ostatní rozhodnutí pod
 * `economy.`. Jediné místo výčtu:
 *
 *  - datová sada je nese s sebou (`SetupExporter` — vzhled a rozložení
 *    aplikace má navíc),
 *  - reset, který má zdroj dat vrátit do stavu „ještě nenastaveno“
 *    (`DataSourceReset::plan(companySettings: true)`), je maže — průvodce
 *    nastavením se pak ptá znovu.
 *
 * Sem **nepatří**, co si uživatel nastavil pro sebe nebo pro provoz: vzhled
 * a logo, odesílatelé a pravidla pošty, texty na tiscích, AI, přihlašování.
 */
final class CompanySettings
{
    /** Prefixy klíčů — každý klíč pod nimi je nastavení firmy. */
    public const array PREFIXES = ['economy.'];

    /** Jednotlivé klíče mimo prefixy. */
    public const array KEYS = ['app.name', 'app.shortName'];

    private function __construct()
    {
    }

    public static function covers(string $key): bool
    {
        if (in_array($key, self::KEYS, true)) {
            return true;
        }
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Klíče nastavení firmy, které zdroj dat právě má — abecedně.
     *
     * @return list<string>
     */
    public static function existingKeys(DataSourceConnection $db): array
    {
        $keys = [];
        foreach ($db->fetchAll('SELECT `key` FROM `' . SettingsStore::TABLE . '` ORDER BY `key`') as $row) {
            $key = (string) ($row['key'] ?? '');
            if (self::covers($key)) {
                $keys[] = $key;
            }
        }
        sort($keys, SORT_STRING);
        return $keys;
    }
}
