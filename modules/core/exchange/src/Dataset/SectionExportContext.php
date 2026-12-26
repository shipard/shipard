<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset;

use Dibi\Connection;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\TableDefinition;

/**
 * Prostředí exportu sekce modulu ({@see DatasetSection::exporter()}) — to,
 * co `dataset-dump` dává exportérům jádra.
 */
final readonly class SectionExportContext
{
    /**
     * @param array<string, TableDefinition> $tables definice tabulek zdroje dat
     * @param ConfigRuntime|null $config kompilovaná konfigurace; `null` = zdroj
     *        dat před `ds-upgrade`
     */
    public function __construct(
        public Connection $db,
        public array $tables,
        public ?ConfigRuntime $config,
        public DataSourceConfig $dsConfig,
        public string $dsDir,
    ) {}
}
