<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;

/**
 * Co plnič výchozích dat o zdroji dat ví (#185 D84): spojení a aktivní
 * moduly. Oblast plánu, které chybí modul, se nezobrazí a její plnič se
 * nevolá — seznam modulů je tu pro plnič, který doplňuje data i dalšího
 * modulu (systémové účty: clearingové účty jen se saldokonty).
 */
final readonly class StandardContext
{
    /** @param list<string>|null $activeModules aktivní moduly zdroje dat; `null` = nelze určit */
    public function __construct(
        public DataSourceConnection $db,
        public ?array $activeModules = null,
    ) {
    }

    public static function forDataSource(DataSourceConnection $db, DataSourceConfig $dsConfig): self
    {
        return new self($db, ConversionPlan::activeModules($dsConfig->getDataSourceDir()));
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
