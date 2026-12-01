<?php

declare(strict_types=1);

namespace Shipard\Core\Process;

/**
 * Systémový `PATH` a hledání nástrojů v něm (#185 D64) — jediné místo, kde
 * PHP ručně prochází `PATH`.
 *
 * PHP-FPM běží s `clear_env = yes`, takže request `PATH` nemá. `execvp` si
 * pak pomůže vlastní výchozí cestou (`/bin:/usr/bin`), ale kód, který nástroj
 * hledá sám, nenašel nic. Proto má hledání i odpojené procesy
 * ({@see DetachedProcess}) společnou výchozí cestu — stejnou jako cron
 * a aktualizace vývojového serveru.
 *
 * `PATH` se čte jen ze skutečného prostředí procesu (`getenv(…, true)`):
 * v requestu by `getenv('PATH')` vrátil i parametr FastCGI, který proces
 * ani jeho potomci nemají.
 */
final class SystemPath
{
    public const string DEFAULT = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    private function __construct()
    {
    }

    /** `PATH` procesu; null = chybí nebo je prázdný. */
    public static function ofProcess(): ?string
    {
        $path = getenv('PATH', true);
        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * Absolutní cesta spustitelného `$name`; null = chybí.
     *
     * @param string|null $path kde hledat; null nebo prázdný = `PATH` procesu,
     *                          a když ho proces nemá, {@see DEFAULT}
     */
    public static function findTool(string $name, ?string $path = null): ?string
    {
        if ($name === '') {
            return null;
        }
        if ($path === null || $path === '') {
            $path = self::ofProcess() ?? self::DEFAULT;
        }
        foreach (explode(':', $path) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/') . '/' . $name;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }
}
