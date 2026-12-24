<?php

declare(strict_types=1);

namespace Shipard\Core\MiniApp;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Feed\FeedTexts;

/**
 * Kontext jednoho volání operace miniaplikace (#184 U4): připojení,
 * konfigurace v jazyce požadavku, přihlášený uživatel a okamžik volání.
 *
 * Čas jde parametrem (`docs/time-zone.md`): `$now` je okamžik v zóně
 * zdroje dat — operace závislá na „teď“ ho čte odtud, ne z globálních hodin.
 *
 * Operace, která **zakládá doklad** (cestou výměnného formátu), k tomu
 * potřebuje registr dokumentů, definice tabulek a dispečera událostí — bez
 * dispečera by se doklad nezaúčtoval. Jsou nepovinné jako u akce záznamu
 * (`RecordActionContext`); operace, která je potřebuje a nedostala, má
 * skončit chybou, ne zapsat doklad bez nich.
 */
final readonly class MiniAppContext
{
    public function __construct(
        public string $miniAppId,
        public DataSourceConnection $db,
        public \DateTimeImmutable $now,
        public ?ConfigRuntime $config = null,
        public ?DataSourceConfig $dsConfig = null,
        public string $language = 'en',
        public ?int $userId = null,
        public bool $isAdmin = false,
        /** Délka surového těla požadavku v bajtech (operace `POST`) — pro limit velikosti vstupu. */
        public int $bodyLength = 0,
        public ?DocumentRegistry $documents = null,
        /** @var array<string, TableDefinition> definice tabulek zdroje dat podle názvu */
        public array $tables = [],
        public ?DocumentEventDispatcher $dispatcher = null,
    ) {
    }

    /**
     * Texty z katalogu modulu — stejný mechanismus jako texty stránek
     * modulů (ICU vzory, anglický fallback v PHP).
     */
    public function texts(string $cfgItemId): FeedTexts
    {
        return new FeedTexts($this->config, $cfgItemId, $this->language);
    }
}
