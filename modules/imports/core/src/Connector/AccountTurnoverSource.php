<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Volitelné rozhraní konektoru (#185 D43, task U1): zdroj umí dodat obraty
 * účtů, a podporuje tak převodní můstek účtů — report
 * `imports.core.accountBridge`. Konektor ho implementuje vedle
 * {@see ImportConnector}; bez něj report u zdroje vypíše, že konektor můstek
 * nepodporuje.
 *
 * Stejně jako zbytek konektoru surovou vrstvu jen čte a nic nezapisuje.
 */
interface AccountTurnoverSource
{
    /**
     * Id mapy konektoru ({@see MapDefinition::$id}), jejíž klíče jsou účty
     * obratů. Nesmí záviset na snímku.
     */
    public function accountsMapId(): string;

    /**
     * Obraty účtů zdroje v intervalu dat včetně obou krajů — nejvýš jeden
     * záznam na účet, účty bez pohybu v intervalu se nevrací. Sčítá databáze
     * (jeden agregační dotaz na interval), ne PHP.
     *
     * @param string $dateFrom první den `YYYY-MM-DD`
     * @param string $dateTo poslední den `YYYY-MM-DD`
     * @return iterable<AccountTurnover>
     */
    public function accountTurnovers(RawSnapshotReader $raw, string $dateFrom, string $dateTo): iterable;
}
