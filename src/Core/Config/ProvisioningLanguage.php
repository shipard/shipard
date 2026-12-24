<?php

declare(strict_types=1);

namespace Shipard\Core\Config;

/**
 * Jazyk výchozích dat zdroje dat (#223 U28) — v něm `ds-upgrade` zakládá
 * záznamy, jejichž název jde z konfigurace modulů (provisionery modulů,
 * druhy míst). **Jediné místo pravidla.**
 *
 *  1. `defaultLanguage` z `main.json`, je-li uvedený,
 *  2. jinak hlavní jazyk země zdroje dat (první položka `languages`
 *     v číselníku zemí), je-li to jazyk rozhraní,
 *  3. jinak `en`.
 *
 * Krok 2 je pro starší zdroje dat bez klíče: `ds-create` jazyk zapisuje vždy
 * a bere jen jazyk rozhraní, proto se ani tady jiný neodvozuje. Bez pravidla
 * dostal český zdroj dat bez klíče názvy anglicky — fallback jazyka rozhraní
 * ({@see DataSourceConfig::getDefaultLanguage()}) je `en`.
 *
 * Jazyk rozhraní, tisků, sestav a datových sad se tímto **neřídí** — ten
 * dál dává `getDefaultLanguage()`.
 */
final class ProvisioningLanguage
{
    public const FALLBACK = 'en';

    /** cfgItem číselníku zemí; pole `languages` není lokalizované. */
    private const COUNTRIES_ITEM = 'world.base.countries';

    /**
     * @param string $dsDir adresář zdroje dat se zkompilovanou konfigurací
     */
    public static function forDataSource(DataSourceConfig $dsConfig, string $dsDir): string
    {
        if ($dsConfig->hasDefaultLanguage()) {
            return $dsConfig->getDefaultLanguage();
        }
        try {
            $countries = ConfigRuntime::load($dsDir, self::FALLBACK)->cfgItem(self::COUNTRIES_ITEM);
        } catch (\Throwable) {
            return self::FALLBACK;
        }
        return self::ofCountry($dsConfig->getCountry(), is_array($countries) ? $countries : []);
    }

    /**
     * Hlavní jazyk země, je-li to jazyk rozhraní; jinak (i pro zemi, kterou
     * číselník nezná) `en`.
     *
     * @param array<string, mixed> $countries cfgItem `world.base.countries`
     */
    public static function ofCountry(string $country, array $countries): string
    {
        $entry = $countries[strtolower(trim($country))] ?? null;
        $main = is_array($entry) && is_array($entry['languages'] ?? null) ? ($entry['languages'][0] ?? null) : null;

        return is_string($main) && in_array($main, ConfigCompiler::UI_LANGUAGES, true) ? $main : self::FALLBACK;
    }
}
