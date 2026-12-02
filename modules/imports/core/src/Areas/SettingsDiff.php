<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Settings\LayerCParameterWriter;
use Shipard\Module\Imports\Core\Connector\SettingProposal;

/**
 * Plán převodu oblasti `settings` (#185 D73, task U5): co by Převést udělalo
 * s parametry zdroje dat. Čistý výpočet nad návrhy konektoru a současnými
 * hodnotami — nic nečte ani nezapisuje ({@see SettingsDiffReader}).
 *
 * Skupiny jsou tytéž jako u tabulkové oblasti ({@see diff()} vrací
 * {@see AreaDiff}), takže stav oblasti, počty i Převést vše fungují stejně.
 *
 * Způsob **„ze zdroje“**:
 *
 * | Parametr | Skupina |
 * |---|---|
 * | nerozhodnutý, zdroj navrhuje platnou hodnotu | `create` — nastavit |
 * | rozhodnutý a stejný jako návrh | `unchanged` |
 * | rozhodnutý a jiný než návrh | `conflict` — nepřepisuje se (D71) |
 * | rozhodnutý, zdroj nic nenavrhuje | `unchanged` |
 * | nerozhodnutý, zdroj nic nenavrhuje | `blocked` — chybí |
 * | návrh neprojde validací Nastavení | `blocked` s hláškou validace |
 *
 * Způsob **„ručně“** návrhy nečte: rozhodnutý parametr je `unchanged`,
 * nerozhodnutý `toDecide` — oblast plní člověk v Nastavení.
 */
final readonly class SettingsDiff
{
    /** @param list<SettingsDiffRow> $rows parametry v pořadí plánu */
    private function __construct(public array $rows)
    {
    }

    /**
     * Plán ve způsobu „ze zdroje“.
     *
     * @param list<string> $keys parametry oblasti v pořadí plánu
     * @param list<SettingProposal> $proposals návrhy konektoru (i pro jiné oblasti)
     * @param array<string, mixed> $current hodnoty ve zdroji dat; chybějící nebo `null` = nerozhodnuto
     */
    public static function fromSource(array $keys, array $proposals, array $current): self
    {
        $byKey = [];
        foreach ($proposals as $proposal) {
            $byKey[$proposal->key] ??= $proposal;
        }

        $rows = [];
        foreach ($keys as $key) {
            $stored = $current[$key] ?? null;
            $proposal = $byKey[$key] ?? null;
            if ($proposal === null) {
                $rows[] = $stored === null
                    ? new SettingsDiffRow($key, AreaDiffGroup::Blocked, finding: AreaDiffItem::REASON_SETTING_MISSING)
                    : new SettingsDiffRow($key, AreaDiffGroup::Unchanged, current: $stored);
                continue;
            }
            try {
                $value = LayerCParameterWriter::normalize($key, $proposal->value);
            } catch (\InvalidArgumentException $e) {
                $rows[] = new SettingsDiffRow(
                    $key,
                    AreaDiffGroup::Blocked,
                    proposed: true,
                    proposal: $proposal->value,
                    current: $stored,
                    reason: $proposal->reason,
                    finding: AreaDiffItem::REASON_SETTING_INVALID,
                    note: $e->getMessage(),
                );
                continue;
            }
            $group = match (true) {
                $stored === null => AreaDiffGroup::Create,
                self::same($key, $value, $stored) => AreaDiffGroup::Unchanged,
                default => AreaDiffGroup::Conflict,
            };
            $rows[] = new SettingsDiffRow(
                $key,
                $group,
                proposed: true,
                proposal: $proposal->value,
                value: $value,
                current: $stored,
                reason: $proposal->reason,
                finding: $group === AreaDiffGroup::Conflict ? AreaDiffItem::REASON_SETTING_DIFFERS : null,
            );
        }
        return new self($rows);
    }

    /**
     * Plán ve způsobu „ručně“ — bez návrhů zdroje.
     *
     * @param list<string> $keys parametry oblasti v pořadí plánu
     * @param array<string, mixed> $current hodnoty ve zdroji dat
     */
    public static function manual(array $keys, array $current): self
    {
        $rows = [];
        foreach ($keys as $key) {
            $stored = $current[$key] ?? null;
            $rows[] = new SettingsDiffRow($key, $stored === null ? AreaDiffGroup::ToDecide : AreaDiffGroup::Unchanged, current: $stored);
        }
        return new self($rows);
    }

    /**
     * Tentýž plán ve skupinách tabulkové oblasti: parametr je položka
     * s klíčem parametru, hodnota k zápisu je v `values`.
     */
    public function diff(): AreaDiff
    {
        $items = [];
        foreach ($this->rows as $row) {
            $items[] = new AreaDiffItem(
                $row->group,
                $row->key,
                $row->key,
                key: $row->key,
                values: $row->group === AreaDiffGroup::Create ? [$row->key => $row->value] : [],
                reason: $row->finding,
            );
        }
        return new AreaDiff($items);
    }

    /** @return list<SettingsDiffRow> */
    public function rows(AreaDiffGroup $group): array
    {
        return array_values(array_filter($this->rows, static fn (SettingsDiffRow $row): bool => $row->group === $group));
    }

    public function row(string $key): ?SettingsDiffRow
    {
        foreach ($this->rows as $row) {
            if ($row->key === $key) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Je uložená hodnota táž jako navržená? Uložená se porovnává po téže
     * normalizaci — hodnota zapsaná jinou cestou může mít jiný typ.
     */
    private static function same(string $key, string|int|bool $value, mixed $stored): bool
    {
        try {
            return LayerCParameterWriter::normalize($key, $stored) === $value;
        } catch (\InvalidArgumentException) {
            return $stored === $value;
        }
    }
}
