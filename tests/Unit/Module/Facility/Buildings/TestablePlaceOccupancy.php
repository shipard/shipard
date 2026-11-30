<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings;

use Shipard\Module\Facility\Buildings\PlaceOccupancy;

/**
 * Obsazenost nad smlouvami z pole: čtení uplatní filtr stejně jako SQL
 * (místa, stavy, konec smlouvy, začátek, vynechaná smlouva, neobsazující
 * typy) a zaznamená každé volání — test tak hlídá i počet dotazů.
 */
class TestablePlaceOccupancy extends PlaceOccupancy
{
    /** @var list<array<string, mixed>> smlouvy `{id, number, type, docState, date_start, date_end, places}` */
    public array $contracts = [];
    /** @var list<array<string, mixed>> filtry jednotlivých čtení */
    public array $reads = [];

    protected function fetchContractPlaces(array $filter): array
    {
        $this->reads[] = $filter;
        $rows = [];
        foreach ($this->contracts as $contract) {
            if (!in_array($contract['docState'], $filter['states'], true)
                || in_array($contract['type'], $filter['excludeTypes'], true)
                || $contract['id'] === $filter['excludeId']
                || ($contract['date_end'] !== null && $contract['date_end'] < $filter['endsFrom'])
                || ($filter['startsUntil'] !== null && $contract['date_start'] !== null && $contract['date_start'] > $filter['startsUntil'])
            ) {
                continue;
            }
            foreach ($contract['places'] as $placeId) {
                if (in_array($placeId, $filter['places'], true)) {
                    $rows[] = [
                        'place' => $placeId, 'place_name' => 'Místo ' . $placeId, 'contract' => $contract['id'],
                        'number' => $contract['number'], 'title' => 'Smlouva ' . $contract['id'],
                        'date_start' => $contract['date_start'], 'date_end' => $contract['date_end'],
                    ];
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a['date_start'], $a['contract']] <=> [$b['date_start'], $b['contract']]);
        return $rows;
    }
}
