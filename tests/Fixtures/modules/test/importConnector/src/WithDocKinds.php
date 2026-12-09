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
 * Konektor `testSystem` s **mapou druhů dokladů** a **pravidly účtování**
 * jako závislými záznamy druhů (#185 D157, D159–D161).
 *
 * Hodnoty mapy Druhy dokladů (snímek druhy nenese, jsou dané tady):
 *
 * - `<prefix>DK1` prodej služeb (faktura vydaná) — pravidlo „311 → účet
 *   `311<prefix>`“ (klíč řádku `<prefix>DK1-311`),
 * - `<prefix>DK2` starý druh faktur vydaných — zdroj ho vede **v archivu**
 *   (`createArchived`, D142), pravidlo nemá,
 * - `<prefix>DK3` nákup (faktura přijatá) — pravidlo „321 → účet
 *   `321<prefix>`“.
 *
 * Druh položky `<prefix>X` (vlastní typ) nese pravidlo „518 → účet
 * `518<prefix>`“ (klíč `<prefix>X-518`). Účet `311<prefix>` konektor
 * k účtům snímku přidává a účtům snímku dává povahu podle syntetiky
 * ({@see ACCOUNT_KINDS}) — pravidlo vede jen na účet stejné povahy jako
 * syntetika.
 *
 * Číselné řady nesou režim druhu a výchozí druh odkazem do mapy druhů
 * (D160): `N1` výběr s `DK1`, `N2` pevný druh `DK1`, `N3` výběr s `DK3`.
 * Doklady řady `N1` nesou druh `DK1` (D161).
 */
final class WithDocKinds implements ImportConnector, RecordSource
{
    public const MAP_DOC_KINDS = 'docKinds';

    /** Syntetika účtu pohledávek — číslo účtu je `311<prefix>`. */
    public const RECEIVABLES_ACCOUNT = '311';

    /** Povaha účtu podle syntetiky (`economy.accounting.accountKinds`): aktiva, pasiva, náklady. */
    public const ACCOUNT_KINDS = ['221' => 0, '311' => 0, '321' => 1, '395' => 0, '501' => 2, '518' => 2];

    /** Řada bez prefixu → [režim druhu, druh bez prefixu]. */
    public const SERIES_KINDS = ['N1' => ['choose', 'DK1'], 'N2' => ['fixed', 'DK1'], 'N3' => ['choose', 'DK3']];

    /** Druh dokladů řady `N1`. */
    public const DOCUMENT_KIND = 'DK1';

    private readonly TestSystemConnector $inner;

    /**
     * @param list<string> $archived druhy dokladů (bez prefixu), které zdroj vede v archivu
     * @param array<string, array{0: string, 1: string}> $seriesKinds řada bez prefixu → [režim druhu, druh bez prefixu]
     * @param bool $duplicateRule druh `DK1` nese pravidlo dvakrát (klíč `<prefix>DK1-311-2`) — druhé odmítne dokument pravidla
     */
    public function __construct(
        private readonly array $archived = ['DK2'],
        private readonly array $seriesKinds = self::SERIES_KINDS,
        private readonly bool $duplicateRule = false,
    ) {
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
                id: self::MAP_DOC_KINDS,
                name: 'Document kinds',
                targetTable: 'docs_core_kinds',
                names: ['cs' => 'Druhy dokladů', 'en' => 'Document kinds'],
                order: 75,
                defaultPolicy: MapPolicy::Block,
                canCreate: true,
                proposeCreate: true,
            ),
        ];
    }

    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
    {
        $prefix = self::prefix($raw);
        if ($mapId === self::MAP_DOC_KINDS) {
            yield $this->kind($prefix, 'DK1', 'Prodej služeb', 'invno', 3, '311');
            yield $this->kind($prefix, 'DK2', 'Starý druh', 'invno', 1, null);
            yield $this->kind($prefix, 'DK3', 'Nákup', 'invni', 2, '321');
            return;
        }
        foreach ($this->inner->sourceValues($mapId, $raw, $period) as $value) {
            yield match ($mapId) {
                TestSystemConnector::MAP_ITEM_KINDS => self::withItemKindRule($value, $prefix),
                TestSystemConnector::MAP_NUMBER_SERIES => $this->withSeriesKind($value, $prefix),
                TestSystemConnector::MAP_ACCOUNTS => self::withAccountKind($value),
                default => $value,
            };
        }
        if ($mapId === TestSystemConnector::MAP_ACCOUNTS) {
            // Účet pohledávek — snímek ho nemá, pravidlo druhu DK1 na něj odkazuje.
            $number = self::RECEIVABLES_ACCOUNT . $prefix;
            yield new SourceValue(
                key: $number,
                label: $number . ' — Odběratelé',
                stats: new SourceStats(count: 3, countTotal: 3),
                sameCodeCandidate: $number,
                createValues: ['number' => $number, 'name' => 'Odběratelé', 'account_kind' => self::ACCOUNT_KINDS[self::RECEIVABLES_ACCOUNT]],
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
        $series = ['map' => TestSystemConnector::MAP_NUMBER_SERIES, 'key' => $prefix . 'N1'];
        foreach ($this->inner->records($area, $raw, $period, $filter) as $record) {
            if (!$record instanceof SourceRecord || !is_array($record->payload) || ($record->payload['numberSeries'] ?? null) !== $series) {
                yield $record;
                continue;
            }
            $payload = $record->payload;
            $payload['kind'] = ['map' => self::MAP_DOC_KINDS, 'key' => $prefix . self::DOCUMENT_KIND];
            yield new SourceRecord($record->key, $record->group, $record->label, $record->date, $payload, $record->blocked);
        }
    }

    /** Druh dokladu s pravidlem účtování na účet `<syntetika><prefix>`, nebo bez pravidla. */
    private function kind(string $prefix, string $code, string $name, string $docType, int $used, ?string $synthetic): SourceValue
    {
        $key = $prefix . $code;
        $rules = $synthetic === null ? null : [self::rule($key, $synthetic, $prefix)];
        if ($rules !== null && $this->duplicateRule && $code === 'DK1') {
            $rules[] = ['key' => $rules[0]['key'] . '-2'] + $rules[0];
        }
        return new SourceValue(
            key: $key,
            label: $key . ' — ' . $name,
            stats: new SourceStats(count: $used, countTotal: $used),
            sameCodeCandidate: $key,
            createValues: ['code' => $key, 'name' => $name, 'doc_type' => $docType],
            createChildren: $rules === null ? null : ['economy_accounting_rules' => $rules],
            createArchived: in_array($code, $this->archived, true),
        );
    }

    /** Druh položky `<prefix>X` dostane pravidlo „518 → `518<prefix>`“. */
    private static function withItemKindRule(SourceValue $value, string $prefix): SourceValue
    {
        if ($value->key !== $prefix . 'X' || $value->createValues === null) {
            return $value;
        }
        return new SourceValue(
            key: $value->key,
            label: $value->label,
            stats: $value->stats,
            sameCodeCandidate: $value->sameCodeCandidate,
            createValues: $value->createValues,
            createChildren: ['economy_accounting_rules' => [self::rule($value->key, '518', $prefix)]],
        );
    }

    /** Účet snímku s povahou podle syntetiky. */
    private static function withAccountKind(SourceValue $value): SourceValue
    {
        $kind = self::ACCOUNT_KINDS[substr($value->key, 0, 3)] ?? null;
        if ($kind === null || $value->createValues === null) {
            return $value;
        }
        return new SourceValue(
            key: $value->key,
            label: $value->label,
            stats: $value->stats,
            sameCodeCandidate: $value->sameCodeCandidate,
            createValues: $value->createValues + ['account_kind' => $kind],
        );
    }

    /** Řada s režimem druhu a výchozím druhem odkazem do mapy druhů (D160). */
    private function withSeriesKind(SourceValue $value, string $prefix): SourceValue
    {
        $kind = $this->seriesKinds[substr($value->key, strlen($prefix))] ?? null;
        if ($kind === null || $value->createValues === null) {
            return $value;
        }
        return new SourceValue(
            key: $value->key,
            label: $value->label,
            stats: $value->stats,
            sameCodeCandidate: $value->sameCodeCandidate,
            createValues: $value->createValues + [
                'doc_kind_mode' => $kind[0],
                'doc_kind' => ['map' => self::MAP_DOC_KINDS, 'key' => $prefix . $kind[1]],
            ],
            createBlocked: $value->createBlocked,
        );
    }

    /** @return array{key: string, values: array<string, mixed>} pravidlo „syntetika → `<syntetika><prefix>`“ */
    private static function rule(string $parent, string $synthetic, string $prefix): array
    {
        return [
            'key' => $parent . '-' . $synthetic,
            'values' => [
                'synthetic' => $synthetic,
                'account' => ['map' => TestSystemConnector::MAP_ACCOUNTS, 'key' => $synthetic . $prefix],
            ],
        ];
    }

    /** Prefix testu: identifikátor první položky fixtury je `<prefix>I1`. */
    private static function prefix(RawSnapshotReader $raw): string
    {
        return substr((string) $raw->connection()->query('SELECT [ident] FROM [items] WHERE [id] = 1')->fetchSingle(), 0, -2);
    }
}
