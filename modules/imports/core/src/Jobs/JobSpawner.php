<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Jobs;

use Shipard\Cli\BinPaths;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Process\DetachedProcess;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Spuštění úlohy převodu na pozadí z requestu (#185 D58, task U2; vzor
 * `Core\Module\AddonChangeSpawner`): odpojený
 * `shpd-ds raw-fetch <kód> --job=<id> [--att]` v adresáři zdroje dat —
 * stejný příkaz jako z konzole, uvnitř requestu neběží nic. Selhání spawnu
 * je provozní stav (false), volající úlohu uzavře jako neúspěšnou.
 *
 * Proces běží pod uživatelem PHP-FPM: přečte SSH identitu serveru
 * i admin přístup k databázi ze `server.json` a `sudo` nepotřebuje.
 *
 * Výpis procesu jde do `imports-jobs.log` vedle logu aplikace — konec
 * výpisu si do evidence úloh zapisuje proces sám, soubor je záchranná síť
 * pro pád PHP. Ne do `tmp/` zdroje dat: ten je pro krátce žijící tajemství.
 */
final class JobSpawner
{
    /**
     * @param list<string>|null $command argv prefix pro `shpd-ds` (šev pro testy)
     */
    public function __construct(
        private readonly string $dsPath,
        private readonly ?array $command = null,
        private readonly ?string $logFile = null,
    ) {
    }

    public function spawnFetch(SourceCode $code, int $jobId, bool $attachmentsOnly): bool
    {
        $argv = [
            ...($this->command ?? BinPaths::shpdDsCommand()),
            'raw-fetch',
            $code->code(),
            '--job=' . $jobId,
            ...($attachmentsOnly ? ['--att'] : []),
            '--no-ansi',
        ];

        $ok = DetachedProcess::spawn($argv, $this->dsPath, $this->logFile ?? self::defaultLogFile());
        if (!$ok) {
            ErrorLogger::warn('import job process could not be started', [
                'source' => $code->code(),
                'job' => $jobId,
                'attachmentsOnly' => $attachmentsOnly,
            ]);
        }
        return $ok;
    }

    public static function defaultLogFile(): ?string
    {
        try {
            $serverConfig = new ServerConfig();
            $serverConfig->load();
            $dir = dirname($serverConfig->getLogFile());
            return is_dir($dir) && is_writable($dir) ? $dir . '/imports-jobs.log' : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
