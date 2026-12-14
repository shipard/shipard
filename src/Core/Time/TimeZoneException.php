<?php

declare(strict_types=1);

namespace Shipard\Core\Time;

/**
 * Časovou zónu zdroje dat nejde určit (#179 D2): neplatné jméno v `main.json`,
 * nebo chybějící klíč u země bez výchozí zóny. Zdroj dat se s ní nenačte
 * (fail-closed) — API vrací 503, `shpd-ds` odmítne příkaz.
 */
final class TimeZoneException extends \RuntimeException
{
    public const string INVALID = 'invalid';
    public const string MISSING = 'missing';

    private function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function invalid(mixed $value): self
    {
        $shown = is_string($value) ? "'{$value}'" : gettype($value);
        return new self(self::INVALID, "timeZone {$shown} in config/main.json is not a valid IANA time zone name");
    }

    public static function missing(string $country): self
    {
        return new self(
            self::MISSING,
            "config/main.json has no timeZone and country '{$country}' has no default time zone",
        );
    }
}
