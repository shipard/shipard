<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

use Shipard\Cli\BinPaths;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Process\DetachedProcess;

/**
 * Přeúčtování pravidla na pozadí z akce Přeúčtovat doklady (#197 U24):
 * odpojený `shpd-ds accounting-reaccount --rule=<id>` v adresáři zdroje
 * dat — stejná cesta jako z konzole. Vzor `AddonChangeSpawner`: selhání
 * spawnu je provozní stav (false), akce ho zapíše na pravidlo.
 *
 * Výpis procesu jde do `accounting-reaccount.log` vedle logu aplikace;
 * výsledek si na pravidlo zapisuje proces sám.
 */
class ReaccountSpawner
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

    public function spawn(int $ruleId): bool
    {
        $argv = [
            ...($this->command ?? BinPaths::shpdDsCommand()),
            'accounting-reaccount',
            '--rule=' . $ruleId,
            '--no-ansi',
        ];

        $ok = DetachedProcess::spawn($argv, $this->dsPath, $this->logFile ?? self::defaultLogFile());
        if (!$ok) {
            ErrorLogger::warn('accounting reaccount process could not be started', ['rule' => $ruleId]);
        }
        return $ok;
    }

    public static function defaultLogFile(): ?string
    {
        try {
            $serverConfig = new ServerConfig();
            $serverConfig->load();
            $dir = dirname($serverConfig->getLogFile());
            return is_dir($dir) && is_writable($dir) ? $dir . '/accounting-reaccount.log' : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
