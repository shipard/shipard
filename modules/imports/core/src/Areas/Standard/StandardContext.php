<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;

/**
 * Co plnič výchozích dat o zdroji dat ví (#185 D84): spojení, aktivní
 * moduly a zkompilovaná konfigurace. Oblast plánu, které chybí modul, se
 * nezobrazí a její plnič se nevolá — seznam modulů je tu pro plnič, který
 * doplňuje data i dalšího modulu (systémové účty: clearingové účty jen se
 * saldokonty). Konfiguraci čte plnič, jehož provisioner stojí na cfgItem
 * (číselné řady: typy dokladů, D110).
 */
final readonly class StandardContext
{
    /**
     * Jazyk konfigurace pro plniče — týž, ve kterém provisionery volá
     * `ds-upgrade`: výchozí řada typu má stejný název z obou cest.
     */
    public const CONFIG_LANGUAGE = 'cs';

    /**
     * @param list<string>|null $activeModules aktivní moduly zdroje dat; `null` = nelze určit
     * @param string|null $dataSourceDir adresář zdroje dat; `null` = kontext bez konfigurace (testy)
     */
    public function __construct(
        public DataSourceConnection $db,
        public ?array $activeModules = null,
        public ?string $dataSourceDir = null,
    ) {
    }

    public static function forDataSource(DataSourceConnection $db, DataSourceConfig $dsConfig): self
    {
        $dir = $dsConfig->getDataSourceDir();
        return new self($db, ConversionPlan::activeModules($dir), $dir);
    }

    /**
     * Zkompilovaná konfigurace zdroje dat — soubor se čte jednou za proces
     * a znovu až po další kompilaci (`ds-upgrade` uvnitř Začít znovu).
     * Plniče se ptají při každém čtení stavu plánu.
     *
     * @return ConfigRuntime|null `null` = kontext bez adresáře, nebo konfigurace ještě není zkompilovaná
     */
    public function configuration(): ?ConfigRuntime
    {
        if ($this->dataSourceDir === null) {
            return null;
        }
        /** @var array<string, array{0: int, 1: ConfigRuntime}> $known adresář → [čas souboru, konfigurace] */
        static $known = [];
        $file = $this->dataSourceDir . '/config/configuration/compiled.' . self::CONFIG_LANGUAGE . '.json';
        clearstatcache(true, $file);
        $modified = @filemtime($file);
        if ($modified === false) {
            return null;
        }
        if (($known[$this->dataSourceDir][0] ?? null) !== $modified) {
            $known[$this->dataSourceDir] = [$modified, ConfigRuntime::load($this->dataSourceDir, self::CONFIG_LANGUAGE)];
        }
        return $known[$this->dataSourceDir][1];
    }

    /** Modul je aktivní; nejde-li to určit, bere se jako aktivní — stejně jako plán zůstává celý. */
    public function hasModule(string $moduleId): bool
    {
        return $this->activeModules === null || in_array($moduleId, $this->activeModules, true);
    }

    /** Nastavení čtená vždy znovu — hodnotu mohl v téže transakci zapsat Převést. */
    public function settings(): SettingsStore
    {
        return new SettingsStore($this->db);
    }
}
