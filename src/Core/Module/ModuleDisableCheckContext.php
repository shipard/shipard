<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;

/**
 * Co dostane kontrola před vypnutím modulu ({@see ModuleDisableCheck},
 * #178 D10): spojení zdroje dat, jeho konfiguraci, zkompilovanou konfiguraci
 * modulů **v jazyce textů** a ten jazyk. `config` je `null`, když kompilát
 * nejde načíst — kontrola pak vrací texty anglickým fallbackem.
 */
final readonly class ModuleDisableCheckContext
{
    public function __construct(
        public DataSourceConnection $db,
        public DataSourceConfig $dsConfig,
        public ?ConfigRuntime $config,
        public string $language,
    ) {
    }
}
