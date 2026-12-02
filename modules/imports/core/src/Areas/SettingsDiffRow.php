<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Jeden parametr v plánu převodu oblasti `settings` ({@see SettingsDiff}).
 */
final readonly class SettingsDiffRow
{
    /**
     * @param string $key klíč vrstvy C
     * @param bool $proposed zdroj pro parametr něco navrhuje
     * @param string|int|float|bool|null $proposal hodnota od konektoru, jak ji dal
     * @param string|int|bool|null $value návrh po validaci Nastavení — tvar
     *        k uložení; `null` bez návrhu nebo u neplatného návrhu
     * @param mixed $current hodnota ve zdroji dat; `null` = nerozhodnuto
     * @param string|null $reason důvod konektoru, odkud hodnota je
     * @param string|null $finding kód nálezu (`AreaDiffItem::REASON_SETTING_*`)
     * @param string|null $note hláška validace u neplatného návrhu
     */
    public function __construct(
        public string $key,
        public AreaDiffGroup $group,
        public bool $proposed = false,
        public string|int|float|bool|null $proposal = null,
        public string|int|bool|null $value = null,
        public mixed $current = null,
        public ?string $reason = null,
        public ?string $finding = null,
        public ?string $note = null,
    ) {
    }

    public function isDecided(): bool
    {
        return $this->current !== null;
    }
}
