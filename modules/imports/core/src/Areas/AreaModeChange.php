<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Výsledek změny způsobu oblasti ({@see AreaModes::change()}).
 */
final readonly class AreaModeChange
{
    /**
     * @param list<string> $refreshedMaps mapy, kterým se změnila politika a prošly obnovou (`kód zdroje:mapa`)
     */
    public function __construct(
        public string $area,
        public AreaMode $from,
        public AreaMode $to,
        public array $refreshedMaps = [],
    ) {
    }
}
