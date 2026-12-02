<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Návrh hodnoty parametru zdroje dat od konektoru (#185 D73, task U4).
 */
final readonly class SettingProposal
{
    /**
     * @param string $key klíč vrstvy C (`economy.homeCurrency`)
     * @param string|int|float|bool $value hodnota ve tvaru, jaký přijímá Nastavení
     * @param string $reason text pro člověka, odkud hodnota je
     *        („appOptions.core.json: firstFiscalYearMonth = 1“)
     */
    public function __construct(
        public string $key,
        public string|int|float|bool $value,
        public string $reason,
    ) {
    }
}
