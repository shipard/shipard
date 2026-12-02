<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Areas\AreaMode;

/**
 * Návrh způsobu plnění volitelné oblasti od konektoru (#185 D82).
 */
final readonly class AreaModeProposal
{
    /** Nejdelší důvod, který evidence oblastí unese. */
    public const int REASON_MAX_LENGTH = 250;

    /**
     * @param string $area id oblasti plánu převodu (`costCenters`)
     * @param AreaMode $mode `Source`, nebo `Skip` — nic jiného zdroj navrhnout neumí
     * @param string $reason text pro člověka, o co se návrh opírá
     *        („V převáděném období nemá středisko žádný doklad.“)
     */
    public function __construct(
        public string $area,
        public AreaMode $mode,
        public string $reason,
    ) {
    }
}
