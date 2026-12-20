<?php

declare(strict_types=1);

namespace Shipard\Core\MiniApp;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Feed\FeedTexts;

/**
 * Kontext jednoho volání operace miniaplikace (#184 U4): připojení,
 * konfigurace v jazyce požadavku, přihlášený uživatel a okamžik volání.
 *
 * Čas jde parametrem (`docs/time-zone.md`): `$now` je okamžik v zóně
 * zdroje dat — operace závislá na „teď“ ho čte odtud, ne z globálních hodin.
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
