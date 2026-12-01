<?php

declare(strict_types=1);

namespace Shipard\Core\DevUpdate;

use Shipard\Core\Process\SystemPath;

/**
 * Prostředí podprocesů kontroly a aktualizace (#129 D20, D21). PHP-FPM
 * nepředává `PATH` (`clear_env`), proto ho dostávají potomci vždy napevno
 * — stejný v terminálu i v úloze dashboardu, aby pojistka `missingTool`
 * platila pro obojí. Git navíc nikdy nesmí čekat na heslo:
 * `GIT_TERMINAL_PROMPT=0` a `GIT_ASKPASS=/bin/true`. Zbytek prostředí
 * (HOME, LANG…) se dědí.
 */
final class UpdateEnvironment
{
    /** Alias systémové cesty — jediná definice je {@see SystemPath::DEFAULT}. */
    public const string DEFAULT_PATH = SystemPath::DEFAULT;

    /** Nástroje, bez kterých aktualizace nedoběhne (pojistka `missingTool`). */
    public const array TOOLS = ['git', 'composer', 'npm'];

    public const float FETCH_TIMEOUT_SECONDS = 30.0;
    public const float LOCAL_TIMEOUT_SECONDS = 10.0;

    private function __construct()
    {
    }

    /**
     * Prostředí potomka: zděděné + pevný PATH + git bez dotazů + `LC_ALL=C`
     * (anglické hlášky gitu v `error`).
     *
     * @return array<string, string>
     */
    public static function env(string $path = self::DEFAULT_PATH): array
    {
        // Jen proměnné, které proces doopravdy má: v requestu PHP-FPM vrací
        // `getenv()` i parametry FastCGI (`HTTP_AUTHORIZATION`, `HTTP_COOKIE`…)
        // a ty potomkovi nepatří.
        $env = [];
        foreach (array_keys(getenv()) as $key) {
            $value = is_string($key) ? getenv($key, true) : false;
            if (is_string($value)) {
                $env[$key] = $value;
            }
        }
        $env['PATH'] = $path;
        $env['GIT_TERMINAL_PROMPT'] = '0';
        $env['GIT_ASKPASS'] = '/bin/true';
        $env['LC_ALL'] = 'C';
        return $env;
    }

    /**
     * Absolutní cesta spustitelného `$name` v `$path`; null = chybí. Výchozí
     * je pevná cesta, ne `PATH` procesu — pojistka `missingTool` tak dává
     * stejný výsledek v terminálu i v úloze dashboardu.
     */
    public static function findTool(string $name, string $path = self::DEFAULT_PATH): ?string
    {
        // Prázdná cesta = nikde; `SystemPath` by ji vyložil jako PATH procesu.
        return $path === '' ? null : SystemPath::findTool($name, $path);
    }

    /**
     * Které z {@see TOOLS} v `$path` chybí.
     *
     * @return list<string>
     */
    public static function missingTools(string $path = self::DEFAULT_PATH): array
    {
        $missing = [];
        foreach (self::TOOLS as $tool) {
            if (self::findTool($tool, $path) === null) {
                $missing[] = $tool;
            }
        }
        return $missing;
    }
}
