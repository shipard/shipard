<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;

/**
 * Co dostane handler přechodu do ostrého provozu ({@see GoLiveHandler},
 * #56 D13, U12).
 *
 * `dsConfig` je konfigurace zdroje dat **ve starém režimu** — handler se ptá
 * jí (pojistka pošty, trasa tržeb), takže co uzavírá, uzavírá pod pravidly
 * režimu, který končí. `config` je zkompilovaná konfigurace modulů v jazyce
 * textů (`null`, když kompilát nejde načíst — texty pak anglickým
 * fallbackem). `empty` říká, že přechod data zahodí (`--empty`): fronty
 * zmizí s nimi. Čas dostává handler tady, globální hodiny nečte.
 *
 * `documents`, `tables` a `dispatcher` jsou nepovinné jako v kontextu akce
 * záznamu — potřebuje je handler, který počítá nad dokumenty (náhled běhu
 * periodické fakturace).
 */
final readonly class GoLiveContext
{
    /**
     * @param array<string, TableDefinition> $tables
     */
    public function __construct(
        public DataSourceConnection $db,
        public DataSourceConfig $dsConfig,
        public ?ConfigRuntime $config,
        public string $language,
        public bool $empty,
        public \DateTimeImmutable $now,
        public ?ServerConfig $serverConfig = null,
        public ?DocumentRegistry $documents = null,
        public array $tables = [],
        public ?DocumentEventDispatcher $dispatcher = null,
    ) {
    }

    /** Režim, ze kterého zdroj dat přechází. */
    public function from(): OperatingMode
    {
        return $this->dsConfig->operatingMode();
    }

    public function fromConversion(): bool
    {
        return $this->from() === OperatingMode::Conversion;
    }
}
