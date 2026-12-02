<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;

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
 * Řádek s původem v koši se bere jako archivovaný: jeho klíč dál drží
 * unikátní index, takže se obnovuje, nezakládá znovu.
 */
final readonly class AreaDiff
{
    /** @var array<string, list<AreaDiffItem>> skupina → položky plánu */
    private array $items;

    /** @param list<AreaDiffItem> $items */
    public function __construct(array $items)
    {
        $grouped = [];
        foreach ($items as $item) {
            $grouped[$item->group->value][] = $item;
        }
        $this->items = $grouped;
    }

    /**
     * @param list<array<string, mixed>> $entries položky mapy (`create_values` jako pole)
     * @param list<array<string, mixed>> $targetRows řádky cíle: s původem druhu
     *        zdroje a řádky, které drží klíč některého „založit“
     * @param string $lineageKind `import.<druh zdroje>`
     * @param string $keyColumn sloupec přirozeného klíče cílové tabulky
     * @param string|null $stateColumn sloupec stavu řádku; `null` = tabulka stavy nemá
     * @param list<int> $archivedStates stavy, ve kterých je řádek archivovaný nebo v koši
     */
    public static function compute(
        array $entries,
        array $targetRows,
        string $lineageKind,
        string $keyColumn,
        ?string $stateColumn = null,
        array $archivedStates = [],
    ): self {
        $archived = static fn (array $row): bool => $stateColumn !== null
            && in_array((int) ($row[$stateColumn] ?? 0), $archivedStates, true);
        $state = static fn (array $row): ?int => $stateColumn === null ? null : (int) ($row[$stateColumn] ?? 0);

        // Řádky převodníku podle klíče položky a všechny řádky podle přirozeného klíče.
        $owned = [];
        $byKey = [];
        foreach ($targetRows as $row) {
            $ours = (string) ($row[RecordLineage::KIND_COLUMN] ?? '') === $lineageKind
                && (string) ($row[RecordLineage::REF_COLUMN] ?? '') !== '';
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

            if ($present && !$approved) {
                $items[] = new AreaDiffItem(AreaDiffGroup::ToDecide, $sourceKey, $label, $entryId);
            }
            if (!$present || !$approved || (string) ($entry['action'] ?? '') !== EntryAction::Create->value) {
                continue;
            }
            $wanted[$sourceKey] = true;

            $values = is_array($entry['create_values'] ?? null) ? $entry['create_values'] : [];
            $key = self::keyOf($values[$keyColumn] ?? null);
            $row = $owned[$sourceKey] ?? null;
            if ($key === '') {
                $items[] = new AreaDiffItem(
                    AreaDiffGroup::Conflict,
                    $sourceKey,
                    $label,
                    $entryId,
                    $row === null ? null : (int) $row['id'],
                    reason: AreaDiffItem::REASON_NO_VALUES,
                );
                continue;
            }

            if ($row === null) {
                $taken = $byKey[$key][0] ?? null;
                // Klíč drží cizí řádek, nebo ho v tomtéž běhu zakládá jiná položka.
                if ($taken !== null || isset($creating[$key])) {
                    $items[] = new AreaDiffItem(
                        AreaDiffGroup::Conflict,
                        $sourceKey,
                        $label,
                        $entryId,
                        $taken === null ? null : (int) $taken['id'],
                        $key,
                        reason: AreaDiffItem::REASON_KEY_TAKEN,
                        targetState: $taken === null ? null : $state($taken),
                    );
                    continue;
                }
                $creating[$key] = true;
                $items[] = new AreaDiffItem(AreaDiffGroup::Create, $sourceKey, $label, $entryId, null, $key, $values);
                continue;
            }

            $targetId = (int) $row['id'];
            if (self::keyOf($row[$keyColumn] ?? null) !== $key) {
                // Přirozený klíč převodník nikdy nepřepisuje.
                $items[] = new AreaDiffItem(
                    AreaDiffGroup::Conflict,
                    $sourceKey,
                    $label,
                    $entryId,
                    $targetId,
                    $key,
                    reason: AreaDiffItem::REASON_KEY_CHANGED,
                    targetState: $state($row),
                );
                continue;
            }

            $changes = self::changes($values, $row, $keyColumn);
            $group = match (true) {
                $archived($row) => AreaDiffGroup::Restore,
                $changes !== [] => AreaDiffGroup::Update,
                default => AreaDiffGroup::Unchanged,
            };
            $items[] = new AreaDiffItem($group, $sourceKey, $label, $entryId, $targetId, $key, $changes, targetState: $state($row));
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
            );
        }

        return new self($items);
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

    /** Je cíl srovnaný s rozhodnutími — není co zapsat ani co řešit? */
    public function isSettled(): bool
    {
        return $this->operations() === 0 && $this->count(AreaDiffGroup::Conflict) === 0;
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
            if (!self::same($value, $row[$column])) {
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
