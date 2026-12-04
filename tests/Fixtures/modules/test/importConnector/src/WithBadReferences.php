<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem` s chybou v odkazech hodnot (#185 D102, D104):
 * bankovní účty odkazují účtem v účetnictví
 *
 * - `outside` — přes mapu středisek, kterou oblast bankovních účtů v plánu
 *   mezi `references` nemá (a která míří na jinou tabulku),
 * - `shape` — objektem, který odkaz není.
 *
 * Obnova map má obojí odmítnout a položky mapy nezměnit.
 */
final class WithBadReferences implements ImportConnector
{
    public const OUTSIDE = 'outside';
    public const SHAPE = 'shape';

    private readonly TestSystemConnector $inner;

    public function __construct(private readonly string $fault = self::OUTSIDE)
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
        foreach ($this->inner->sourceValues($mapId, $raw, $period) as $value) {
            if ($mapId !== TestSystemConnector::MAP_BANK_ACCOUNTS || $value->createValues === null) {
                yield $value;
                continue;
            }
            $reference = $this->fault === self::SHAPE
                ? ['map' => TestSystemConnector::MAP_ACCOUNTS]
                : ['map' => TestSystemConnector::MAP_COST_CENTERS, 'key' => $value->key];
            yield new SourceValue(
                key: $value->key,
                label: $value->label,
                stats: $value->stats,
                sameCodeCandidate: $value->sameCodeCandidate,
                createValues: ['accounting_account' => $reference] + $value->createValues,
            );
        }
    }
}
