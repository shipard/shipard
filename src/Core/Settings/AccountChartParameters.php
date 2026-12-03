<?php

declare(strict_types=1);

namespace Shipard\Core\Settings;

/**
 * Dva parametry vrstvy C kolem účtové osnovy (#185 D90) — jediné místo,
 * které ví, jak se čtou a jak se na ně převádí hodnoty z doby před
 * rozdělením:
 *
 * - `economy.accountChart` = **druh osnovy** (`default` podnikatelé / `npo`
 *   neziskové organizace): účetní pravidla, nabídka účetních položek a která
 *   výchozí osnova se doplňuje,
 * - `economy.accountChartSeed` = **doplňovat výchozí osnovu** zvoleného druhu
 *   (JSON boolean).
 *
 * Nerozhodnutý kterýkoli z nich = výchozí osnova se nezakládá (D2, D6).
 * Hodnota `none` („vlastní osnova“) zanikla — vlastní rozvrh je druh
 * + doplňování `false`.
 */
final class AccountChartParameters
{
    public const KIND = 'economy.accountChart';
    public const SEED = 'economy.accountChartSeed';

    /** @var list<string> */
    public const KINDS = ['default', 'npo'];

    /** Hodnota druhu z doby před rozdělením: vlastní osnova, neseedovat. */
    public const LEGACY_NONE = 'none';

    /**
     * Značka, že zdroj dat už převodem hodnot prošel. Mimo prefix
     * `economy.`, aby ji nenesly datové sady. Doplnění chybějícího
     * doplňování na `true` platí jen pro zdroj dat z doby před rozdělením —
     * na novém zdroji je chybějící klíč rozhodnutí, které ještě nepadlo.
     */
    public const CONVERTED_MARKER = 'core.upgrade.accountChartSeed';

    /** Druh osnovy, nebo null = nerozhodnuto (i neznámá hodnota). */
    public static function kind(SettingsStore $settings): ?string
    {
        $kind = $settings->get(self::KIND);
        return is_string($kind) && in_array($kind, self::KINDS, true) ? $kind : null;
    }

    /** Doplňovat výchozí osnovu: true / false, nebo null = nerozhodnuto. */
    public static function seed(SettingsStore $settings): ?bool
    {
        $seed = $settings->get(self::SEED);
        return is_bool($seed) ? $seed : null;
    }

    /**
     * Druh osnovy, jejíž výchozí účty se mají doplnit; null = nedoplňovat
     * (nerozhodnutý druh, nerozhodnuté nebo vypnuté doplňování).
     */
    public static function kindToSeed(SettingsStore $settings): ?string
    {
        return self::seed($settings) === true ? self::kind($settings) : null;
    }

    /**
     * Převod hodnot z doby před rozdělením — čistá funkce, vrací jen klíče,
     * které se mají zapsat.
     *
     * | Dnes | Po převodu |
     * |---|---|
     * | druh `none` | druh `default`, doplňování `false` (chybí-li) |
     * | druh `default` / `npo`, doplňování chybí | doplňování `true` — jen s `$fillMissingSeed` |
     * | druh chybí | beze změny |
     * | doplňování už existuje | beze změny |
     *
     * @return array<string, string|bool>
     */
    public static function convertLegacy(mixed $kind, mixed $seed, bool $fillMissingSeed): array
    {
        if ($kind === self::LEGACY_NONE) {
            $changes = [self::KIND => 'default'];
            if ($seed === null) {
                $changes[self::SEED] = false;
            }
            return $changes;
        }
        if ($fillMissingSeed && $seed === null && is_string($kind) && in_array($kind, self::KINDS, true)) {
            return [self::SEED => true];
        }
        return [];
    }

    /**
     * Převede hodnoty zdroje dat (krok `ds-upgrade`). Jen zapisuje
     * nastavení — provisionery nespouští. `none` se převádí vždy,
     * chybějící doplňování se doplní jen při prvním běhu na zdroji dat.
     *
     * @return array<string, string|bool> zapsané klíče (prázdné = beze změny)
     */
    public static function convertStored(SettingsStore $settings): array
    {
        $firstRun = $settings->get(self::CONVERTED_MARKER) !== true;
        $changes = self::convertLegacy($settings->get(self::KIND), $settings->get(self::SEED), $firstRun);
        foreach ($changes as $key => $value) {
            $settings->set($key, $value);
        }
        if ($firstRun) {
            $settings->set(self::CONVERTED_MARKER, true);
        }
        return $changes;
    }
}
