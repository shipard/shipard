<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings;

use Shipard\Module\Base\Places\PlaceDocument;

/**
 * Obsazenost míst smlouvami (#174 D40, D41) — jediné místo, které říká,
 * která smlouva místo obsazuje. Čte ho varování o překryvu při uložení
 * smlouvy ({@see ContractDocument}) i štítek obsazenosti u místa (řádek
 * stromu a seznamu, hlavička detailu), takže se obě pravidla nerozejdou.
 *
 * Smlouva místo obsazuje, když:
 *   - její typ má vlastnost „obsazuje místo“ ({@see ContractTypes::occupiesPlaces()};
 *     virtuální kancelář ne) — dotaz vyřazuje neobsazující typy podle
 *     denormalizovaného sloupce `type` smlouvy, takže typ mimo konfiguraci
 *     obsazuje;
 *   - je ve stavu V pořádku nebo V opravě ({@see ContractDocument::VALID_STATES})
 *     — koncept, Ukončená, Zrušená ani Smazaná neobsazují;
 *   - doba smlouvy zasahuje do sledovaného období; prázdné ukončení = doba
 *     neurčitá, prázdné zahájení = platí odjakživa. Smlouva V pořádku
 *     s ukončením v minulosti už neobsazuje, i když ještě není Ukončená.
 *
 * Štítek se týká jen místa přímo ve smlouvě — obsazenost se nedědí nahoru
 * ani dolů stromem míst (D42).
 *
 * „Dnes“ dostává třída parametrem (testy, časová zóna zdroje dat #179),
 * nikdy `CURDATE()` v dotazu. Oba dotazy jdou jedním čtením
 * ({@see fetchContractPlaces()}, přepsatelné v testech) — vždy **jeden
 * dotaz** pro všechna místa, ne dotaz na místo.
 */
class PlaceOccupancy
{
    public function __construct(
        private readonly ?\Dibi\Connection $db,
        private readonly ContractTypes $types,
    ) {
    }

    /**
     * Obsazující smlouvy mimo `$excludeId`, které mají některé z míst
     * a jejich doba se s `$start`–`$end` překrývá (hraniční den se počítá
     * na obou stranách). Řazeno podle zahájení — první nález na místo je
     * ten nejstarší.
     *
     * @param list<int> $placeIds
     * @return list<array{place: int, place_name: ?string, contract: int, number: ?string,
     *                    title: ?string, date_start: ?string, date_end: ?string}>
     */
    public function overlaps(array $placeIds, string $start, ?string $end, ?int $excludeId): array
    {
        return $this->contractPlaces($placeIds, $start, $end, $excludeId);
    }

    /**
     * Obsazenost míst ke dni `$today`: kolik obsazujících smluv místo
     * právě má (`current`) a kdy začíná nejbližší budoucí (`nextStart`,
     * ISO datum nebo null). Místo bez platné i bez budoucí smlouvy ve
     * výsledku není.
     *
     * @param list<int> $placeIds
     * @return array<int, array{current: int, nextStart: ?string}>
     */
    public function states(array $placeIds, string $today): array
    {
        $states = [];
        foreach ($this->contractPlaces($placeIds, $today, null, null) as $row) {
            $placeId = $row['place'];
            $states[$placeId] ??= ['current' => 0, 'nextStart' => null];

            $start = $row['date_start'];
            if ($start === null || $start <= $today) {
                $states[$placeId]['current']++;
            } elseif ($states[$placeId]['nextStart'] === null || $start < $states[$placeId]['nextStart']) {
                $states[$placeId]['nextStart'] = $start;
            }
        }
        return $states;
    }

    /**
     * @param list<int> $placeIds
     * @return list<array{place: int, place_name: ?string, contract: int, number: ?string,
     *                    title: ?string, date_start: ?string, date_end: ?string}>
     */
    private function contractPlaces(array $placeIds, string $endsFrom, ?string $startsUntil, ?int $excludeId): array
    {
        $placeIds = array_values(array_unique(array_map('intval', $placeIds)));
        if ($placeIds === []) {
            return [];
        }

        $rows = [];
        foreach ($this->fetchContractPlaces([
            'places'       => $placeIds,
            'states'       => ContractDocument::VALID_STATES,
            'excludeTypes' => $this->types->nonOccupyingTypes(),
            'endsFrom'     => $endsFrom,
            'startsUntil'  => $startsUntil,
            'excludeId'    => $excludeId,
        ]) as $row) {
            $rows[] = [
                'place'      => (int) ($row['place'] ?? 0),
                'place_name' => isset($row['place_name']) ? (string) $row['place_name'] : null,
                'contract'   => (int) ($row['contract'] ?? 0),
                'number'     => isset($row['number']) ? (string) $row['number'] : null,
                'title'      => isset($row['title']) ? (string) $row['title'] : null,
                'date_start' => self::isoDate($row['date_start'] ?? null),
                'date_end'   => self::isoDate($row['date_end'] ?? null),
            ];
        }
        return $rows;
    }

    /**
     * Vazby míst obsazujících smluv podle filtru — jedním dotazem
     * (přepsatelné v testech). Bez spojení nic.
     *
     * @param array{places: list<int>, states: list<int>, excludeTypes: list<string>,
     *              endsFrom: string, startsUntil: ?string, excludeId: ?int} $filter
     * @return list<array<string, mixed>> `{place, place_name, contract, number, title, date_start, date_end}`
     */
    protected function fetchContractPlaces(array $filter): array
    {
        if ($this->db === null) {
            return [];
        }
        [$sql, $args] = self::query($filter);
        return array_map(
            static fn ($row): array => is_array($row) ? $row : iterator_to_array($row),
            $this->db->fetchAll($sql, ...$args),
        );
    }

    /**
     * Dotaz na vazby míst obsazujících smluv: místa, stavy, konec smlouvy
     * nejdřív `endsFrom` (prázdný = neomezeně); volitelně začátek nejpozději
     * `startsUntil` (prázdný = odjakživa), bez smlouvy `excludeId` a bez
     * neobsazujících typů. Řazeno podle zahájení, pak id smlouvy.
     *
     * @param array{places: list<int>, states: list<int>, excludeTypes: list<string>,
     *              endsFrom: string, startsUntil: ?string, excludeId: ?int} $filter
     * @return array{0: string, 1: list<mixed>} [SQL, parametry]
     */
    public static function query(array $filter): array
    {
        $sql = 'SELECT [cp].[place], [p].[name] AS [place_name], [c].[id] AS [contract],'
            . ' [c].[number], [c].[title], [c].[date_start], [c].[date_end]'
            . ' FROM [' . ContractDocument::PLACES_TABLE . '] [cp]'
            . ' JOIN [' . ContractDocument::TABLE . '] [c] ON [c].[id] = [cp].[contract]'
            . ' LEFT JOIN [' . PlaceDocument::TABLE . '] [p] ON [p].[id] = [cp].[place]'
            . ' WHERE [cp].[place] IN %in AND [c].[docState] IN %in'
            . ' AND ([c].[date_end] IS NULL OR [c].[date_end] >= %d)';
        $args = [$filter['places'], $filter['states'], $filter['endsFrom']];

        if ($filter['startsUntil'] !== null) {
            $sql .= ' AND ([c].[date_start] IS NULL OR [c].[date_start] <= %d)';
            $args[] = $filter['startsUntil'];
        }
        if ($filter['excludeId'] !== null) {
            $sql .= ' AND [c].[id] <> %i';
            $args[] = $filter['excludeId'];
        }
        if ($filter['excludeTypes'] !== []) {
            $sql .= ' AND ([c].[type] IS NULL OR [c].[type] NOT IN %in)';
            $args[] = $filter['excludeTypes'];
        }
        $sql .= ' ORDER BY [c].[date_start], [c].[id]';

        return [$sql, $args];
    }

    private static function isoDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $string = trim((string) ($value ?? ''));
        return $string !== '' ? substr($string, 0, 10) : null;
    }
}
