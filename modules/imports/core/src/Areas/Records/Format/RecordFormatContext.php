<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records\Format;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;

/**
 * Z čeho se staví formát záznamů ({@see \Shipard\Module\Imports\Core\Areas\Records\RecordFormats::create()})
 * — zapojení zdroje dat, které potřebuje aplikátor formátu.
 */
final readonly class RecordFormatContext
{
    /**
     * @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat
     * @param DocumentEventDispatcher|null $dispatcher události dokumentů —
     *        s ním se doklad uložený V pořádku zaúčtuje
     */
    public function __construct(
        public DataSourceConnection $db,
        public ConfigRuntime $config,
        public DataSourceConfig $dsConfig,
        public DocumentRegistry $documents,
        public array $tables,
        public ?DocumentEventDispatcher $dispatcher = null,
    ) {
    }
}
