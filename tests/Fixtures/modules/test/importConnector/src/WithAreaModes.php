<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\AreaModeSource;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem` s předepsanými návrhy způsobu oblastí — pro testy
 * návrhů, které konektor testu sám nedá (porušení pravidel).
 */
final class WithAreaModes implements ImportConnector, AreaModeSource
{
    private readonly TestSystemConnector $inner;

    /** @param array<int, mixed> $proposals co `areaModeProposals()` vrátí */
    public function __construct(private readonly array $proposals)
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
        return $this->inner->sourceValues($mapId, $raw, $period);
    }

    public function areaModeProposals(RawSnapshotReader $raw, ImportPeriod $period): array
    {
        return $this->proposals;
    }
}
