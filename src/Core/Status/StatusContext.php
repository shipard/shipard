<?php

declare(strict_types=1);

namespace Shipard\Core\Status;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Feed\FeedTexts;

/**
 * Kontext jednoho sběru položek stavového řádku (#128 D6) — co poskytovatel
 * dostane k dispozici.
 *
 * `dsState` je efektivní stav zdroje dat (`DataSourceState::getEffectiveState()`),
 * `cronEnabled` přepínač periodických úloh; obojí předává dispatcher stejně
 * jako veřejnému `/_app/info`. `userId` a `isAdmin` jsou přihlášený uživatel —
 * poskytovatel podle nich smí položku ukázat jen správci.
 */
final readonly class StatusContext
{
    /**
     * @param array<string, mixed> $tables registry TableDefinition podle
     *        názvu tabulky — jediný zdroj pravdy o tom, které tabulky na
     *        zdroji dat existují
     */
    public function __construct(
        public DataSourceConnection $db,
        public ?ConfigRuntime $config,
        public DataSourceConfig $dsConfig,
        public ?ServerConfig $serverConfig,
        public string $language,
        public string $dsState = DataSourceState::ACTIVE,
        public bool $cronEnabled = true,
        public ?int $userId = null,
        public bool $isAdmin = false,
        public array $tables = [],
    ) {}

    public function hasTable(string $table): bool
    {
        return isset($this->tables[$table]);
    }

    /**
     * Texty položek z katalogu modulu (cfgItem `<modul>.statusTexts`) —
     * stejný mechanismus jako texty karet feedu a Přehledu firmy (ICU
     * vzory, fallback anglicky v PHP, degradace bez compiled configu).
     * Položka nese text už v jazyce uživatele (#128 U1).
     */
    public function texts(string $cfgItemId): FeedTexts
    {
        return new FeedTexts($this->config, $cfgItemId, $this->language);
    }
}
