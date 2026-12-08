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
 * `shpd-ds raw-fetch <kód> --job=<id> [--att]`,
 * `shpd-ds import-rebuild <kód> --job=<id>`, `shpd-ds import-start-over <kód>
 * --job=<id>`, nebo `shpd-ds import-convert <kód> --area=<id> --job=<id>`
 * v adresáři zdroje dat —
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
        return $this->spawn(
            ['raw-fetch', $code->code(), '--job=' . $jobId, ...($attachmentsOnly ? ['--att'] : [])],
            ['source' => $code->code(), 'job' => $jobId, 'attachmentsOnly' => $attachmentsOnly],
        );
    }

    /**
     * Přestavět z rozhodnutí (#185 D72, #196 D146): `shpd-ds import-rebuild <kód> --job=<id>`.
     * Úlohu založila akce — potvrzení už proběhlo v jejím dialogu, příkaz
     * se s `--job` neptá.
     */
    public function spawnRebuild(SourceCode $code, int $jobId): bool
    {
        return $this->spawn(
            ['import-rebuild', $code->code(), '--job=' . $jobId],
            ['source' => $code->code(), 'job' => $jobId, 'kind' => Job::KIND_REBUILD],
        );
    }

    /**
     * Začít od začátku (#196 D146): `shpd-ds import-start-over <kód> --job=<id>`.
     * Potvrzení proběhlo v dialogu akce — příkaz se s `--job` neptá.
     */
    public function spawnStartOver(SourceCode $code, int $jobId): bool
    {
        return $this->spawn(
            ['import-start-over', $code->code(), '--job=' . $jobId],
            ['source' => $code->code(), 'job' => $jobId, 'kind' => Job::KIND_START_OVER],
        );
    }

    /**
     * Převod záznamů oblasti (#185 D113, D118):
     * `shpd-ds import-convert <kód> --area=<id> --job=<id> [--dry-run]` —
     * `--dry-run` je Zkontrolovat.
     */
    public function spawnRecords(SourceCode $code, int $jobId, string $areaId, bool $check): bool
    {
        return $this->spawn(
            ['import-convert', $code->code(), '--area=' . $areaId, '--job=' . $jobId, ...($check ? ['--dry-run'] : [])],
            ['source' => $code->code(), 'job' => $jobId, 'kind' => Job::KIND_RECORDS, 'area' => $areaId, 'check' => $check],
        );
    }

    /**
     * @param list<string> $arguments příkaz `shpd-ds` s argumenty
     * @param array<string, mixed> $context kontext do logu, když se proces nespustí
     */
    private function spawn(array $arguments, array $context): bool
    {
        $argv = [...($this->command ?? BinPaths::shpdDsCommand()), ...$arguments, '--no-ansi'];

        $ok = DetachedProcess::spawn($argv, $this->dsPath, $this->logFile ?? self::defaultLogFile());
        if (!$ok) {
            ErrorLogger::warn('import job process could not be started', $context);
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
