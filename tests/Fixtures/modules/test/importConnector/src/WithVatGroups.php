<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem`, jehož položky nesou **daňovou skupinu** (#223 U34):
 * zdroj má jen sazbu na položce a konektor ji překládá na základní skupinu
 * Shipardu odkazem na systémový kód — mapu skupin zdroj nemá.
 *
 * Položka `<prefix>I1` jde do skupiny testu `<prefix>G` (doplní ji plnič
 * oblasti Daňové skupiny), `<prefix>I2` do základní skupiny `reduced`,
 * ostatní skupinu nenesou.
 */
final class WithVatGroups implements ImportConnector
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
        foreach ($this->inner->sourceValues($mapId, $raw, $period) as $value) {
            $group = $mapId === TestSystemConnector::MAP_ITEMS && $value->createValues !== null
                ? self::groupOf($value->key)
                : null;
            if ($group === null) {
                yield $value;
                continue;
            }
            yield new SourceValue(
                key: $value->key,
                label: $value->label,
                stats: $value->stats,
                sameCodeCandidate: $value->sameCodeCandidate,
                createValues: $value->createValues + ['vat_group' => ['ref' => '@system_code:' . $group]],
            );
        }
    }

    /** Systémový kód skupiny položky podle přípony jejího klíče, `null` = bez skupiny. */
    private static function groupOf(string $key): ?string
    {
        return match (true) {
            str_ends_with($key, 'I1') => substr($key, 0, -2) . 'G',
            str_ends_with($key, 'I2') => 'reduced',
            default => null,
        };
    }
}
