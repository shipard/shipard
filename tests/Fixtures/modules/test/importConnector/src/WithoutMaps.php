<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem` bez vyjmenovaných map — pro testy oblasti, kterou
 * konektor neumí (oblast plánu bez mapy jde jen ručně).
 */
final class WithoutMaps implements ImportConnector
{
    /** @var list<string> */
    private readonly array $hidden;
    private readonly TestSystemConnector $inner;

    public function __construct(string ...$hidden)
    {
        $this->hidden = array_values($hidden);
        $this->inner = new TestSystemConnector();
    }

    public function fiscalYears(RawSnapshotReader $raw): array
    {
        return $this->inner->fiscalYears($raw);
    }

    public function maps(): array
    {
        return array_values(array_filter(
            $this->inner->maps(),
            fn (MapDefinition $map): bool => !in_array($map->id, $this->hidden, true),
        ));
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        if (in_array($mapId, $this->hidden, true)) {
            throw new \InvalidArgumentException("Unknown map '{$mapId}'");
        }
        return $this->inner->sourceValues($mapId, $raw, $period);
    }
}
