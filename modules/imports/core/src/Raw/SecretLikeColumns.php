<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/**
 * Pravidlo „sloupec podle názvu vypadá jako tajemství“ (#185 D39, task
 * `raw-redact-columns.md` U4) — **jediné místo pravidla v PHP**. Stejné
 * pravidlo má balič (`scripts/raw-pack/raw-pack-mysql.py`,
 * `SECRET_LIKE_PARTS`); shodu obou stran hlídají testy nad
 * `tests/Fixtures/raw/secret-like-columns.json`.
 *
 * Podezřelý sloupec je varování, ne chyba — pravidlo je záměrně hrubé
 * (`basalt` obsahuje `salt`).
 */
final class SecretLikeColumns
{
    /** Části názvu sloupce, bez ohledu na velikost písmen. */
    public const PARTS = [
        'passw', 'pwd', 'token', 'secret', 'apikey', 'api_key',
        'privatekey', 'private_key', 'salt', 'loginhash',
    ];

    public static function matches(string $column): bool
    {
        // `strtolower()` převádí jen ASCII — stejně jako balič.
        $lowered = strtolower($column);
        foreach (self::PARTS as $part) {
            if (str_contains($lowered, $part)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Podezřelé sloupce, které nejsou mezi vymazanými.
     *
     * @param array<string, list<string>> $columns tabulka → sloupce
     * @param array<string, list<string>> $redacted tabulka → vymazané sloupce
     * @return array<string, list<string>>
     */
    public static function find(array $columns, array $redacted): array
    {
        $found = [];
        foreach ($columns as $table => $names) {
            $covered = $redacted[$table] ?? [];
            $suspicious = array_values(array_filter(
                $names,
                static fn (string $name): bool => !in_array($name, $covered, true) && self::matches($name),
            ));
            if ($suspicious !== []) {
                $found[$table] = $suspicious;
            }
        }
        return $found;
    }
}
