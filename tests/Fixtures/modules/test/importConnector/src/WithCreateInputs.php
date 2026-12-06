<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\CreateInput;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem`, jehož mapa bankovních účtů má **vstupy založení**
 * (#185 D127): měnu (enum, povinná) a účet v účetnictví (odkaz, nepovinný)
 * zdroj „nenese“ — konektor je z hodnot vypouští a doplní je člověk při
 * rozhodnutí „založit“.
 *
 * `$deliver` = sloupec vstupu, který konektor přesto dodá (porušení pravidla
 * obnovy map).
 */
final class WithCreateInputs implements ImportConnector
{
    public const CURRENCY = 'currency';
    public const ACCOUNT = 'accounting_account';

    private readonly TestSystemConnector $inner;

    /** @param list<CreateInput>|null $inputs vstupy mapy; `null` = měna povinná, účet nepovinný */
    public function __construct(private readonly ?array $inputs = null, private readonly ?string $deliver = null)
    {
        $this->inner = new TestSystemConnector();
    }

    public function fiscalYears(RawSnapshotReader $raw): array
    {
        return $this->inner->fiscalYears($raw);
    }

    public function maps(): array
    {
        $maps = [];
        foreach ($this->inner->maps() as $map) {
            $maps[] = $map->id !== TestSystemConnector::MAP_BANK_ACCOUNTS ? $map : new MapDefinition(
                id: $map->id,
                name: $map->name,
                targetTable: $map->targetTable,
                names: $map->names,
                order: $map->order,
                defaultPolicy: $map->defaultPolicy,
                canCreate: $map->canCreate,
                proposeCreate: $map->proposeCreate,
                area: $map->area,
                proposeUnused: $map->proposeUnused,
                createInputs: $this->inputs ?? [new CreateInput(self::CURRENCY, true), new CreateInput(self::ACCOUNT)],
            );
        }
        return $maps;
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        foreach ($this->inner->sourceValues($mapId, $raw, $period) as $value) {
            if ($mapId !== TestSystemConnector::MAP_BANK_ACCOUNTS || $value->createValues === null) {
                yield $value;
                continue;
            }
            $createValues = $value->createValues;
            foreach ([self::CURRENCY, self::ACCOUNT] as $column) {
                if ($column !== $this->deliver) {
                    unset($createValues[$column]);
                } elseif (!isset($createValues[$column])) {
                    $createValues[$column] = 'czk';
                }
            }
            yield new SourceValue(
                key: $value->key,
                label: $value->label,
                stats: $value->stats,
                sameCodeCandidate: $value->sameCodeCandidate,
                createValues: $createValues,
            );
        }
    }
}
