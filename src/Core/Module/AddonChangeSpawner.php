<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

use Shipard\Cli\BinPaths;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Process\DetachedProcess;

/**
 * Spuštění změny modulů na pozadí z requestu stránky Doplňky (#178 D4):
 * odpojený `shpd-ds ds-module <akce> <id> --change=<id změny>` v adresáři
 * zdroje dat — stejná cesta jako z konzole, `ds-upgrade` neběží uvnitř
 * requestu. Vzor `PreprocessSpawner`: selhání spawnu je provozní stav
 * (false), volající změnu uzavře jako neúspěšnou.
 *
 * Výpis procesu jde do `ds-module.log` vedle logu aplikace — konec výpisu
 * si do evidence změn zapisuje proces sám, soubor je záchranná síť pro pád
 * PHP. Ne do `tmp/` zdroje dat: ten je pro krátce žijící tajemství
 * (`PermissionSpec`), nic v něm nemá přežít požadavek.
 */
final class AddonChangeSpawner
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

    /** @param string $action akce `ds-module`: enable | disable | finish */
    public function spawn(string $action, string $moduleId, int $changeId): bool
    {
        $argv = [
            ...($this->command ?? BinPaths::shpdDsCommand()),
            'ds-module',
            $action,
            $moduleId,
            '--change=' . $changeId,
            '--no-ansi',
        ];

        $ok = DetachedProcess::spawn($argv, $this->dsPath, $this->logFile ?? self::defaultLogFile());
        if (!$ok) {
            ErrorLogger::warn('module change process could not be started', [
                'module' => $moduleId,
                'action' => $action,
                'change' => $changeId,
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
            return is_dir($dir) && is_writable($dir) ? $dir . '/ds-module.log' : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
