<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\RecordDefinition;
use Shipard\Module\Imports\Core\Connector\RecordFilter;
use Shipard\Module\Imports\Core\Connector\RecordGroup;
use Shipard\Module\Imports\Core\Connector\RecordKey;
use Shipard\Module\Imports\Core\Connector\RecordSource;
use Shipard\Module\Imports\Core\Connector\SourceRecord;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem`, který navíc dodává záznamy pro oblast kroku
 * z modulu (`testRecords`, formát `shpd.test.record.v1`, #185 D126) — tři
 * záznamy ve skupině `TR`, třetí formát odmítne. Zdroj dat bez modulu
 * oblast v plánu nemá a definice se přeskočí (D125).
 */
final class WithModuleRecords implements ImportConnector, RecordSource
{
    public const AREA = 'testRecords';
    public const FORMAT = 'shpd.test.record.v1';

    private readonly TestSystemConnector $inner;

    public function __construct(private readonly string $prefix)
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

    public function recordDefinitions(): array
    {
        return [...$this->inner->recordDefinitions(), new RecordDefinition(self::AREA, self::FORMAT)];
    }

    public function recordGroups(string $area, RawSnapshotReader $raw, ImportPeriod $period): array
    {
        return $area === self::AREA
            ? [new RecordGroup('TR', 'Test records', 3, ['cs' => 'Testovací záznamy'])]
            : $this->inner->recordGroups($area, $raw, $period);
    }

    public function recordKeys(string $area, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        if ($area !== self::AREA) {
            return $this->inner->recordKeys($area, $raw, $period);
        }
        return array_map(fn (int $n): RecordKey => new RecordKey($this->prefix . 'M' . $n, 'TR'), [1, 2, 3]);
    }

    public function records(string $area, RawSnapshotReader $raw, ImportPeriod $period, RecordFilter $filter): iterable
    {
        if ($area !== self::AREA) {
            return $this->inner->records($area, $raw, $period, $filter);
        }
        return [
            new SourceRecord($this->prefix . 'M1', 'TR', 'First', '2026-01-10', ['name' => 'First']),
            new SourceRecord($this->prefix . 'M2', 'TR', 'Second', '2026-01-11', ['name' => 'Second']),
            new SourceRecord($this->prefix . 'M3', 'TR', 'Refused', '2026-01-12', ['name' => '!']),
        ];
    }
}
