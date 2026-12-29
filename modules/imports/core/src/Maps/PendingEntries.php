<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Která položka mapy **čeká na rozhodnutí** (#185 D86, D91) — jediné místo
 * pravidla, jednou jako predikát nad řádkem a jednou jako podmínka SQL:
 *
 * - položka je v aktivním snímku (`present = 1`) — zmizelá hodnota se
 *   nepřevádí a rozhodnutí nepotřebuje,
 * - převod ji **potřebuje** (`need = 2`, {@see NeededEntries}, #225 D4) —
 *   položka, kterou výběr nepotřebuje nebo na kterou odkazuje jen něco, co
 *   smí vzniknout i bez ní, na rozhodnutí nečeká,
 * - a nemá schválené rozhodnutí, nebo má schválené „založit“ v oblasti,
 *   kde se z mapy nezakládá (`PlanArea::allowsCreate()` — způsob „ručně“),
 *   nebo má schválené „založit“, kterému chybí povinný vstup založení
 *   (D127 — definice mapy vstup přidala později).
 *
 * Podle predikátu počítá stav oblasti ({@see \Shipard\Module\Imports\Core\Overview\MapCounts},
 * `Areas\AreaDiff`), podle podmínky filtruje agenda Položky map — shodu
 * hlídá integrační test.
 *
 * Vedle toho je tu druhá otázka: která položka se má **nabídnout**
 * ({@see isOffered()}, {@see offeredCondition()}, #225 D9) — ve snímku,
 * bez platného rozhodnutí a rozsah ji aspoň nabízí (`need > 0`). Stav
 * oblasti čte první otázku, tlačítka a seznamy druhou: bez Dokladů mají
 * účty `need = 1`, převod na ně nečeká, a přesto se vybírají.
 */
final class PendingEntries
{
    /** Příznak řádku: schválenému „založit“ chybí povinný vstup založení. */
    public const INPUT_MISSING = 'input_missing';

    /**
     * @param array<string, mixed> $row řádek položky nebo agregace se
     *        sloupci `present`, `need`, `state`, `action` a příznakem
     *        {@see INPUT_MISSING} (chybí = vstupy jsou úplné)
     * @param bool $allowsCreate smí mít položka v oblasti své mapy schválené „založit“
     */
    public static function isPending(array $row, bool $allowsCreate): bool
    {
        return NeededEntries::of($row) === NeededEntries::NEEDED && self::isOpen($row, $allowsCreate);
    }

    /**
     * Položka, která se nabízí k rozhodnutí: ve snímku, bez platného
     * rozhodnutí a rozsah ji potřebuje nebo aspoň nabízí (`need > 0`).
     * Každá čekající položka je i nabízená.
     *
     * @param array<string, mixed> $row
     */
    public static function isOffered(array $row, bool $allowsCreate): bool
    {
        return NeededEntries::of($row) > NeededEntries::NONE && self::isOpen($row, $allowsCreate);
    }

    /**
     * Položka ve snímku bez platného rozhodnutí — bez ohledu na to, jestli
     * ji převod potřebuje. Podle potřeby se pak dělí na čekající
     * ({@see isPending()}), nabízené a nepotřebné.
     *
     * @param array<string, mixed> $row
     */
    public static function isOpen(array $row, bool $allowsCreate): bool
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
     * @param array<int, list<string>> $requiredInputs id mapy → sloupce
     *        povinných vstupů založení ({@see MapStore::requiredCreateInputs()})
     * @return array{0: string, 1: list<mixed>} podmínka pro Dibi a její parametry
     */
    public static function condition(string $alias, array $mapsWithoutCreate, array $requiredInputs = []): array
    {
        return self::open($alias, '= ' . NeededEntries::NEEDED, $mapsWithoutCreate, $requiredInputs);
    }

    /**
     * {@see isOffered()} jako podmínka dotazu — parametry jako {@see condition()}.
     *
     * @param list<int> $mapsWithoutCreate
     * @param array<int, list<string>> $requiredInputs
     * @return array{0: string, 1: list<mixed>}
     */
    public static function offeredCondition(string $alias, array $mapsWithoutCreate, array $requiredInputs = []): array
    {
        return self::open($alias, '> ' . NeededEntries::NONE, $mapsWithoutCreate, $requiredInputs);
    }

    /**
     * {@see isOpen()} jako podmínka dotazu — bez ohledu na potřebu
     * (záložky seznamu Položky map, {@see EntryTabs}). Parametry jako
     * {@see condition()}.
     *
     * @param list<int> $mapsWithoutCreate
     * @param array<int, list<string>> $requiredInputs
     * @return array{0: string, 1: list<mixed>}
     */
    public static function openCondition(string $alias, array $mapsWithoutCreate, array $requiredInputs = []): array
    {
        return self::open($alias, null, $mapsWithoutCreate, $requiredInputs);
    }

    /**
     * {@see isOpen()} jako podmínka dotazu, zúžená potřebou.
     *
     * @param string|null $need porovnání sloupce potřeby (`= 2`, `> 0`); `null` = bez ohledu na potřebu
     * @param list<int> $mapsWithoutCreate
     * @param array<int, list<string>> $requiredInputs
     * @return array{0: string, 1: list<mixed>}
     */
    private static function open(string $alias, ?string $need, array $mapsWithoutCreate, array $requiredInputs): array
    {
        $present = $alias . '.`present` = 1' . ($need === null ? '' : ' AND ' . $alias . '.`' . NeededEntries::COLUMN . '` ' . $need);
        $undecided = $alias . '.`state` <> %s';

        // Schválené „založit“, které čeká dál: mapa, kde se nezakládá,
        // nebo položka bez povinného vstupu (uložené jsou jen vyplněné).
        $create = [];
        $params = [];
        if ($mapsWithoutCreate !== []) {
            $create[] = $alias . '.`map` IN %in';
            $params[] = array_values($mapsWithoutCreate);
        }
        foreach ($requiredInputs as $mapId => $columns) {
            $missing = [];
            $paths = [];
            foreach ($columns as $column) {
                $missing[] = 'COALESCE(JSON_VALUE(' . $alias . '.`' . CreateInputs::COLUMN . "`, %s), '') = ''";
                $paths[] = '$.' . $column;
            }
            if ($missing !== []) {
                $create[] = '(' . $alias . '.`map` = %i AND (' . implode(' OR ', $missing) . '))';
                $params = [...$params, (int) $mapId, ...$paths];
            }
        }
        if ($create === []) {
            return ['(' . $present . ' AND ' . $undecided . ')', [EntryState::Approved->value]];
        }
        $creates = count($create) === 1 ? $create[0] : '(' . implode(' OR ', $create) . ')';
        return [
            '(' . $present . ' AND (' . $undecided . ' OR (COALESCE(' . $alias . ".`action`, '') = %s AND " . $creates . ')))',
            [EntryState::Approved->value, EntryAction::Create->value, ...$params],
        ];
    }
}
