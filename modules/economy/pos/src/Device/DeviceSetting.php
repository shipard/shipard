<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Device;

/**
 * Co má zařízení nastavené pro kasu (#222 U22, U23): kasa a pokladna.
 * `0` = nevyplněno; pokladna, která už neexistuje nebo je v koši, se čte
 * jako nevyplněná.
 */
final readonly class DeviceSetting
{
    public function __construct(
        public int $register = 0,
        public int $cashDesk = 0,
        public string $cashDeskName = '',
    ) {}
}
