<?php

declare(strict_types=1);

namespace Shipard\Core\Time;

/**
 * Čas výměnného formátu ↔ místní čas zdroje dat (#179 D6) — **jediné místo**
 * převodu polí `date-time`.
 *
 * V databázi je místní čas zóny zdroje dat bez posunu (D1). Pole `date-time`
 * výměnných formátů (`source.extractedAt`, `fetchedAt`, `created` importu
 * Odeslané pošty) nesou okamžik: zapisují se s posunem zóny zdroje dat
 * a vstup s posunem se do zóny zdroje dat převede. Vstup bez posunu je místní
 * čas zdroje dat.
 *
 * Funkce pracují nad výchozí zónou procesu — tu nastavuje
 * {@see DataSourceTimeZone} (API po určení zdroje dat, `shpd-ds` při startu).
 *
 * REST, UI, MCP a datové sady tudy nejdou: hodnotu z databáze posílají bez
 * posunu (sada je přenosná mezi zdroji dat).
 *
 * Známá mez: hodina, která při přechodu na zimní čas nastane dvakrát
 * (`02:00`–`02:59`), se z hodnoty bez posunu čte jako zimní čas; hodina,
 * která při přechodu na letní čas neexistuje, se posune o hodinu dopředu.
 */
final class LocalDateTime
{
    /** Datum, nepovinně čas (na minuty, vteřiny nebo zlomky) a posun (`Z`, `±hh:mm`, `±hhmm`, `±hh`). */
    private const string PATTERN =
        '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,9})?)?)?(?:Z|z|[+-]\d{2}(?::?\d{2})?)?$/';

    private function __construct()
    {
    }

    /**
     * Vstup formátu → hodnota sloupce `datetime` (`Y-m-d H:i:s`, místní čas
     * zdroje dat). Posun ve vstupu se převede do zóny zdroje dat; hodnota bez
     * posunu je místní čas.
     *
     * @throws \InvalidArgumentException hodnota není ISO 8601 nebo datum
     *     neexistuje (`2026-02-30`) — volající ji převede na svůj nález
     */
    public static function fromInput(string $value): string
    {
        $value = trim($value);
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException("'{$value}' is not an ISO 8601 date-time");
        }
        try {
            $time = new \DateTimeImmutable($value);
        } catch (\Exception) {
            throw new \InvalidArgumentException("'{$value}' is not an ISO 8601 date-time");
        }
        // PHP neexistující datum potichu přetočí (30. 2. → 2. 3.) a jen varuje.
        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            throw new \InvalidArgumentException("'{$value}' is not a valid date-time");
        }
        return $time->setTimezone(self::zone())->format('Y-m-d H:i:s');
    }

    /**
     * Hodnota z databáze (místní čas zdroje dat) → ISO 8601 s posunem zóny
     * zdroje dat pro ten okamžik (`2026-07-01T10:00:00+02:00`). Prázdná
     * a nečitelná hodnota = null.
     */
    public static function toIso(string|\DateTimeInterface|null $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            // Objekt z databázové vrstvy nese čas stěny; zónu mu dává až zdroj dat.
            $value = $value->format('Y-m-d H:i:s');
        }
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value, self::zone())->setTimezone(self::zone())->format(\DATE_ATOM);
        } catch (\Exception) {
            return null;
        }
    }

    /** Teď jako hodnota pole `date-time` — s posunem zóny zdroje dat. */
    public static function nowIso(): string
    {
        return new \DateTimeImmutable('now', self::zone())->format(\DATE_ATOM);
    }

    /**
     * Okamžik v zóně zdroje dat — z něj se čtou hodnoty do databáze
     * (`format('Y-m-d')`, `format('Y-m-d H:i:s')`). Bez okamžiku teď.
     *
     * Pro kód, který bere čas parametrem (výchozí hodnoty dokladu, čas
     * přechodu stavu), aby ho test mohl postavit na pevný okamžik: okamžik
     * smí přijít v jakékoli zóně, místní čas zdroje dat z něj udělá až tady.
     */
    public static function at(?\DateTimeInterface $instant = null): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($instant ?? new \DateTimeImmutable())->setTimezone(self::zone());
    }

    private static function zone(): \DateTimeZone
    {
        return new \DateTimeZone(date_default_timezone_get());
    }
}
