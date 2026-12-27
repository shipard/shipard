<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Settings\CompanySettings;
use Shipard\Core\Settings\SettingsStore;

/**
 * Reset zdroje dat: plán (co zůstane, co se smaže) a jeho provedení. Sdílí
 * ho `shpd-ds ds-reset` a úloha „Přestavět z rozhodnutí“ převodu dat (#185 D72, #196 D146) —
 * pravidla jsou tu jednou, výpis a potvrzení jsou věc volajícího.
 *
 * Zachovají se tabulky, které aktivní moduly deklarují v `keepOnReset`
 * (uživatelé, API klíče, nastavení, AI připojení…), a tabulky navíc od
 * volajícího. Nastavení, které drží id řádku mazané tabulky
 * (`clearSettingsOnReset`, #131 D42), se smaže s ní — tabulka nastavení
 * reset přežije, ale řádek, na který klíč ukazoval, ne.
 *
 * **Nastavení firmy** ({@see CompanySettings} — název, osnova, začátek roku,
 * agenda DPH…) reset nechává. Smaže je jen na výslovnou volbu plánu
 * (#56 D13, U18): zdroj dat, který po ukázkové sadě začíná ostrý provoz
 * prázdný, by jinak nesl název a rozhodnutí fiktivní firmy a průvodce
 * nastavením by se už nezeptal. `ds-reset` ani přestavba převodu tu volbu
 * nepoužívají.
 *
 * Schéma tu nevzniká: po {@see execute()} musí volající spustit `ds-upgrade`.
 * Shipard nemá cizí klíče, tabulky jdou smazat jedním `DROP TABLE`.
 */
final class DataSourceReset
{
    /** Tabulka příloh — s ní mizí i soubory v `att/` a `cache/thumbnails/`. */
    private const string ATTACHMENTS_TABLE = 'core_attachments_files';

    /**
     * @param list<ModuleDefinition> $modules aktivní (resolvované) moduly zdroje dat
     * @param list<string> $moduleErrors chyby resolvování modulů — volající je má ukázat
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly array $modules,
        private readonly string $dsDir,
        public readonly array $moduleErrors = [],
    ) {
    }

    /**
     * Reset zdroje dat s moduly resolvovanými z jeho `main.json`.
     *
     * @param ModulePathResolver|null $resolver kořeny modulů; `null` = podle `server.json`
     * @param string|null $dsDir adresář zdroje dat; `null` = podle konfigurace
     */
    public static function forDataSource(
        DataSourceConfig $config,
        DataSourceConnection $db,
        ?ModulePathResolver $resolver = null,
        ?ServerConfig $serverConfig = null,
        ?string $dsDir = null,
    ): self {
        if ($resolver === null) {
            if ($serverConfig === null) {
                $serverConfig = new ServerConfig();
                $serverConfig->load();
            }
            $resolver = ModulePathResolver::fromServerConfig($serverConfig, dirname(__DIR__, 3) . '/modules');
        }
        $errors = [];
        $modules = ModuleResolver::resolve(ModuleLoader::loadAllModules($resolver), $config->getModules(), $errors);

        return new self($db, array_values($modules), $dsDir ?? $config->getDataSourceDir(), array_values($errors));
    }

    /**
     * Plán nad živou databází — nic nemění.
     *
     * @param list<string> $extraKeep tabulky, které má reset zachovat navíc (`ds-reset --keep`)
     * @param bool $companySettings smazat i nastavení firmy ({@see CompanySettings})
     */
    public function plan(array $extraKeep = [], bool $companySettings = false): ResetPlan
    {
        $keepSet = [];
        foreach ($this->modules as $module) {
            foreach ($module->keepOnReset as $table) {
                $keepSet[$table] = true;
            }
        }
        foreach ($extraKeep as $table) {
            $keepSet[(string) $table] = true;
        }

        $existing = $this->db->getAllTableNames();
        sort($existing);
        $drop = array_values(array_filter($existing, static fn (string $t): bool => !isset($keepSet[$t])));
        $keep = array_values(array_filter($existing, static fn (string $t): bool => isset($keepSet[$t])));

        // Nastavení s id řádku mazané tabulky — jen když tabulka nastavení
        // existuje a přežije; klíč, jehož tabulka zůstává, zůstává taky.
        $dropSet = array_fill_keys($drop, true);
        $clear = [];
        $settingsSurvive = in_array(SettingsStore::TABLE, $existing, true) && !isset($dropSet[SettingsStore::TABLE]);
        if ($settingsSurvive) {
            foreach ($this->modules as $module) {
                foreach ($module->clearSettingsOnReset as $item) {
                    if (isset($dropSet[$item['table']]) && !isset($clear[$item['key']])) {
                        $clear[$item['key']] = $item['table'];
                    }
                }
            }
            ksort($clear);
        }

        // Nastavení firmy — jen na výslovnou volbu a jen když tabulka nastavení
        // přežije (jinak mizí celá).
        $company = $companySettings && $settingsSurvive ? CompanySettings::existingKeys($this->db) : [];

        return new ResetPlan($keep, $drop, $clear, in_array(self::ATTACHMENTS_TABLE, $drop, true), $company);
    }

    /**
     * Přibližný počet řádků, které reset smaže — ze statistik databáze, jen
     * pro člověka (dialog akce). `null`, když se databáze nejde zeptat.
     */
    public function estimateRows(ResetPlan $plan): ?int
    {
        if ($plan->drop === []) {
            return 0;
        }
        try {
            $rows = $this->db->fetchAll(
                'SELECT TABLE_NAME AS table_name, TABLE_ROWS AS table_rows FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()',
            );
        } catch (\Throwable) {
            return null;
        }
        $dropSet = array_fill_keys($plan->drop, true);
        $total = 0;
        foreach ($rows as $row) {
            if (isset($dropSet[(string) ($row['table_name'] ?? '')])) {
                $total += (int) ($row['table_rows'] ?? 0);
            }
        }
        return $total;
    }

    /**
     * Provede plán: smaže tabulky, pak nastavení, jejichž řádky zmizely
     * (před `ds-upgrade`, jehož provisionery prázdný klíč naplní znovu),
     * nastavení firmy, pokud je plán nese, a soubory příloh.
     */
    public function execute(ResetPlan $plan): void
    {
        if ($plan->drop !== []) {
            $quoted = array_map(static fn (string $t): string => '`' . $t . '`', $plan->drop);
            $this->db->executeSQL('DROP TABLE IF EXISTS ' . implode(', ', $quoted));
        }

        $settingKeys = array_values(array_unique([...array_keys($plan->clearSettings), ...$plan->companySettings]));
        if ($settingKeys !== []) {
            $settings = new SettingsStore($this->db);
            foreach ($settingKeys as $key) {
                $settings->delete($key);
            }
        }

        if ($plan->cleansAttachments) {
            $this->cleanDir($this->dsDir . '/att');
            $this->cleanDir($this->dsDir . '/cache/thumbnails');
        }
    }

    /** Smaže obsah adresáře, adresář sám nechá. */
    private function cleanDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->cleanDir($path);
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
    }
}
