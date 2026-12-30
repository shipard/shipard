<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Záložky seznamu Položky map (#225 D10) — **jediné místo**, které říká,
 * do které záložky položka patří. Jednou jako predikát nad řádkem
 * ({@see of()}) a jednou jako podmínka dotazu ({@see condition()}), ze
 * které seznam bere řádky záložky i její počet ({@see countsSql()})
 * a odkaz odjinud záložku položky ({@see tabSql()}).
 * Každá položka je právě v jedné záložce:
 *
 * | Záložka | Co v ní je |
 * |---|---|
 * | Konflikty | položky, kterým plán převodu mapy hlásí konflikt |
 * | S návrhem | nabízené bez rozhodnutí, které návrh mají (i „nepřevádět“) |
 * | K výběru | nabízené bez rozhodnutí a bez návrhu, a schválené „založit“, které neplatí |
 * | Vybrané | schválené „zmapovat“ a „založit“ |
 * | Nepřevádí se | schválené „nepřevádět“ |
 * | Ostatní | bez rozhodnutí a převod je nepotřebuje (`need = 0`), a co ve snímku není |
 *
 * Pořadí pravidel: konflikt → mimo snímek → bez platného rozhodnutí
 * ({@see PendingEntries::isOpen()}) podle potřeby a návrhu → platné
 * rozhodnutí podle akce. **Platné rozhodnutí je vidět jako rozhodnutí
 * i s `need = 0`** — převod ho provede bez ohledu na potřebu
 * ({@see NeededEntries}).
 *
 * Konflikt tu není pravidlo: říká ho plán převodu mapy
 * ({@see KeyConflicts::ofMap()}) a sem přichází jako seznam id — jen
 * s jednou zvolenou mapou, jinak prázdný.
 */
final class EntryTabs
{
    public const string CONFLICTS = 'conflicts';
    public const string PROPOSED = 'proposed';
    public const string TO_CHOOSE = 'toChoose';
    public const string CHOSEN = 'chosen';
    public const string SKIPPED = 'skipped';
    public const string OTHER = 'other';

    /** Záložky zleva doprava — seznam se otevírá na první neprázdné. */
    public const array ORDER = [self::CONFLICTS, self::PROPOSED, self::TO_CHOOSE, self::CHOSEN, self::SKIPPED, self::OTHER];

    /**
     * Záložka položky.
     *
     * @param array<string, mixed> $row řádek položky (`present`, `need`,
     *        `state`, `action` a příznak {@see PendingEntries::INPUT_MISSING})
     * @param bool $allowsCreate smí mít položka v oblasti své mapy schválené „založit“
     * @param bool $conflict hlásí položce plán převodu konflikt
     */
    public static function of(array $row, bool $allowsCreate, bool $conflict): string
    {
        if ($conflict) {
            return self::CONFLICTS;
        }
        if ((int) ($row['present'] ?? 0) !== 1) {
            return self::OTHER;
        }
        if (PendingEntries::isOpen($row, $allowsCreate)) {
            if (NeededEntries::of($row) === NeededEntries::NONE) {
                return self::OTHER;
            }
            return (string) ($row['state'] ?? '') === EntryState::Proposed->value ? self::PROPOSED : self::TO_CHOOSE;
        }
        return (string) ($row['action'] ?? '') === EntryAction::Skip->value ? self::SKIPPED : self::CHOSEN;
    }

    /**
     * Podmínka dotazu záložky — totéž co {@see of()}.
     *
     * @param string $alias alias tabulky položek v dotazu
     * @param list<int> $conflictIds položky s konfliktem plánu převodu
     * @param list<int> $mapsWithoutCreate mapy oblastí, kde se z mapy
     *        nezakládá ({@see MapStore::mapsWithoutCreate()})
     * @param array<int, list<string>> $requiredInputs id mapy → sloupce
     *        povinných vstupů založení ({@see MapStore::requiredCreateInputs()})
     * @return array{0: string, 1: list<mixed>} podmínka pro Dibi a její parametry
     * @throws \InvalidArgumentException neznámá záložka
     */
    public static function condition(string $tab, string $alias, array $conflictIds, array $mapsWithoutCreate, array $requiredInputs = []): array
    {
        if (!in_array($tab, self::ORDER, true)) {
            throw new \InvalidArgumentException("Unknown tab of map entries: '{$tab}'");
        }
        $conflictIds = array_values(array_map('intval', $conflictIds));
        $id = $alias . '.`id`';
        if ($tab === self::CONFLICTS) {
            return $conflictIds === [] ? ['(1 = 0)', []] : ['(' . $id . ' IN %in)', [$conflictIds]];
        }
        [$notConflict, $notConflictParams] = $conflictIds === [] ? ['', []] : [$id . ' NOT IN %in AND ', [$conflictIds]];

        $present = $alias . '.`present` = 1';
        $need = $alias . '.`' . NeededEntries::COLUMN . '`';
        $state = $alias . '.`state`';
        $action = 'COALESCE(' . $alias . ".`action`, '')";
        [$open, $openParams] = PendingEntries::openCondition($alias, $mapsWithoutCreate, $requiredInputs);

        [$sql, $params] = match ($tab) {
            self::PROPOSED => [
                $open . ' AND ' . $need . ' <> %i AND ' . $state . ' = %s',
                [...$openParams, NeededEntries::NONE, EntryState::Proposed->value],
            ],
            self::TO_CHOOSE => [
                $open . ' AND ' . $need . ' <> %i AND ' . $state . ' <> %s',
                [...$openParams, NeededEntries::NONE, EntryState::Proposed->value],
            ],
            self::CHOSEN => [
                $present . ' AND NOT ' . $open . ' AND ' . $action . ' <> %s',
                [...$openParams, EntryAction::Skip->value],
            ],
            self::SKIPPED => [
                $present . ' AND NOT ' . $open . ' AND ' . $action . ' = %s',
                [...$openParams, EntryAction::Skip->value],
            ],
            default => [
                '(' . $alias . '.`present` <> 1 OR (' . $open . ' AND ' . $need . ' = %i))',
                [...$openParams, NeededEntries::NONE],
            ],
        };
        return ['(' . $notConflict . $sql . ')', [...$notConflictParams, ...$params]];
    }

    /**
     * Výraz dotazu se záložkou položky — `CASE` nad týmiž podmínkami jako
     * {@see condition()}, v pořadí {@see ORDER}. Je pro toho, kdo na položku
     * odkazuje odjinud a chce seznam otevřít na její záložce (#225 D24) —
     * jeden dotaz pro všechny odkazované položky, žádné druhé pravidlo.
     *
     * @param list<int> $conflictIds
     * @param list<int> $mapsWithoutCreate
     * @param array<int, list<string>> $requiredInputs
     * @return array{0: string, 1: list<mixed>} výraz pro Dibi a jeho parametry
     */
    public static function tabSql(string $alias, array $conflictIds, array $mapsWithoutCreate, array $requiredInputs = []): array
    {
        $cases = [];
        $params = [];
        foreach (self::ORDER as $tab) {
            [$sql, $args] = self::condition($tab, $alias, $conflictIds, $mapsWithoutCreate, $requiredInputs);
            $cases[] = 'WHEN ' . $sql . ' THEN %s';
            $params = [...$params, ...$args, $tab];
        }
        // Každá položka je právě v jedné záložce — `ELSE` je jen pojistka výrazu.
        return ['CASE ' . implode(' ', $cases) . ' ELSE %s END', [...$params, self::OTHER]];
    }

    /**
     * Sloupce dotazu s počty všech záložek — `SUM` nad týmiž podmínkami
     * jako {@see condition()}, jeden dotaz pro celý seznam.
     *
     * @param list<int> $conflictIds
     * @param list<int> $mapsWithoutCreate
     * @param array<int, list<string>> $requiredInputs
     * @return array{0: string, 1: list<mixed>} seznam sloupců `SUM(...) AS <záložka>` a parametry
     */
    public static function countsSql(string $alias, array $conflictIds, array $mapsWithoutCreate, array $requiredInputs = []): array
    {
        $columns = [];
        $params = [];
        foreach (self::ORDER as $tab) {
            [$sql, $args] = self::condition($tab, $alias, $conflictIds, $mapsWithoutCreate, $requiredInputs);
            $columns[] = 'COALESCE(SUM(CASE WHEN ' . $sql . ' THEN 1 ELSE 0 END), 0) AS `' . $tab . '`';
            $params = [...$params, ...$args];
        }
        return [implode(', ', $columns), $params];
    }
}
