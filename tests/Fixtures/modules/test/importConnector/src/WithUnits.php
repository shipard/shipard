<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem` s **mapou jednotek** (#185 D137): oblast Jednotky
 * nemá způsob „ze zdroje“ — zdroj do ní dodává jen jednotky navíc
 * k výchozím datům Shipardu.
 *
 * Hodnoty mapy: jednotky, které nesou položky snímku (kód = hodnota
 * `items.unit`; `<prefix>U` má stejný kód jako výchozí jednotka testu),
 * a dvě jednotky navíc — `<prefix>bal` použitá a `<prefix>old` nepoužitá.
 * Položky pak na jednotku odkazují položkou mapy, ne přirozeným klíčem.
 */
final class WithUnits implements ImportConnector
{
    public const MAP_UNITS = 'units';

    /** Názvy a veličiny jednotek podle přípony kódu za prefixem testu. */
    private const UNITS = [
        'U' => ['Kus zdroje', 'ks', 'count'],
        'os' => ['Osobohodina', 'os/h', 'time'],
    ];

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
        return [
            ...$this->inner->maps(),
            new MapDefinition(
                id: self::MAP_UNITS,
                name: 'Units',
                targetTable: 'core_units',
                names: ['cs' => 'Jednotky', 'en' => 'Units'],
                order: 55,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
        ];
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        if ($mapId === self::MAP_UNITS) {
            yield from $this->unitValues($raw);
            return;
        }
        foreach ($this->inner->sourceValues($mapId, $raw, $period) as $value) {
            if ($mapId !== TestSystemConnector::MAP_ITEMS || !isset($value->createValues['unit']['ref'])) {
                yield $value;
                continue;
            }
            // Jednotka položky mapou jednotek — klíč je kód jednotky ve zdroji.
            $unit = substr((string) $value->createValues['unit']['ref'], strlen('@system_code:'));
            yield new SourceValue(
                key: $value->key,
                label: $value->label,
                stats: $value->stats,
                sameCodeCandidate: $value->sameCodeCandidate,
                createValues: ['unit' => ['map' => self::MAP_UNITS, 'key' => $unit]] + $value->createValues,
            );
        }
    }

    /** @return iterable<SourceValue> */
    private function unitValues(RawSnapshotReader $raw): iterable
    {
        $rows = $raw->connection()->query('SELECT [unit], COUNT(*) AS [items] FROM [items] GROUP BY [unit] ORDER BY [unit]')->fetchAll();
        // Prefix testu: identifikátor první položky fixtury je `<prefix>I1`.
        $prefix = substr((string) $raw->connection()->query('SELECT [ident] FROM [items] WHERE [id] = 1')->fetchSingle(), 0, -2);
        foreach ($rows as $row) {
            $code = (string) $row['unit'];
            [$name, $shortcut, $quantity] = self::UNITS[substr($code, strlen($prefix))] ?? ['Jednotka ' . $code, $code, 'other'];
            yield self::unit($code, $name, $shortcut, $quantity, (int) $row['items']);
        }
        yield self::unit($prefix . 'bal', 'Balení po 10', 'bal.10', 'count', 1);
        yield self::unit($prefix . 'old', 'Stará jednotka', 'st.', 'other', 0);
    }

    private static function unit(string $code, string $name, string $shortcut, string $quantity, int $used): SourceValue
    {
        return new SourceValue(
            key: $code,
            label: $shortcut . ' — ' . $name,
            stats: new SourceStats(count: $used, countTotal: $used),
            sameCodeCandidate: $code,
            createValues: ['code' => $code, 'name' => $name, 'shortcut' => $shortcut, 'quantity' => $quantity],
        );
    }
}
