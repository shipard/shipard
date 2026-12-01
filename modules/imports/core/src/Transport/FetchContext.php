<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Co přenos dostává ke každému kroku (#185 D50, task U1): který zdroj
 * převodu se stahuje, nastavení jeho párování z `main.json`, parametry
 * z nabídky konektoru a zdroj dat s cestami surové vrstvy.
 */
final readonly class FetchContext
{
    /**
     * @param array<string, string> $settings nastavení párování (bez druhu přenosu)
     * @param array<string, mixed> $params parametry z nabídky konektoru
     * @param bool $expectsAttachments aktivní snímek zdroje má neprázdný
     *        seznam příloh — přenos, který je neumí dodat, to hlásí už
     *        v kontrole
     */
    public function __construct(
        public SourceCode $source,
        public array $settings,
        public array $params,
        public DataSourceConfig $dsConfig,
        public RawPaths $paths,
        public bool $expectsAttachments = false,
    ) {
    }
}
