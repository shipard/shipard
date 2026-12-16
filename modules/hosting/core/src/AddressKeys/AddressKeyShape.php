<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

/**
 * Tvar adresního klíče (#191 D29, docs/hosting.md §5.3c) — čistá pravidla
 * bez databáze, jediné místo, které zná, jak smí klíč vypadat. Platí pro
 * nový nebo změněný klíč; historické hodnoty validace dokumentů nehlídá.
 *
 *  - společné: normalizovaný klíč je `[a-z0-9-]`, 1–60 znaků
 *    ({@see self::MAX_LENGTH} = délka sloupce `key`);
 *  - `webId`: {@see self::WEB_ID_PATTERN} (3–50 znaků, bez pomlčky na
 *    kraji), ne jen z číslic (`format`); rezervované jsou předpony `new-`
 *    a `old-` a jména {@see ReservedNames::WEB_IDS} (`reserved`);
 *  - `sourceId`, `alias`: `[a-z0-9-]{1,40}`;
 *  - `dsId`: tvar `xxxx-xxxx-xxxx-xxxx`;
 *  - `reserved`: jen společné pravidlo (rezervovaná jména smí být kratší
 *    než `web_id`, třeba `hq`).
 */
final class AddressKeyShape
{
    public const string WEB_ID_PATTERN = '/^[a-z0-9][a-z0-9-]{1,48}[a-z0-9]$/';
    public const string SOURCE_ID_PATTERN = '/^[a-z0-9-]{1,40}$/';
    public const string DS_ID_PATTERN = '/^[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}$/';
    public const string KEY_PATTERN = '/^[a-z0-9-]{1,60}$/';
    public const int MAX_LENGTH = 60;

    /** Předpony web_id vyhrazené pro budoucí přesměrování (#191 D14). */
    public const array RESERVED_PREFIXES = ['new-', 'old-'];

    public const string KIND_DS_ID = 'dsId';
    public const string KIND_WEB_ID = 'webId';
    public const string KIND_SOURCE_ID = 'sourceId';
    public const string KIND_ALIAS = 'alias';
    public const string KIND_RESERVED = 'reserved';

    public const array KINDS = [
        self::KIND_DS_ID,
        self::KIND_WEB_ID,
        self::KIND_SOURCE_ID,
        self::KIND_ALIAS,
        self::KIND_RESERVED,
    ];

    private function __construct()
    {
    }

    /** Oříznutí a malá písmena — před každým porovnáním i uložením. */
    public static function normalize(string $key): string
    {
        return mb_strtolower(trim($key));
    }

    /**
     * Kontrola normalizovaného klíče daného druhu.
     *
     * @return null|'format'|'reserved' `null` = v pořádku
     */
    public static function check(string $kind, string $key): ?string
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown address key kind '{$kind}'");
        }
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return 'format';
        }

        return match ($kind) {
            self::KIND_DS_ID => preg_match(self::DS_ID_PATTERN, $key) === 1 ? null : 'format',
            self::KIND_SOURCE_ID, self::KIND_ALIAS => preg_match(self::SOURCE_ID_PATTERN, $key) === 1 ? null : 'format',
            self::KIND_RESERVED => null,
            self::KIND_WEB_ID => self::checkWebId($key),
        };
    }

    /**
     * Formát a rezervace `web_id` — sdílené s portálovým `check-web-id`,
     * které pracuje bez databáze.
     *
     * @return null|'format'|'reserved'
     */
    public static function checkWebId(string $key): ?string
    {
        // Rezervované jméno dřív než tvar: `hq` a `ns` jsou kratší než
        // WEB_ID_PATTERN dovolí a uživatel má vědět, proč nejdou.
        if (in_array($key, ReservedNames::WEB_IDS, true)) {
            return 'reserved';
        }
        if (preg_match(self::WEB_ID_PATTERN, $key) !== 1 || ctype_digit($key)) {
            return 'format';
        }
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return 'reserved';
            }
        }
        return null;
    }
}
