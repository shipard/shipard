<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Výsledek čtení plánu převodu oblasti `settings`
 * ({@see SettingsDiffReader}): plán, nebo důvod, proč ho spočítat nejde.
 */
final readonly class SettingsRead
{
    /** Konektor zdroje parametry nenavrhuje (nemá `SettingsSource`), nebo zdroj konektor nemá. */
    public const NO_SOURCE = 'noSettingsSource';
    /** Podklad nejde přečíst: zdroj nemá aktivní snímek, konfigurační soubor není platný JSON. */
    public const UNAVAILABLE = 'settingsUnavailable';

    /**
     * @param string|null $problem kód důvodu (`NO_SOURCE`, `UNAVAILABLE`); `null` = plán je k dispozici
     * @param string|null $detail anglická věta k důvodu `UNAVAILABLE` — který soubor nebo snímek
     */
    private function __construct(
        public ?SettingsDiff $diff,
        public ?string $problem = null,
        public ?string $detail = null,
    ) {
    }

    public static function of(SettingsDiff $diff): self
    {
        return new self($diff);
    }

    public static function failed(string $problem, ?string $detail = null): self
    {
        return new self(null, $problem, $detail);
    }
}
