<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\RecordFilter;
use Shipard\Module\Imports\Core\Connector\RecordSource;
use Shipard\Module\Imports\Core\Connector\SourceRecord;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor `testSystem` s **mapou pokladen** (#185 D141–D144).
 *
 * Hodnoty mapy (snímek pokladny nenese, jsou dané tady):
 *
 * - `<prefix>K1` hlavní pokladna — platná, výchozí pokladna měny,
 * - `<prefix>K2` stará pokladna — zdroj ji vede **v archivu**
 *   (`createArchived`, D142),
 * - `<prefix>K3` nikdy nepoužitá pokladna.
 *
 * Účet v účetnictví nesou všechny odkazem do mapy účtů na účet
 * `211<prefix>`, který konektor k účtům snímku přidává.
 *
 * Faktury fixtury, které byly zaplacené hotově (D144) — pokyn nese
 * `payment.method: cash` a pokladnu odkazem `{map: cashDesks, key}`:
 * `R1` (vydaná s DPH) na pokladnu `K2` v archivu, `R6` (přijatá) a `R7`
 * (vydaná) na pokladnu `K1`.
 */
final class WithCashDesks implements ImportConnector, RecordSource
{
    public const MAP_CASH_DESKS = 'cashDesks';

    /** Klíč dokladu bez prefixu → pokladna bez prefixu. */
    public const CASH_DOCUMENTS = ['R1' => 'K2', 'R6' => 'K1', 'R7' => 'K1'];

    /** Syntetika účtu pokladen — číslo účtu je `211<prefix>`. */
    public const CASH_ACCOUNT = '211';

    private readonly TestSystemConnector $inner;

    /** @param list<string> $archived pokladny (bez prefixu), které zdroj vede v archivu */
    public function __construct(private readonly array $archived = ['K2'])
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
                id: self::MAP_CASH_DESKS,
                name: 'Cash desks',
                targetTable: 'economy_codebooks_cash_desks',
                names: ['cs' => 'Pokladny', 'en' => 'Cash desks'],
                order: 25,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
        ];
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        if ($mapId === self::MAP_CASH_DESKS) {
            yield from $this->cashDeskValues($raw);
            return;
        }
        yield from $this->inner->sourceValues($mapId, $raw, $period);
        if ($mapId === TestSystemConnector::MAP_ACCOUNTS) {
            // Účet pokladen — snímek ho nemá, pokladny na něj odkazují.
            $number = self::CASH_ACCOUNT . self::prefix($raw);
            yield new SourceValue(
                key: $number,
                label: $number . ' — Pokladna',
                stats: new SourceStats(count: 3, countTotal: 3),
                sameCodeCandidate: $number,
                createValues: ['number' => $number, 'name' => 'Pokladna'],
            );
        }
    }

    public function recordDefinitions(): array
    {
        return $this->inner->recordDefinitions();
    }

    public function recordGroups(string $area, RawSnapshotReader $raw, ImportPeriod $period): array
    {
        return $this->inner->recordGroups($area, $raw, $period);
    }

    public function recordKeys(string $area, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        return $this->inner->recordKeys($area, $raw, $period);
    }

    public function records(string $area, RawSnapshotReader $raw, ImportPeriod $period, RecordFilter $filter): iterable
    {
        $prefix = self::prefix($raw);
        foreach ($this->inner->records($area, $raw, $period, $filter) as $record) {
            $desk = $record instanceof SourceRecord ? (self::CASH_DOCUMENTS[substr($record->key, strlen($prefix))] ?? null) : null;
            if ($desk === null || !is_array($record->payload)) {
                yield $record;
                continue;
            }
            // Faktura zaplacená hotově: způsob úhrady a pokladna; vlastní účet
            // faktuře vydané zůstává — cíl ho chce i u hotovosti.
            $payload = $record->payload;
            $payload['payment'] = ['method' => 'cash'] + (array) ($payload['payment'] ?? []);
            $payload['cashDesk'] = ['map' => self::MAP_CASH_DESKS, 'key' => $prefix . $desk];
            yield new SourceRecord($record->key, $record->group, $record->label, $record->date, $payload, $record->blocked);
        }
    }

    /** @return iterable<SourceValue> */
    private function cashDeskValues(RawSnapshotReader $raw): iterable
    {
        $prefix = self::prefix($raw);
        $account = ['map' => TestSystemConnector::MAP_ACCOUNTS, 'key' => self::CASH_ACCOUNT . $prefix];
        yield self::desk($prefix . 'K1', 'Hlavní pokladna', $account, used: 2, default: true, archived: in_array('K1', $this->archived, true));
        yield self::desk($prefix . 'K2', 'Stará pokladna', $account, used: 1, archived: in_array('K2', $this->archived, true));
        yield self::desk($prefix . 'K3', 'Nikdy nepoužitá pokladna', $account, used: 0);
    }

    /** @param array{map: string, key: string} $account odkaz na účet v účetnictví */
    private static function desk(string $code, string $name, array $account, int $used, bool $default = false, bool $archived = false): SourceValue
    {
        return new SourceValue(
            key: $code,
            label: $code . ' — ' . $name,
            stats: new SourceStats(count: $used, countTotal: $used),
            sameCodeCandidate: $code,
            createValues: [
                'code' => $code,
                'name' => $name,
                'currency' => 'czk',
                'is_default' => $default ? 1 : 0,
                'accounting_account' => $account,
            ],
            createArchived: $archived,
        );
    }

    /** Prefix testu: identifikátor první položky fixtury je `<prefix>I1`. */
    private static function prefix(RawSnapshotReader $raw): string
    {
        return substr((string) $raw->connection()->query('SELECT [ident] FROM [items] WHERE [id] = 1')->fetchSingle(), 0, -2);
    }
}
