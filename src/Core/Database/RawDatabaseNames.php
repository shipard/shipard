<?php

declare(strict_types=1);

namespace Shipard\Core\Database;

/**
 * Jediné místo vzoru názvu **surových databází** zdroje dat (#185 D18):
 * `<db zdroje dat>__raw_<n>` — samostatná databáze na stejném serveru, do
 * které se nahrává snímek cizího systému a kterou zdroj dat jen čte.
 *
 * Jádro surové databáze nezná jinak než podle tohoto vzoru: `ds-delete` je
 * tak smaže a `ds-list` spočítá, i když evidence snímků už neexistuje nebo
 * modul, který je založil, není aktivní. Stejně je pojmenovaný i dočasný
 * účet, pod kterým se snímek nahrává (`<db uživatel>_r<n>`) — po zabitém
 * procesu jde dohledat a smazat.
 */
final class RawDatabaseNames
{
    public const INFIX = '__raw_';
    public const LOADER_INFIX = '_r';

    private function __construct()
    {
    }

    /** Název surové databáze snímku `$number` zdroje dat s databází `$dsDatabase`. */
    public static function nameFor(string $dsDatabase, int $number): string
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('Raw database number must be positive');
        }
        return $dsDatabase . self::INFIX . $number;
    }

    /** Prefix všech surových databází zdroje dat — pro hledání podle názvu. */
    public static function prefixOf(string $dsDatabase): string
    {
        return $dsDatabase . self::INFIX;
    }

    /** `$database` je surová databáze zdroje dat `$dsDatabase` (prefix a jen číslice). */
    public static function belongsTo(string $database, string $dsDatabase): bool
    {
        $prefix = self::prefixOf($dsDatabase);
        return str_starts_with($database, $prefix)
            && preg_match('/^[1-9][0-9]*$/', substr($database, strlen($prefix))) === 1;
    }

    /**
     * Ze seznamu databází vybere surové databáze zdroje dat.
     *
     * @param list<string> $databases
     * @return list<string>
     */
    public static function filter(array $databases, string $dsDatabase): array
    {
        return array_values(array_filter(
            $databases,
            static fn (string $database): bool => self::belongsTo($database, $dsDatabase),
        ));
    }

    /** Dočasný účet, pod kterým se nahrává snímek `$number`. */
    public static function loaderUser(string $dsUser, int $number): string
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('Raw database number must be positive');
        }
        return $dsUser . self::LOADER_INFIX . $number;
    }

    public static function loaderUserPrefix(string $dsUser): string
    {
        return $dsUser . self::LOADER_INFIX;
    }

    /** `$user` je dočasný účet nahrávání zdroje dat s DB uživatelem `$dsUser`. */
    public static function isLoaderUser(string $user, string $dsUser): bool
    {
        $prefix = self::loaderUserPrefix($dsUser);
        return str_starts_with($user, $prefix)
            && preg_match('/^[1-9][0-9]*$/', substr($user, strlen($prefix))) === 1;
    }
}
