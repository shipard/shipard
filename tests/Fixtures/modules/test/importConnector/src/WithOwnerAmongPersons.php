<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem` s chybou: mapa osob nese i vlastní firmu — stejný
 * klíč jako mapa vlastní firmy nad toutéž tabulkou (#185 D93). Obnova map
 * ho má odmítnout dřív, než cokoli zapíše.
 */
final class WithOwnerAmongPersons implements ImportConnector
{
    private readonly TestSystemConnector $inner;

    public function __construct()
    {
        $this->inner = new TestSystemConnector();
    }

    public function fiscalYears(RawSnapshotReader $raw): array
    {
        return $this->inner->fiscalYears($raw);
    }

    public function maps(): array
    {
        return $this->inner->maps();
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        yield from $this->inner->sourceValues($mapId, $raw, $period);
        if ($mapId === TestSystemConnector::MAP_PERSONS) {
            yield from $this->inner->sourceValues(TestSystemConnector::MAP_OWN_PERSON, $raw, $period);
        }
    }
}
