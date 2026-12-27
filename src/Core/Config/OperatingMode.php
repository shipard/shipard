<?php

declare(strict_types=1);

namespace Shipard\Core\Config;

/**
 * Režim zdroje dat (#56 D11): zkušební, převod, nebo ostrý. Žije v
 * `config/main.json` pod klíčem `operatingMode` s hodnotami `trial`
 * a `conversion`; **ostrý režim klíč nemá** — chybějící klíč je `live`.
 *
 * Co režim dovoluje:
 *
 * |                              | trial | conversion | live |
 * |------------------------------|-------|------------|------|
 * | `ds-reset` na produkci       | ano   | ano        | ne   |
 * | výchozí data při `ds-upgrade`| ano   | ne         | ano  |
 * | pošta a evidence tržeb ven   | beze změny | nic   | ano  |
 *
 * Jediný výklad syrového `main.json` je {@see fromMainConfig()} — čte ho
 * {@see DataSourceConfig::operatingMode()} i přehled zdrojů dat, který
 * `DataSourceConfig` nestaví. Neplatná hodnota je ostrý režim: překlep nesmí
 * povolit mazání dat. S třídou dat ({@see DataClass}) ani se stavem zdroje
 * dat režim nesouvisí.
 */
enum OperatingMode: string
{
    /** Zkušební zdroj dat — jde resetovat i na produkci, jinak běží jako ostrý. */
    case Trial = 'trial';

    /** Cíl převodu dat (#185 D65) — bez výchozích dat, nic neposílá ven. */
    case Conversion = 'conversion';

    /** Ostrý provoz — v `main.json` bez klíče. */
    case Live = 'live';

    public const string CONFIG_KEY = 'operatingMode';

    /** Kdy se režim naposledy změnil (ISO 8601 v UTC); zůstává i v ostrém režimu. */
    public const string CHANGED_KEY = 'operatingModeChanged';

    /** Starší zápis režimu převodu (`"conversion": true`) — platí, dokud `operatingMode` chybí. */
    public const string LEGACY_CONVERSION_KEY = 'conversion';

    /**
     * Režim z dekódovaného `main.json`. Je-li klíč `operatingMode` přítomný,
     * rozhoduje jen on — i neplatný (pak ostrý režim). Chybí-li, platí starší
     * `"conversion": true` (jen přesné `true`).
     *
     * @param array<string, mixed> $config
     */
    public static function fromMainConfig(array $config): self
    {
        if (array_key_exists(self::CONFIG_KEY, $config)) {
            $raw = $config[self::CONFIG_KEY];
            return self::isValidConfigValue($raw) ? self::from($raw) : self::Live;
        }
        return ($config[self::LEGACY_CONVERSION_KEY] ?? null) === true ? self::Conversion : self::Live;
    }

    /**
     * Klíč `operatingMode` je v `main.json` a nemá platnou hodnotu — zdroj
     * dat pak běží jako ostrý a hlásí to `doctor` a `ds-mode show`.
     *
     * @param array<string, mixed> $config
     */
    public static function isInvalidInMainConfig(array $config): bool
    {
        return array_key_exists(self::CONFIG_KEY, $config) && !self::isValidConfigValue($config[self::CONFIG_KEY]);
    }

    /** Hodnota, kterou smí klíč nést: přesně `trial` nebo `conversion` (ostrý režim se nezapisuje). */
    public static function isValidConfigValue(mixed $raw): bool
    {
        return $raw === self::Trial->value || $raw === self::Conversion->value;
    }

    /** Hodnota klíče v `main.json`; `null` = klíč se nezapisuje (ostrý režim). */
    public function configValue(): ?string
    {
        return $this === self::Live ? null : $this->value;
    }

    /** Smí `ds-reset` běžet i na produkčním serveru? */
    public function allowsProductionReset(): bool
    {
        return $this !== self::Live;
    }

    /**
     * Přechod do zkušebního režimu nebo do převodu příkazem `ds-mode`:
     *
     * | z \ do       | trial      | conversion |
     * |--------------|------------|------------|
     * | `live`       | potvrzení  | potvrzení  |
     * | `trial`      | beze změny | ano        |
     * | `conversion` | ne         | beze změny |
     *
     * Z převodu do zkušebního režimu cesta nevede: zdroj dat nemá výchozí
     * data. Přechod **do ostrého** režimu není pouhé přepnutí (fronty,
     * výchozí data, cron) a tudy nejde — odjinud než z ostrého je odmítnutý.
     */
    public function transitionTo(self $to): OperatingModeTransition
    {
        return match (true) {
            $this === $to => OperatingModeTransition::Unchanged,
            $to === self::Live => OperatingModeTransition::Refused,
            $this === self::Live => OperatingModeTransition::NeedsConfirmation,
            $this === self::Trial => OperatingModeTransition::Allowed,
            default => OperatingModeTransition::Refused,
        };
    }
}
