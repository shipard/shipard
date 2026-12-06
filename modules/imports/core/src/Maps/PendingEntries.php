<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Která položka mapy **čeká na rozhodnutí** (#185 D86, D91) — jediné místo
 * pravidla, jednou jako predikát nad řádkem a jednou jako podmínka SQL:
 *
 * - položka je v aktivním snímku (`present = 1`) — zmizelá hodnota se
 *   nepřevádí a rozhodnutí nepotřebuje,
 * - a nemá schválené rozhodnutí, nebo má schválené „založit“ v oblasti,
 *   kde se z mapy nezakládá (`PlanArea::allowsCreate()` — způsob „ručně“),
 *   nebo má schválené „založit“, kterému chybí povinný vstup založení
 *   (D127 — definice mapy vstup přidala později).
 *
 * Podle predikátu počítá stav oblasti ({@see \Shipard\Module\Imports\Core\Overview\MapCounts},
 * `Areas\AreaDiff`), podle podmínky filtruje agenda Položky map — shodu
 * hlídá integrační test.
 */
final class PendingEntries
{
    /** Příznak řádku: schválenému „založit“ chybí povinný vstup založení. */
    public const INPUT_MISSING = 'input_missing';

    /**
     * @param array<string, mixed> $row řádek položky nebo agregace se
     *        sloupci `present`, `state`, `action` a příznakem
     *        {@see INPUT_MISSING} (chybí = vstupy jsou úplné)
     * @param bool $allowsCreate smí mít položka v oblasti své mapy schválené „založit“
     */
    public static function isPending(array $row, bool $allowsCreate): bool
    {
        if ((int) ($row['present'] ?? 0) !== 1) {
            return false;
        }
        if ((string) ($row['state'] ?? '') !== EntryState::Approved->value) {
            return true;
        }
        return (string) ($row['action'] ?? '') === EntryAction::Create->value
            && (!$allowsCreate || !empty($row[self::INPUT_MISSING]));
    }

    /**
     * Totéž jako podmínka dotazu nad položkami.
     *
     * @param string $alias alias tabulky položek v dotazu
     * @param list<int> $mapsWithoutCreate mapy oblastí, kde se z mapy
     *        nezakládá ({@see MapStore::mapsWithoutCreate()})
     * @return array{0: string, 1: list<mixed>} podmínka pro Dibi a její parametry
     */
    public static function condition(string $alias, array $mapsWithoutCreate): array
    {
        $present = $alias . '.`present` = 1';
        $undecided = $alias . '.`state` <> %s';
        if ($mapsWithoutCreate === []) {
            return ['(' . $present . ' AND ' . $undecided . ')', [EntryState::Approved->value]];
        }
        return [
            '(' . $present . ' AND (' . $undecided . ' OR (' . $alias . '.`action` = %s AND ' . $alias . '.`map` IN %in)))',
            [EntryState::Approved->value, EntryAction::Create->value, array_values($mapsWithoutCreate)],
        ];
    }
}
