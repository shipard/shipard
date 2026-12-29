<?php
declare(strict_types=1);

namespace Shipard\Core\Viewer;

/**
 * Záložky vieweru (`TableViewer::getBottomTabs()`) — umístění, počty
 * a výchozí záložka (#225 D10). Čisté funkce nad tím, co viewer vrací;
 * viewer říká záložky a počty, controller z nich skládá odpověď.
 *
 * Kontrakt:
 *  - umístění `bottom` (lišta pod seznamem, výchozí) nebo `top` (nad
 *    seznamem, pod lištou vieweru);
 *  - počty jdou s první stránkou řádků (`rows` → `bottomTabs.counts`),
 *    ne s meta — po rozhodnutí se změní bez nového načtení meta;
 *  - viewer, který otevírá na první neprázdné záložce, dostane požadavek
 *    bez `filter[bottomTab]` a záložku vybere server podle počtů
 *    (`bottomTabs.active` v odpovědi);
 *  - záložka s `hideEmpty` se bez záznamů neukazuje.
 */
final class ViewerTabs
{
    public const string PLACEMENT_BOTTOM = 'bottom';
    public const string PLACEMENT_TOP = 'top';

    /** @var list<string> */
    public const array PLACEMENTS = [self::PLACEMENT_BOTTOM, self::PLACEMENT_TOP];

    /** Otevřít na `default` z meta, jinak na první záložce. */
    public const string OPEN_DEFAULT = 'default';
    /** Otevřít na první záložce zleva, která má záznamy. */
    public const string OPEN_FIRST_NON_EMPTY = 'firstNonEmpty';

    /** Id filtru, kterým frontend posílá aktivní záložku. */
    public const string FILTER_ID = 'bottomTab';

    private function __construct()
    {
    }

    /**
     * Umístění pro meta — neznámá hodnota od vieweru je `bottom`.
     */
    public static function placement(string $placement): string
    {
        return in_array($placement, self::PLACEMENTS, true) ? $placement : self::PLACEMENT_BOTTOM;
    }

    /**
     * Nese požadavek aktivní záložku?
     *
     * @param list<array{id: mixed, value: mixed}> $filters
     */
    public static function requested(array $filters): bool
    {
        foreach ($filters as $filter) {
            if (($filter['id'] ?? null) === self::FILTER_ID && is_scalar($filter['value'] ?? null) && (string) $filter['value'] !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Filtry bez aktivní záložky — počty se počítají pro všechny záložky
     * najednou, na té aktivní nezáleží.
     *
     * @param list<array{id: mixed, value: mixed}> $filters
     * @return list<array{id: mixed, value: mixed}>
     */
    public static function withoutTab(array $filters): array
    {
        return array_values(array_filter(
            $filters,
            static fn (array $filter): bool => ($filter['id'] ?? null) !== self::FILTER_ID,
        ));
    }

    /**
     * Filtry s danou záložkou jako aktivní.
     *
     * @param list<array{id: mixed, value: mixed}> $filters
     * @return list<array{id: mixed, value: mixed}>
     */
    public static function withTab(array $filters, string|int $tabId): array
    {
        return [...self::withoutTab($filters), ['id' => self::FILTER_ID, 'value' => $tabId]];
    }

    /**
     * Počty pro odpověď: seznam `{id, count}` v pořadí záložek. Seznam,
     * ne mapa — id záložky je string i int a mapa s klíči 0, 1, 2 by se
     * do JSON zapsala jako pole. Záložka bez počtu v seznamu chybí,
     * počet záložky, kterou viewer nemá, se zahodí.
     *
     * @param list<array<string, mixed>> $tabs getBottomTabs()
     * @param array<string|int, mixed> $counts id záložky → počet
     * @return list<array{id: string|int, count: int}>
     */
    public static function counts(array $tabs, array $counts): array
    {
        $list = [];
        foreach ($tabs as $tab) {
            $id = $tab['id'] ?? null;
            if ((!is_string($id) && !is_int($id)) || !array_key_exists($id, $counts)) {
                continue;
            }
            $count = $counts[$id];
            if (!is_int($count) && !(is_string($count) && ctype_digit($count))) {
                continue;
            }
            $list[] = ['id' => $id, 'count' => max(0, (int) $count)];
        }
        return $list;
    }

    /**
     * První záložka zleva, která má záznamy. Bez neprázdné záložky první,
     * která se ukazuje i prázdná (bez `hideEmpty`), jinak první vůbec;
     * `null` jen u vieweru bez záložek.
     *
     * @param list<array<string, mixed>> $tabs getBottomTabs()
     * @param array<string|int, mixed> $counts id záložky → počet
     */
    public static function firstNonEmpty(array $tabs, array $counts): string|int|null
    {
        $known = [];
        foreach (self::counts($tabs, $counts) as $item) {
            $known[$item['id']] = $item['count'];
        }

        $first = null;
        $firstShown = null;
        foreach ($tabs as $tab) {
            $id = $tab['id'] ?? null;
            if (!is_string($id) && !is_int($id)) {
                continue;
            }
            if (($known[$id] ?? 0) > 0) {
                return $id;
            }
            $first ??= $id;
            if (($tab['hideEmpty'] ?? false) !== true) {
                $firstShown ??= $id;
            }
        }
        return $firstShown ?? $first;
    }
}
