<?php

declare(strict_types=1);

namespace Shipard\Core\Time;

use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;

/**
 * Výchozí časová zóna země (#179 D2) — pole `timeZone` v datech zemí modulu
 * `world.base` (`config/countries.jsonc`). Pole mají jen země s jedinou
 * zónou a evropské země s hlavní zónou; země bez pole výchozí zónu nemá.
 *
 * Čte se přímo soubor modulu, ne zkompilovaná konfigurace zdroje dat: zónu
 * potřebuje `ds-create` (konfigurace ještě není) i bootstrap API před čímkoli
 * dalším. Soubor se načte nejvýš jednou za proces.
 */
final class CountryTimeZones
{
    public const string MODULE = 'world.base';
    public const string FILE = 'config/countries.jsonc';

    /** @var array<string, array<string, string>> cesta souboru → země → zóna */
    private static array $cache = [];

    /** Výchozí zóna země (kód ISO 3166-1 alpha-2 malými písmeny); null = země ji nemá. */
    public static function zoneOf(string $country, ModulePathResolver $modules): ?string
    {
        return self::all($modules)[$country] ?? null;
    }

    /** @return array<string, string> země → zóna; prázdné bez modulu nebo souboru */
    public static function all(ModulePathResolver $modules): array
    {
        $path = $modules->getPath(self::MODULE);
        if ($path === null) {
            return [];
        }
        $file = $path . '/' . self::FILE;
        return self::$cache[$file] ??= self::load($file);
    }

    /** @return array<string, string> */
    private static function load(string $file): array
    {
        $content = @file_get_contents($file);
        if ($content === false) {
            return [];
        }
        $countries = JsoncParser::parse($content);
        $zones = [];
        foreach (is_array($countries) ? $countries : [] as $code => $country) {
            $zone = is_array($country) ? ($country['timeZone'] ?? null) : null;
            if (is_string($zone) && $zone !== '') {
                $zones[(string) $code] = $zone;
            }
        }
        return $zones;
    }
}
