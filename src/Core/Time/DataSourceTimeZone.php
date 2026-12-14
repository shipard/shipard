<?php

declare(strict_types=1);

namespace Shipard\Core\Time;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Module\ModulePathResolver;

/**
 * Časová zóna zdroje dat — **jediné místo**, kde se určuje a uplatní
 * (#179 D2, D3).
 *
 * V databázi je místní čas zóny zdroje dat (D1). Zóna je klíč `timeZone`
 * (jméno IANA) v `config/main.json`; chybí-li, platí výchozí zóna země zdroje
 * dat ({@see CountryTimeZones}). Neplatné jméno, nebo chybějící klíč u země
 * bez výchozí zóny, je {@see TimeZoneException} — zdroj dat se nenačte.
 *
 * Uplatnění = `date_default_timezone_set()`: po určení zdroje dat v API
 * (`public/index.php`) a při startu `shpd-ds` uvnitř zdroje dat. Procesy mimo
 * zdroj dat (`shpd-server`, vývojářský dashboard, `shpd-ds` mimo adresář
 * zdroje dat) běží výslovně v UTC ({@see server()}) — `date.timezone`
 * v `php.ini` nerozhoduje. `date()` a `new \DateTimeImmutable()` se proto
 * v kódu nemění: vracejí čas zóny zdroje dat.
 */
final class DataSourceTimeZone
{
    /** Zóna procesů mimo zdroj dat. */
    public const string SERVER_ZONE = 'UTC';

    private function __construct()
    {
    }

    /** @throws TimeZoneException */
    public static function resolve(DataSourceConfig $config, ModulePathResolver $modules): ResolvedTimeZone
    {
        return self::resolveValues($config->hasTimeZone(), $config->getTimeZoneRaw(), $config->getCountry(), $modules);
    }

    /**
     * Totéž nad surovým obsahem `main.json` — pro přehledy, které soubor čtou
     * shovívavě bez {@see DataSourceConfig} (`ds-list`).
     *
     * @param array<string, mixed> $mainConfig
     * @throws TimeZoneException
     */
    public static function resolveMainConfig(array $mainConfig, ModulePathResolver $modules): ResolvedTimeZone
    {
        $country = $mainConfig['country'] ?? null;
        return self::resolveValues(
            array_key_exists('timeZone', $mainConfig),
            $mainConfig['timeZone'] ?? null,
            // Stejný přechodný fallback jako DataSourceConfig::getCountry().
            is_string($country) && $country !== '' ? $country : 'cz',
            $modules,
        );
    }

    /**
     * Uplatní zónu zdroje dat na proces. Při chybě zónu procesu nemění.
     *
     * @throws TimeZoneException
     */
    public static function apply(DataSourceConfig $config, ModulePathResolver $modules): ResolvedTimeZone
    {
        $resolved = self::resolve($config, $modules);
        date_default_timezone_set($resolved->zone);
        return $resolved;
    }

    /** Proces mimo zdroj dat běží v UTC. */
    public static function server(): void
    {
        date_default_timezone_set(self::SERVER_ZONE);
    }

    /**
     * Start `shpd-ds`: uvnitř zdroje dat (`config/main.json` v adresáři) zóna
     * zdroje dat, jinak UTC. Nepoužitelný `main.json` nechá UTC a chybu
     * neřeší — ohlásí ji příkaz, který konfiguraci potřebuje.
     *
     * @return string|null text chyby, když zónu zdroje dat nejde určit
     *     (proces pak běží v UTC a aplikace příkazy odmítne)
     */
    public static function applyForDirectory(string $dsDir, ModulePathResolver $modules): ?string
    {
        self::server();
        if (!is_file(rtrim($dsDir, '/') . '/config/main.json')) {
            return null;
        }
        try {
            $config = new DataSourceConfig($dsDir);
        } catch (\RuntimeException) {
            return null;
        }
        try {
            self::apply($config, $modules);
        } catch (TimeZoneException $e) {
            return $e->getMessage();
        }
        return null;
    }

    /**
     * Platné jméno zóny = identifikátor IANA, který PHP zná (`Europe/Prague`,
     * `UTC`). Posun (`+02:00`), zkratka (`CEST`) ani zastaralý alias neprojde
     * — uložené časy musí mít zónu s pravidly letního času a jedním jménem.
     */
    public static function isValid(mixed $name): bool
    {
        return is_string($name) && $name !== '' && in_array($name, \DateTimeZone::listIdentifiers(), true);
    }

    /** @throws TimeZoneException */
    private static function resolveValues(bool $hasKey, mixed $raw, string $country, ModulePathResolver $modules): ResolvedTimeZone
    {
        if ($hasKey) {
            if (!self::isValid($raw)) {
                throw TimeZoneException::invalid($raw);
            }
            return new ResolvedTimeZone($raw, ResolvedTimeZone::SOURCE_CONFIG);
        }

        // Soubor zemí se čte jen tady — zdroj dat s klíčem ho nepotřebuje.
        $zone = CountryTimeZones::zoneOf($country, $modules);
        if ($zone === null) {
            throw TimeZoneException::missing($country);
        }
        if (!self::isValid($zone)) {
            throw TimeZoneException::invalid($zone);
        }
        return new ResolvedTimeZone($zone, ResolvedTimeZone::SOURCE_COUNTRY);
    }
}
