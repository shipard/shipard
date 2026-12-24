<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ProvisioningLanguage;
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
     * @param string $dataSourceLanguage jazyk výchozích dat zdroje dat — v něm
     *        `ds-upgrade` volá provisionery, jejichž řádky nesou název
     *        z konfigurace (druhy míst, daňové skupiny)
     * @param string|null $country země zdroje dat — plnič, jehož výchozí data
     *        dává konfigurace země (daňové skupiny); `null` = kontext bez země (testy)
     */
    public function __construct(
        public DataSourceConnection $db,
        public ?array $activeModules = null,
        public ?string $dataSourceDir = null,
        public string $dataSourceLanguage = self::CONFIG_LANGUAGE,
        public ?string $country = null,
    ) {
    }

    /**
     * Jazyk výchozích dat dává totéž pravidlo jako `ds-upgrade`
     * ({@see ProvisioningLanguage}, #223 U35) — plnič tak založí řádek se
     * stejným názvem jako `ds-upgrade` mimo režim převodu.
     */
    public static function forDataSource(DataSourceConnection $db, DataSourceConfig $dsConfig): self
    {
        $dir = $dsConfig->getDataSourceDir();
        return new self(
            $db,
            ConversionPlan::activeModules($dir),
            $dir,
            ProvisioningLanguage::forDataSource($dsConfig, $dir),
            $dsConfig->getCountry(),
        );
    }

    /**
     * Zkompilovaná konfigurace zdroje dat — soubor se čte jednou za proces
     * a znovu až po další kompilaci (`ds-upgrade` uvnitř přestavby).
     * Plniče se ptají při každém čtení stavu plánu.
     *
     * @param string|null $language jazyk konfigurace; `null` = {@see CONFIG_LANGUAGE}.
     *        Plnič, jehož provisioner volá `ds-upgrade` v jazyce zdroje dat,
     *        si řekne o {@see $dataSourceLanguage}
     * @return ConfigRuntime|null `null` = kontext bez adresáře, nebo konfigurace ještě není zkompilovaná
     */
    public function configuration(?string $language = null): ?ConfigRuntime
    {
        if ($this->dataSourceDir === null) {
            return null;
        }
        $language ??= self::CONFIG_LANGUAGE;
        /** @var array<string, array{0: int, 1: ConfigRuntime}> $known adresář a jazyk → [čas souboru, konfigurace] */
        static $known = [];
        $file = $this->dataSourceDir . '/config/configuration/compiled.' . $language . '.json';
        clearstatcache(true, $file);
        $modified = @filemtime($file);
        if ($modified === false) {
            return null;
        }
        $key = $this->dataSourceDir . '|' . $language;
        if (($known[$key][0] ?? null) !== $modified) {
            $known[$key] = [$modified, ConfigRuntime::load($this->dataSourceDir, $language)];
        }
        return $known[$key][1];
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
