<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

use Shipard\Api\DocumentLoader;
use Shipard\Api\JournalContributorLoader;
use Shipard\Api\JournalEventHandlerLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentLockReason;
use Shipard\Core\Document\DocumentLockRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Economy\Accounting\AccountingEngine;

/**
 * Společné jádro přeúčtování dokladu (#197 U23): zámky dokladu
 * (`documentLockProviders`) a `AccountingEngine` s contributory a událostmi
 * deníku — na jednom místě pro `doc-reaccount` i `accounting-reaccount`.
 * Obojí se skládá líně a jednou na instanci, hromadný běh tak registr
 * a engine nesestavuje pro každý doklad znovu.
 */
class Reaccounting
{
    private ?DocumentLockRegistry $locks = null;
    private bool $locksLoaded = false;
    private ?AccountingEngine $engine = null;

    public function __construct(
        private readonly DataSourceConfig $dsConfig,
        private readonly DataSourceConnection $db,
        private readonly ?ConfigRuntime $config,
        private readonly ModulePathResolver $resolver,
    ) {
    }

    /**
     * Důvody zámku dokladu; prázdné = doklad jde přeúčtovat.
     *
     * @param array<string, mixed> $head řádek `docs_core_heads`
     * @return list<DocumentLockReason>
     */
    public function lockReasons(array $head): array
    {
        if (!$this->locksLoaded) {
            $this->locksLoaded = true;
            $documents = DocumentLoader::load($this->dsConfig, $this->resolver);
            if ($documents->hasLockProviders('docs_core_heads')) {
                $this->locks = DocumentLockRegistry::forDocuments(
                    $documents,
                    $this->db->getDibiConnection(),
                    $this->config,
                    $this->dsConfig,
                );
            }
        }
        return $this->locks?->reasons('docs_core_heads', $head, $head) ?? [];
    }

    /**
     * Přegeneruje deník dokladu.
     *
     * @return array{state: int, messages: list<array<string, mixed>>}
     */
    public function account(int $docId): array
    {
        if ($this->engine === null) {
            $dibi = $this->db->getDibiConnection();
            $contributors = JournalContributorLoader::load($this->dsConfig, $this->resolver, $dibi, $this->config);
            $journalEvents = JournalEventHandlerLoader::load($this->dsConfig, $this->resolver, $dibi, $this->config, $contributors);
            $this->engine = new AccountingEngine($dibi, $this->config, $journalEvents, $contributors);
        }
        return $this->engine->accountDocument($docId);
    }
}
