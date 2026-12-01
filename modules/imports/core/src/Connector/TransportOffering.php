<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Volitelné rozhraní konektoru (#185 D51): zdroj tohoto druhu umí snímek
 * dodat automaticky a konektor vyjmenuje přenosy, které podporuje, i s
 * parametry. Zdroj dat si při párování (`shpd-ds raw-source set`) vybírá
 * jen z této nabídky.
 *
 * Konektor ho implementuje vedle {@see ImportConnector}; bez něj jde snímek
 * načíst jen ručně (`shpd-ds raw-load`).
 */
interface TransportOffering
{
    /**
     * Přenosy, které zdroj podporuje — nejvýš jedna položka na druh
     * přenosu. Nesmí záviset na snímku ani na zdroji dat.
     *
     * @return list<TransportOffer>
     */
    public function transports(): array;
}
