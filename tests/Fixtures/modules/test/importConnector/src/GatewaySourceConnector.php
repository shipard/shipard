<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Connector\TransportOffering;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Fixture: konektor druhu `testSystem` nad **syntetickou zdrojovou databází
 * brány** (`tests/Fixtures/raw/source.sql`) — pro testy automatického
 * přenosu, které po načtení snímku obnovují mapy (#185 D62).
 * {@see TestSystemConnector} čte jinou databázi (`converter.sql`) a nad
 * snímkem z brány by jeho mapy selhaly.
 *
 * Jedna mapa `bankAccounts` nad tabulkou `bank_accounts`; nabídka přenosů
 * je stejná jako u {@see TestSystemConnector}. `$failMaps` nechá čtení
 * hodnot selhat — test, že chyba obnovy map načtení neshodí.
 */
final class GatewaySourceConnector implements ImportConnector, TransportOffering
{
    public const MAP_BANK_ACCOUNTS = 'bankAccounts';

    public function __construct(private readonly bool $failMaps = false)
    {
    }

    public function transports(): array
    {
        return (new TestSystemConnector())->transports();
    }

    public function fiscalYears(RawSnapshotReader $raw): array
    {
        return [];
    }

    public function maps(): array
    {
        return [
            new MapDefinition(
                id: self::MAP_BANK_ACCOUNTS,
                name: 'Bank accounts',
                targetTable: 'economy_codebooks_bank_accounts',
                names: ['cs' => 'Bankovní účty', 'en' => 'Bank accounts'],
                order: 10,
                defaultPolicy: MapPolicy::Block,
            ),
        ];
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        if ($this->failMaps) {
            throw new \RuntimeException('The test connector cannot read the values of the map.');
        }
        foreach ($raw->connection()->query('SELECT [id], [name] FROM [bank_accounts] ORDER BY [id]')->fetchAll() as $row) {
            yield new SourceValue(
                key: (string) $row['id'],
                label: (string) $row['name'],
                stats: new SourceStats(),
            );
        }
    }
}
