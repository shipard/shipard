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
 *    kraji), ne jen z číslic (`format`); rezervovaná jsou jména
 *    {@see ReservedNames::WEB_IDS} (`reserved`). Předpony `new-` a `old-`
 *    jsou rezervované **jen pro samoobsluhu portálu**
 *    ({@see self::checkSelfServiceWebId()}) — správce hostingu jimi zakládá
 *    adresy převodu (#191 D9, D18);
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

    /**
     * Předpony web_id vyhrazené pro adresy převodu (#191 D9, D14) — smí je
     * použít jen správce hostingu, samoobsluha portálu ne.
     */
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
     * Pravidla `web_id` pro každého — rezervovaná jména, tvar, ne jen
     * číslice. Bere je dokument tabulky zdrojů dat (formulář administrace,
     * import, hosting-sync); bez databáze.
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
        return null;
    }

    /**
     * Pravidla `web_id` pro samoobsluhu portálu (`check-web-id`,
     * `create-datasource`): pravidla pro každého a navíc rezervované
     * předpony {@see self::RESERVED_PREFIXES}.
     *
     * @return null|'format'|'reserved'
     */
    public static function checkSelfServiceWebId(string $key): ?string
    {
        $error = self::checkWebId($key);
        if ($error !== null) {
            return $error;
        }
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return 'reserved';
            }
        }
        return null;
    }
}
