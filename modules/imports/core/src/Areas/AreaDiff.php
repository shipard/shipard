<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\PendingEntries;

/**
 * Plán převodu oblasti (#185 D68, D70, D72, task U4): co by Převést udělalo
 * s oblastí ve způsobu „ze zdroje“. Čistý výpočet nad položkami mapy
 * a řádky cílové tabulky — nic nečte ani nezapisuje ({@see AreaDiffReader}).
 *
 * Řádek cíle se s položkou páruje **podle původu** (`source_kind` =
 * `import.<druh zdroje>`, `source_ref` = klíč položky), nikdy podle
 * přirozeného klíče: řádek bez původu patří lidem (D71) a převodník ho
 * nemění — schválené „založit“ na jeho klíč je konflikt.
 *
 * **Oblast páruje jen řádky s původem z vlastní mapy** (D79): řádek, jehož
 * `source_ref` není klíčem žádné položky mapy (ani položky mimo snímek),
 * oblasti nepatří — založila ho jiná oblast nad stejnou tabulkou. Oblast
 * ho nearchivuje; drží-li klíč jejího „založit“, je to konflikt.
 *
 * Řádek s původem v koši se bere jako archivovaný: jeho klíč dál drží
 * unikátní index, takže se obnovuje, nezakládá znovu.
 *
 * **Závislé záznamy** (etapa 3b): u nadřazeného záznamu, který se zakládá,
 * aktualizuje, obnovuje nebo je beze změny, se jeho řádky v závislých
 * tabulkách oblasti srovnají s řádky od konektoru — opět podle původu
 * (`source_ref` = klíč závislého řádku). Řádek, který zdroj už nedodává,
 * a schválené „založit“, které konektor zablokoval, jsou nálezy: Převést je
 * nevyřeší a plán s nimi není vyrovnaný.
 *
 * **Oblast se stromem** (D123): sloupec stromu smí nést čekající odkaz
 * ({@see PendingReference}) na položku vlastní mapy, která se teprve
 * založí. Po spočítání skupin se čekající odkazy dořeší — opakovaně, dokud
 * se něco mění, takže nález projde celým podstromem:
 *
 * | Nadřazená položka | Podřízená položka |
 * |---|---|
 * | `create` | čeká dál; id dosadí až zápis. U řádku, který v cíli je, je čekající odkaz vždy změna |
 * | `restore` (i `update` / `unchanged`) | id řádku nadřazené položky — dál běžná hodnota |
 * | `unresolved`, `blocked`, `conflict` | `unresolved` s důvodem `parentNotCreated` |
 * | řetěz se vrací do sebe (i položka sama sobě) | `unresolved` s důvodem `cycle` |
 *
 * Nevyřešená položka se nezapisuje a její závislé řádky také ne; řádek,
 * který už v cíli je, zůstává, jak je (D103).
 *
 * **Záznam držený v archivu** (D142): položka s příznakem `create_archived`
 * — zdroj hodnotu vede v archivu — má cílový stav archiv, ne V pořádku:
 *
 * | Řádek s původem položky | Skupina |
 * |---|---|
 * | není | `create` — Převést ho založí V pořádku a hned přesune do archivu |
 * | v archivu | `update` / `unchanged` (**ne** `restore`) |
 * | živý | `archive` — i se změnami hodnot |
 * | v koši | `restore` — zpět do archivu |
 *
 * Bez příznaku beze změny: archivovaný řádek i řádek v koši se obnovuje.
 *
 * **Odkaz, který smí zůstat prázdný** (#225 D7, `emptyReferences` oblasti;
 * značky položce dává {@see ValueReferences::resolve()}): sloupec odkazu
 * bez rozhodnutí v hodnotách není ({@see SOFT_EMPTY}) — nový řádek ho má
 * prázdný a u existujícího se neporovnává. Vyřešený odkaz
 * ({@see FILL_ONLY}) se zapíše při založení a do řádku, kde je sloupec
 * prázdný; hodnotu, která v řádku už je, plán nemění — mohl ji doplnit
 * člověk. Kolik takových hodnot cíl drží navíc proti rozhodnutím, říká
 * {@see keptValues()}. Závislý řádek bez odkazu ({@see SKIPPED_CHILDREN})
 * se nezakládá a ten, který v cíli je, není „zmizelý“; počet říká
 * {@see skippedChildren()}.
 */
final readonly class AreaDiff
{
    /** Značka položky: sloupce, jejichž odkaz smí zůstat prázdný a rozhodnutý není (sloupec → true). */
    public const SOFT_EMPTY = '_soft_empty';
    /** Značka položky: sloupce s vyřešeným odkazem, který se zapisuje jen do prázdného sloupce (sloupec → true). */
    public const FILL_ONLY = '_fill_only';
    /** Značka položky: závislé řádky vypuštěné kvůli odkazu, který smí zůstat prázdný (tabulka → klíč → true). */
    public const SKIPPED_CHILDREN = '_skipped_children';

    /** @var array<string, list<AreaDiffItem>> skupina → položky plánu */
    private array $items;

    /**
     * @param list<AreaDiffItem> $items
     * @param int $skippedChildren závislé řádky schválených „založit“, které
     *        se nezapisují, protože jejich odkaz smí zůstat prázdný
     * @param int $keptValues hodnoty řádků cíle, které plán nechává být,
     *        ač rozhodnutí map říkají jinou nebo žádnou (ručně doplněné)
     */
    public function __construct(array $items, private int $skippedChildren = 0, private int $keptValues = 0)
    {
        $grouped = [];
        foreach ($items as $item) {
            $grouped[$item->group->value][] = $item;
        }
        $this->items = $grouped;
    }

    /**
     * @param list<array<string, mixed>> $entries položky mapy (`create_values` jako pole)
     * @param list<array<string, mixed>> $targetRows řádky cíle: s původem
     *        z položek mapy a řádky, které drží klíč některého „založit“
     * @param string $lineageKind `import.<druh zdroje>`
     * @param string $keyColumn sloupec přirozeného klíče cílové tabulky
     * @param string|null $stateColumn sloupec stavu řádku; `null` = tabulka stavy nemá
     * @param list<int> $archivedStates stavy, ve kterých je řádek archivovaný nebo v koši
     * @param list<PlanChild> $children závislé tabulky oblasti (etapa 3b)
     * @param array<string, list<array<string, mixed>>> $childRows závislá
     *        tabulka → její řádky v cíli pod řádky oblasti; páruje se jen
     *        řádek s původem druhu zdroje, ostatní patří lidem
     * @param array<string, array{values?: list<UnresolvedReference>, children?: array<string, array<string, list<UnresolvedReference>>>}> $unresolved
     *        odkazy v hodnotách, které nejdou vyřešit na záznam cíle
     *        ({@see ValueReferences}) — podle klíče položky; závislé řádky
     *        podle tabulky a klíče řádku. Položka ani závislý řádek
     *        s nevyřešeným odkazem se nezapisují (D103).
     * @param string|null $treeColumn sloupec stromu oblasti (D123); řádky
     *        cíle ho pak musí nést
     * @param list<int> $trashStates stavy koše — podmnožina `$archivedStates`;
     *        rozlišuje je jen položka držená v archivu (D142)
     * @param array<string, array{column: string, states: list<int>}> $childTrash
     *        závislá tabulka se stavy → sloupec stavu a stavy koše. Závislý
     *        řádek v koši, který zdroj už nedodává, **není nález** — člověk
     *        ho smazal; řádek v koši, který zdroj dodává, se páruje dál
     *        (nezakládá se znovu). Tabulka bez záznamu koš nemá.
     */
    public static function compute(
        array $entries,
        array $targetRows,
        string $lineageKind,
        string $keyColumn,
        ?string $stateColumn = null,
        array $archivedStates = [],
        array $children = [],
        array $childRows = [],
        array $unresolved = [],
        ?string $treeColumn = null,
        array $trashStates = [],
        array $childTrash = [],
    ): self {
        $childIndex = self::childIndex($children, $childRows, $lineageKind);
        $archived = static fn (array $row): bool => $stateColumn !== null
            && in_array((int) ($row[$stateColumn] ?? 0), $archivedStates, true);
        $trashed = static fn (array $row): bool => $stateColumn !== null
            && in_array((int) ($row[$stateColumn] ?? 0), $trashStates, true);
        $state = static fn (array $row): ?int => $stateColumn === null ? null : (int) ($row[$stateColumn] ?? 0);

        // Oblasti patří jen řádky s původem, jehož klíč je položkou její mapy
        // (D79) — nad stejnou tabulkou smí být víc oblastí a řádek jiné
        // oblasti je pro tuhle jen držitel přirozeného klíče.
        $mine = [];
        foreach ($entries as $entry) {
            $mine[(string) $entry['source_key']] = true;
        }

        // Řádky převodníku podle klíče položky a všechny řádky podle přirozeného klíče.
        $owned = [];
        $byKey = [];
        foreach ($targetRows as $row) {
            $ours = (string) ($row[RecordLineage::KIND_COLUMN] ?? '') === $lineageKind
                && isset($mine[(string) ($row[RecordLineage::REF_COLUMN] ?? '')]);
            if ($ours) {
                $ref = (string) $row[RecordLineage::REF_COLUMN];
                // Víc řádků téže položky být nemá — přednost má živý.
                if (!isset($owned[$ref]) || ($archived($owned[$ref]) && !$archived($row))) {
                    $owned[$ref] = $row;
                }
            }
            $byKey[self::keyOf($row[$keyColumn] ?? null)][] = $row;
        }

        $items = [];
        $skippedChildren = 0;
        $keptValues = 0;
        // Položky se schváleným „založit“: klíč položky → řádek oblasti a pod ním závislé řádky.
        $chunks = [];
        $wanted = [];
        $known = [];
        $creating = [];
        foreach ($entries as $entry) {
            $sourceKey = (string) $entry['source_key'];
            $known[$sourceKey] = $entry;
            $label = (string) ($entry['source_label'] ?? '') ?: $sourceKey;
            $entryId = isset($entry['id']) ? (int) $entry['id'] : null;
            $present = !empty($entry['present']);
            $approved = (string) ($entry['state'] ?? '') === EntryState::Approved->value;

            // Plán se počítá tam, kde „založit“ platí — čeká jen položka bez rozhodnutí.
            if (PendingEntries::isPending($entry, true)) {
                $items[] = new AreaDiffItem(AreaDiffGroup::ToDecide, $sourceKey, $label, $entryId);
            }
            // Schválené „zmapovat“ na cíl, který v cílové tabulce není (#195
            // D151): nález — Převést ho nevyřeší, položka se rozhoduje znovu.
            // Příznak `target_missing` dává čtečka v dotazu na položky; položka
            // mimo snímek se nepřevádí a nález nedává.
            if ($present && $approved && (string) ($entry['action'] ?? '') === EntryAction::Map->value) {
                if (!empty($entry['target_missing'])) {
                    $ref = (string) ($entry['target_ref'] ?? '');
                    $items[] = new AreaDiffItem(
                        AreaDiffGroup::TargetMissing,
                        $sourceKey,
                        $label,
                        $entryId,
                        key: str_starts_with($ref, '@') && strlen($ref) > 1 ? substr($ref, 1) : null,
                    );
                }
                continue;
            }
            if (!$present || !$approved || (string) ($entry['action'] ?? '') !== EntryAction::Create->value) {
                continue;
            }
            $wanted[$sourceKey] = true;

            $values = is_array($entry['create_values'] ?? null) ? $entry['create_values'] : [];
            $key = self::keyOf($values[$keyColumn] ?? null);
            $row = $owned[$sourceKey] ?? null;
            $blocked = trim((string) ($entry['create_blocked'] ?? ''));
            if ($blocked !== '') {
                // Konektor říká, že hodnotu založit nejde — řádek, který už
                // v cíli je, zůstává, jak je.
                $chunks[$sourceKey] = [new AreaDiffItem(
                    AreaDiffGroup::Blocked,
                    $sourceKey,
                    $label,
                    $entryId,
                    $row === null ? null : (int) $row['id'],
                    reason: $blocked,
                )];
                continue;
            }
            $open = $unresolved[$sourceKey] ?? [];
            if (($open['values'] ?? []) !== []) {
                // Odkaz bez záznamu v cíli: řádek se nezakládá a ten, který
                // už v cíli je, zůstává, jak je — ani jeho závislé řádky.
                $chunks[$sourceKey] = [new AreaDiffItem(
                    AreaDiffGroup::Unresolved,
                    $sourceKey,
                    $label,
                    $entryId,
                    $row === null ? null : (int) $row['id'],
                    $key === '' ? null : $key,
                    unresolved: array_values($open['values']),
                )];
                continue;
            }
            $openChildren = is_array($open['children'] ?? null) ? $open['children'] : [];
            $missing = is_array($entry[PendingEntries::INPUT_MISSING] ?? null) ? $entry[PendingEntries::INPUT_MISSING] : [];
            if ($missing !== []) {
                // Bez povinného vstupu založení (D127) se nezakládá; řádek,
                // který už v cíli je, zůstává, jak je. Položka čeká na rozhodnutí.
                $chunks[$sourceKey] = [new AreaDiffItem(
                    AreaDiffGroup::Conflict,
                    $sourceKey,
                    $label,
                    $entryId,
                    $row === null ? null : (int) $row['id'],
                    $key === '' ? null : $key,
                    array_fill_keys(array_map('strval', $missing), null),
                    reason: AreaDiffItem::REASON_INPUT_MISSING,
                )];
                continue;
            }
            if ($key === '') {
                $chunks[$sourceKey] = [new AreaDiffItem(
                    AreaDiffGroup::Conflict,
                    $sourceKey,
                    $label,
                    $entryId,
                    $row === null ? null : (int) $row['id'],
                    reason: AreaDiffItem::REASON_NO_VALUES,
                )];
                continue;
            }

            if ($row === null) {
                $taken = $byKey[$key][0] ?? null;
                // Klíč drží cizí řádek, nebo ho v tomtéž běhu zakládá jiná položka.
                if ($taken !== null || isset($creating[$key])) {
                    $chunks[$sourceKey] = [new AreaDiffItem(
                        AreaDiffGroup::Conflict,
                        $sourceKey,
                        $label,
                        $entryId,
                        $taken === null ? null : (int) $taken['id'],
                        $key,
                        reason: AreaDiffItem::REASON_KEY_TAKEN,
                        targetState: $taken === null ? null : $state($taken),
                    )];
                    continue;
                }
                $creating[$key] = true;
                $skippedChildren += self::skippedOf($entry);
                $chunks[$sourceKey] = [
                    self::rowItem($entry, null, $values, $keyColumn, $treeColumn, $archived, $state, $trashed),
                    ...self::childItems($entry, $sourceKey, $label, $entryId, null, $key, $children, $childIndex, $openChildren, $childTrash),
                ];
                continue;
            }

            $targetId = (int) $row['id'];
            if (self::keyOf($row[$keyColumn] ?? null) !== $key) {
                // Přirozený klíč převodník nikdy nepřepisuje.
                $chunks[$sourceKey] = [new AreaDiffItem(
                    AreaDiffGroup::Conflict,
                    $sourceKey,
                    $label,
                    $entryId,
                    $targetId,
                    $key,
                    reason: AreaDiffItem::REASON_KEY_CHANGED,
                    targetState: $state($row),
                )];
                continue;
            }

            // Odkaz, který smí zůstat prázdný (#225 D7): hodnotu, kterou řádek
            // už má, plán nemění ani neporovnává.
            [$values, $kept] = self::withoutFilled($values, $entry, $row);
            $keptValues += $kept;
            $skippedChildren += self::skippedOf($entry);
            $chunks[$sourceKey] = [
                self::rowItem($entry, $row, $values, $keyColumn, $treeColumn, $archived, $state, $trashed),
                ...self::childItems($entry, $sourceKey, $label, $entryId, $targetId, $key, $children, $childIndex, $openChildren, $childTrash),
            ];
        }
        if ($treeColumn !== null) {
            $chunks = self::settleTree($chunks, $known, $owned, $keyColumn, $treeColumn, $archived, $state, $trashed);
        }
        foreach ($chunks as $chunk) {
            array_push($items, ...$chunk);
        }

        // Řádky převodníku, které už rozhodnutí nechce.
        foreach ($owned as $ref => $row) {
            if (isset($wanted[$ref]) || $archived($row)) {
                continue;
            }
            $key = self::keyOf($row[$keyColumn] ?? null);
            $entry = $known[$ref] ?? null;
            $items[] = new AreaDiffItem(
                AreaDiffGroup::Archive,
                (string) $ref,
                (string) ($entry['source_label'] ?? '') ?: $key,
                isset($entry['id']) ? (int) $entry['id'] : null,
                (int) $row['id'],
                $key,
                targetState: $state($row),
                // Archivace jde od listů — rozhoduje uložený nadřazený řádek.
                treeParent: self::treeParent($treeColumn, [], $row),
            );
        }

        return new self($items, $skippedChildren, $keptValues);
    }

    /**
     * Hodnoty položky bez sloupců, které řádek cíle už má vyplněné a jejichž
     * odkaz smí zůstat prázdný (#225 D7), a počet hodnot, které tak cíl drží
     * jinak, než říkají rozhodnutí: vyplněný sloupec bez rozhodnutého odkazu
     * a vyplněný sloupec s jinou hodnotou, než na jakou se odkaz vyřešil.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $row
     * @return array{0: array<string, mixed>, 1: int}
     */
    private static function withoutFilled(array $values, array $entry, array $row): array
    {
        $kept = 0;
        $filled = static fn (string $column): bool => array_key_exists($column, $row) && !in_array(self::normalize($row[$column]), [null, 0, '0'], true);
        foreach (array_keys(is_array($entry[self::SOFT_EMPTY] ?? null) ? $entry[self::SOFT_EMPTY] : []) as $column) {
            if ($filled((string) $column)) {
                $kept++;
            }
        }
        foreach (array_keys(is_array($entry[self::FILL_ONLY] ?? null) ? $entry[self::FILL_ONLY] : []) as $column) {
            $column = (string) $column;
            if (!array_key_exists($column, $values) || !$filled($column)) {
                continue;
            }
            if (!self::same($values[$column], $row[$column])) {
                $kept++;
            }
            unset($values[$column]);
        }
        return [$values, $kept];
    }

    /** @param array<string, mixed> $entry */
    private static function skippedOf(array $entry): int
    {
        $count = 0;
        foreach (is_array($entry[self::SKIPPED_CHILDREN] ?? null) ? $entry[self::SKIPPED_CHILDREN] : [] as $keys) {
            $count += is_array($keys) ? count($keys) : 0;
        }
        return $count;
    }

    /** Závislé řádky, které se nezapisují, protože jejich odkaz smí zůstat prázdný (#225 D7). */
    public function skippedChildren(): int
    {
        return $this->skippedChildren;
    }

    /** Hodnoty, které cíl drží jinak, než říkají rozhodnutí map, a plán je nechává být (#225 D7). */
    public function keptValues(): int
    {
        return $this->keptValues;
    }

    /**
     * Řádek oblasti položky se schváleným „založit“, kterému nic nebrání:
     * bez řádku v cíli „založit“, jinak obnovit / aktualizovat / beze změny.
     * Položka držená v archivu (D142) má cíl v archivu — tabulka v hlavičce
     * třídy.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed>|null $row řádek cíle s původem položky
     * @param array<string, mixed> $values hodnoty konektoru (s vyřešenými odkazy)
     * @param \Closure(array<string, mixed>): bool $archived
     * @param \Closure(array<string, mixed>): ?int $state
     * @param \Closure(array<string, mixed>): bool $trashed
     */
    private static function rowItem(
        array $entry,
        ?array $row,
        array $values,
        string $keyColumn,
        ?string $treeColumn,
        \Closure $archived,
        \Closure $state,
        \Closure $trashed,
    ): AreaDiffItem {
        $sourceKey = (string) $entry['source_key'];
        $label = (string) ($entry['source_label'] ?? '') ?: $sourceKey;
        $entryId = isset($entry['id']) ? (int) $entry['id'] : null;
        $key = self::keyOf($values[$keyColumn] ?? null);
        $treeParent = self::treeParent($treeColumn, $values, $row);
        // Zdroj vede hodnotu v archivu (D142) — tam ji drží i převod.
        $hold = !empty($entry['create_archived']);
        if ($row === null) {
            return new AreaDiffItem(AreaDiffGroup::Create, $sourceKey, $label, $entryId, null, $key, $values, treeParent: $treeParent, archived: $hold);
        }
        $changes = self::changes($values, $row, $keyColumn);
        $group = match (true) {
            $hold && $trashed($row) => AreaDiffGroup::Restore,
            $hold && !$archived($row) => AreaDiffGroup::Archive,
            !$hold && $archived($row) => AreaDiffGroup::Restore,
            $changes !== [] => AreaDiffGroup::Update,
            default => AreaDiffGroup::Unchanged,
        };
        return new AreaDiffItem($group, $sourceKey, $label, $entryId, (int) $row['id'], $key, $changes, targetState: $state($row), treeParent: $treeParent, archived: $hold);
    }

    /**
     * Nadřazený řádek položky ve stromu: chtěný podle hodnot konektoru,
     * bez hodnoty ten uložený.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed>|null $row
     */
    private static function treeParent(?string $treeColumn, array $values, ?array $row): int|PendingReference|null
    {
        if ($treeColumn === null) {
            return null;
        }
        $value = array_key_exists($treeColumn, $values) ? $values[$treeColumn] : ($row[$treeColumn] ?? null);
        if ($value instanceof PendingReference) {
            return $value;
        }
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Dořešení čekajících odkazů oblasti se stromem (D123) — tabulka
     * v hlavičce třídy. Položka se rozhodne, až když je rozhodnutá její
     * nadřazená; co po ustálení zbude, čeká na sebe navzájem: položka na
     * cyklu je `cycle`, položka pod ním `parentNotCreated`.
     *
     * @param array<array-key, list<AreaDiffItem>> $chunks klíč položky → řádek oblasti a závislé řádky
     * @param array<array-key, array<string, mixed>> $known položky mapy podle klíče
     * @param array<array-key, array<string, mixed>> $owned řádky cíle podle klíče položky
     * @param \Closure(array<string, mixed>): bool $archived
     * @param \Closure(array<string, mixed>): ?int $state
     * @param \Closure(array<string, mixed>): bool $trashed
     * @return array<array-key, list<AreaDiffItem>>
     */
    private static function settleTree(
        array $chunks,
        array $known,
        array $owned,
        string $keyColumn,
        string $treeColumn,
        \Closure $archived,
        \Closure $state,
        \Closure $trashed,
    ): array {
        $waiting = [];
        foreach ($chunks as $sourceKey => $chunk) {
            if ($chunk[0]->treeParent instanceof PendingReference) {
                $waiting[$sourceKey] = $chunk[0]->treeParent;
            }
        }
        $refuse = static function (AreaDiffItem $item, PendingReference $pending, string $reason) use ($treeColumn): array {
            // Závislé řádky se s nevyřešenou položkou nezapisují — jdou pryč s ní.
            return [new AreaDiffItem(
                AreaDiffGroup::Unresolved,
                $item->sourceKey,
                $item->label,
                $item->entryId,
                $item->targetId,
                $item->key,
                unresolved: [new UnresolvedReference(
                    $treeColumn,
                    $pending->reference,
                    $reason,
                    $pending->table,
                    area: $pending->area,
                    label: $pending->label,
                )],
            )];
        };

        do {
            $settled = false;
            foreach ($waiting as $sourceKey => $pending) {
                if (isset($waiting[$pending->key])) {
                    // Nadřazená položka sama čeká na rozhodnutí.
                    continue;
                }
                $parent = $chunks[$pending->key][0] ?? null;
                if ($parent?->group === AreaDiffGroup::Create) {
                    // Čeká dál — id dosadí zápis, až nadřazený záznam založí.
                } elseif ($parent?->targetId !== null
                    // `Archive` je mezi položkami se „založit“ jen řádek držený v archivu (D142).
                    && in_array($parent->group, [AreaDiffGroup::Restore, AreaDiffGroup::Update, AreaDiffGroup::Unchanged, AreaDiffGroup::Archive], true)
                ) {
                    // Nadřazený řádek v cíli je (obnovuje se) — odkaz je běžná hodnota.
                    $entry = $known[$sourceKey];
                    $values = is_array($entry['create_values'] ?? null) ? $entry['create_values'] : [];
                    $values[$treeColumn] = $parent->targetId;
                    $chunks[$sourceKey][0] = self::rowItem($entry, $owned[$sourceKey] ?? null, $values, $keyColumn, $treeColumn, $archived, $state, $trashed);
                } else {
                    $chunks[$sourceKey] = $refuse($chunks[$sourceKey][0], $pending, UnresolvedReference::PARENT_NOT_CREATED);
                }
                unset($waiting[$sourceKey]);
                $settled = true;
            }
        } while ($settled && $waiting !== []);

        // Zbytek čeká sám na sebe: řetěz, který se k položce vrátí, je cyklus.
        foreach ($waiting as $sourceKey => $pending) {
            $at = $pending->key;
            $seen = [];
            while ((string) $at !== (string) $sourceKey && isset($waiting[$at]) && !isset($seen[$at])) {
                $seen[$at] = true;
                $at = $waiting[$at]->key;
            }
            $chunks[$sourceKey] = $refuse(
                $chunks[$sourceKey][0],
                $pending,
                (string) $at === (string) $sourceKey ? UnresolvedReference::CYCLE : UnresolvedReference::PARENT_NOT_CREATED,
            );
        }
        return $chunks;
    }

    /** @return list<AreaDiffItem> */
    public function items(AreaDiffGroup $group): array
    {
        return $this->items[$group->value] ?? [];
    }

    public function count(AreaDiffGroup $group): int
    {
        return count($this->items[$group->value] ?? []);
    }

    /** @return array<string, int> skupina → počet, všechny skupiny */
    public function counts(): array
    {
        $counts = [];
        foreach (AreaDiffGroup::cases() as $group) {
            $counts[$group->value] = $this->count($group);
        }
        return $counts;
    }

    /** Počet zápisů, které Převést udělá. */
    public function operations(): int
    {
        $count = 0;
        foreach (AreaDiffGroup::operations() as $group) {
            $count += $this->count($group);
        }
        return $count;
    }

    /** Počet nálezů, které Převést nevyřeší: konflikty, zmizelé závislé řádky, blokace, nevyřešené odkazy. */
    public function findings(): int
    {
        $count = 0;
        foreach (AreaDiffGroup::findings() as $group) {
            $count += $this->count($group);
        }
        return $count;
    }

    /**
     * **Konflikty kódu** položek mapy (#225 D12, D19): schválené „založit“,
     * jehož přirozený klíč drží jiný záznam. Jen ty řeší člověk akcí
     * Vyřešit konflikt u položky — počítají se bez ohledu na ostatní nálezy
     * plánu. Konflikt parametru oblasti `settings` sem nepatří.
     */
    public function keyConflicts(): int
    {
        return count($this->keyConflictItems());
    }

    /** @return list<AreaDiffItem> konflikty kódu ({@see keyConflicts()}) v pořadí plánu */
    public function keyConflictItems(): array
    {
        return array_values(array_filter(
            $this->items(AreaDiffGroup::Conflict),
            static fn (AreaDiffItem $item): bool => $item->reason === AreaDiffItem::REASON_KEY_TAKEN,
        ));
    }

    /**
     * Nálezy, které **nejdou převést** (#225 D19): Převést je nezmění,
     * Vyřešit konflikt je neumí a nejsou to položky bez cíle (ty se
     * rozhodují znovu, #195 D152) — blokace konektoru, nevyřešené odkazy,
     * zmizelé závislé řádky, konflikt jiného důvodu než držený kód
     * a konflikt parametru oblasti `settings`.
     */
    public function stuckFindings(): int
    {
        return $this->findings() - $this->keyConflicts() - $this->count(AreaDiffGroup::TargetMissing);
    }

    /**
     * Položky plánu, které nejdou převést ({@see stuckFindings()}), v pořadí skupin plánu.
     *
     * @return list<AreaDiffItem>
     */
    public function stuckItems(): array
    {
        $items = [];
        foreach (AreaDiffGroup::findings() as $group) {
            if ($group === AreaDiffGroup::TargetMissing) {
                continue;
            }
            foreach ($this->items($group) as $item) {
                if ($group !== AreaDiffGroup::Conflict || $item->reason !== AreaDiffItem::REASON_KEY_TAKEN) {
                    $items[] = $item;
                }
            }
        }
        return $items;
    }

    /** Je cíl srovnaný s rozhodnutími — není co zapsat ani co řešit? */
    public function isSettled(): bool
    {
        return $this->operations() === 0 && $this->findings() === 0;
    }

    /**
     * Závislé řádky po tabulkách: tabulka → skupina → počet (jen nenulové).
     *
     * @return array<string, array<string, int>>
     */
    public function childCounts(): array
    {
        $counts = [];
        foreach (AreaDiffGroup::children() as $group) {
            foreach ($this->items($group) as $item) {
                $table = (string) $item->childTable;
                $counts[$table][$group->value] = ($counts[$table][$group->value] ?? 0) + 1;
            }
        }
        return $counts;
    }

    /**
     * Řádky závislých tabulek, které patří převodníku: tabulka → id
     * nadřazeného řádku → klíč řádku ve zdroji → řádek.
     *
     * @param list<PlanChild> $children
     * @param array<string, list<array<string, mixed>>> $childRows
     * @return array<string, array<int, array<string, array<string, mixed>>>>
     */
    private static function childIndex(array $children, array $childRows, string $lineageKind): array
    {
        $index = [];
        foreach ($children as $child) {
            foreach ($childRows[$child->table] ?? [] as $row) {
                $ref = (string) ($row[RecordLineage::REF_COLUMN] ?? '');
                // Řádek bez původu (ručně doplněný) převod ignoruje.
                if ((string) ($row[RecordLineage::KIND_COLUMN] ?? '') !== $lineageKind || $ref === '') {
                    continue;
                }
                $index[$child->table][(int) ($row[$child->foreignKey] ?? 0)][$ref] ??= $row;
            }
        }
        return $index;
    }

    /**
     * Závislé řádky jednoho nadřazeného záznamu: co založit, co se liší
     * a co pod ním zdroj už nedodává. Řádek se stejným klíčem pod jiným
     * nadřazeným záznamem se nepáruje.
     *
     * @param array<string, mixed> $entry položka mapy (`create_children` jako pole)
     * @param int|null $parentId řádek oblasti v cíli; `null` = teprve se zakládá
     * @param list<PlanChild> $children
     * @param array<string, array<int, array<string, array<string, mixed>>>> $childIndex
     * @param array<string, array<string, list<UnresolvedReference>>> $unresolved
     *        nevyřešené odkazy závislých řádků položky: tabulka → klíč řádku
     * @param array<string, array{column: string, states: list<int>}> $childTrash
     *        koš závislých tabulek — viz {@see compute()}
     * @return list<AreaDiffItem>
     */
    private static function childItems(
        array $entry,
        string $sourceKey,
        string $label,
        ?int $entryId,
        ?int $parentId,
        string $key,
        array $children,
        array $childIndex,
        array $unresolved = [],
        array $childTrash = [],
    ): array {
        $items = [];
        $wanted = is_array($entry['create_children'] ?? null) ? $entry['create_children'] : [];
        foreach ($children as $child) {
            $existing = $parentId === null ? [] : ($childIndex[$child->table][$parentId] ?? []);
            // Řádek vypuštěný kvůli odkazu, který smí zůstat prázdný, nezmizel (#225 D7).
            $seen = is_array($entry[self::SKIPPED_CHILDREN][$child->table] ?? null) ? $entry[self::SKIPPED_CHILDREN][$child->table] : [];
            foreach (is_array($wanted[$child->table] ?? null) ? $wanted[$child->table] : [] as $row) {
                $childKey = (string) ($row['key'] ?? '');
                $values = is_array($row['values'] ?? null) ? $row['values'] : [];
                if ($childKey === '') {
                    continue;
                }
                $seen[$childKey] = true;
                $current = $existing[$childKey] ?? null;
                $open = $unresolved[$child->table][$childKey] ?? [];
                if ($open !== []) {
                    // Řádek s odkazem bez záznamu v cíli se nezapisuje;
                    // ten, který už v cíli je, zůstává (a nezmizel).
                    $items[] = new AreaDiffItem(
                        AreaDiffGroup::ChildUnresolved,
                        $sourceKey,
                        $label,
                        $entryId,
                        $current === null ? null : (int) $current['id'],
                        $key,
                        childTable: $child->table,
                        childKey: $childKey,
                        parentId: $parentId,
                        unresolved: array_values($open),
                    );
                    continue;
                }
                if ($current === null) {
                    $items[] = new AreaDiffItem(
                        AreaDiffGroup::ChildCreate,
                        $sourceKey,
                        $label,
                        $entryId,
                        null,
                        $key,
                        $values,
                        childTable: $child->table,
                        childKey: $childKey,
                        parentId: $parentId,
                    );
                    continue;
                }
                $changes = self::changes($values, $current, $child->foreignKey);
                if ($changes !== []) {
                    $items[] = new AreaDiffItem(
                        AreaDiffGroup::ChildUpdate,
                        $sourceKey,
                        $label,
                        $entryId,
                        (int) $current['id'],
                        $key,
                        $changes,
                        childTable: $child->table,
                        childKey: $childKey,
                        parentId: $parentId,
                    );
                }
            }
            $trash = $childTrash[$child->table] ?? null;
            foreach ($existing as $childKey => $current) {
                if (isset($seen[$childKey])) {
                    continue;
                }
                // Řádek, který člověk dal do koše, už nezmizel — je smazaný.
                if ($trash !== null && in_array((int) ($current[$trash['column']] ?? 0), $trash['states'], true)) {
                    continue;
                }
                $items[] = new AreaDiffItem(
                    AreaDiffGroup::ChildGone,
                    $sourceKey,
                    $label,
                    $entryId,
                    (int) $current['id'],
                    $key,
                    childTable: $child->table,
                    childKey: (string) $childKey,
                    parentId: $parentId,
                );
            }
        }
        return $items;
    }

    /**
     * Sloupce z hodnot konektoru, ve kterých se řádek liší — mimo přirozený
     * klíč a sloupce, které řádek nemá.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $row
     * @return array<string, mixed> sloupec → hodnota konektoru
     */
    public static function changes(array $values, array $row, string $keyColumn): array
    {
        $changes = [];
        foreach ($values as $column => $value) {
            if ($column === $keyColumn || $column === 'id' || !array_key_exists($column, $row)) {
                continue;
            }
            // Čekající odkaz (D123) je vždy změna — id nadřazeného řádku ještě není.
            if ($value instanceof PendingReference || !self::same($value, $row[$column])) {
                $changes[$column] = $value;
            }
        }
        return $changes;
    }

    /**
     * Volné porovnání hodnoty konektoru s uloženou: prázdný text je `null`,
     * okrajové mezery se nepočítají, číslo se porovnává jako číslo (jen
     * když je aspoň jedna strana číselného typu — kód `0100` není `100`),
     * datum podle tvaru hodnoty konektoru.
     */
    public static function same(mixed $wanted, mixed $stored): bool
    {
        $wanted = self::normalize($wanted);
        if ($stored instanceof \DateTimeInterface) {
            $stored = $stored->format(is_string($wanted) && strlen($wanted) <= 10 ? 'Y-m-d' : 'Y-m-d H:i:s');
        }
        $stored = self::normalize($stored);
        if ($wanted === null || $stored === null) {
            return $wanted === $stored;
        }
        if ((is_int($wanted) || is_float($wanted) || is_int($stored) || is_float($stored)) && is_numeric($wanted) && is_numeric($stored)) {
            return abs((float) $wanted - (float) $stored) < 1e-9;
        }
        return (string) $wanted === (string) $stored;
    }

    private static function normalize(mixed $value): int|float|string|null
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value === null || is_array($value)) {
            return $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    private static function keyOf(mixed $value): string
    {
        return $value === null ? '' : trim((string) $value);
    }
}
