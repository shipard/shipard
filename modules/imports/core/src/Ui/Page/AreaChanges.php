<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Page;

use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;

/**
 * **Co Převést změní** u oblasti, která už jednou převedená byla (#225
 * D16): věta řádku oblasti na stránce Převod dat, počet v tlačítku
 * „Převést změny (N)“ a potvrzení akce Převést — jedno místo, ať všechna
 * tři říkají totéž.
 *
 * | Plán oblasti | Věta |
 * |---|---|
 * | jen změny existujících záznamů | „U 11 záznamů se liší: Telefon.“ |
 * | cokoli dalšího | „Přibude 5, změní se 2.“ |
 *
 * Jmenují se **sloupce, nikdy hodnoty** — ve větě ani v potvrzení nejsou
 * osobní údaje. Čte jen plán převodu, který už stav oblasti nese.
 */
final class AreaChanges
{
    /** Kolik sloupců věta vyjmenuje; zbytek zastoupí počet. */
    public const int COLUMNS_SHOWN = 4;

    /** @param array<string, TableDefinition> $tables tabulky zdroje dat v jazyce požadavku */
    public function __construct(
        private readonly FeedTexts $texts,
        private readonly array $tables,
    ) {
    }

    /**
     * Mluví se u oblasti o změnách? Oblast s tabulkou, kterou Převést už
     * jednou zapsal a teď má znovu co zapsat. První převod je „Převést“,
     * ne „Převést změny“; oblast `settings` a oblast záznamů mají vlastní
     * věty.
     */
    public static function applies(AreaStatus $area): bool
    {
        return $area->convertedAt() !== null
            && !$area->area->isSettings()
            && $area->records === null
            && $area->operations() > 0;
    }

    /**
     * Kolik toho Převést změní — číslo do tlačítka. U oblasti, kde se jen
     * mění existující záznamy, počet záznamů (jako ve větě), jinak počet
     * zápisů.
     */
    public function count(AreaStatus $area): int
    {
        return $this->onlyUpdates($area) ? count($this->updatedRecords($area)) : $area->operations();
    }

    /** Věta o změnách; `null`, když se u oblasti o změnách nemluví. */
    public function sentence(AreaStatus $area): ?string
    {
        if (!self::applies($area)) {
            return null;
        }
        if ($this->onlyUpdates($area)) {
            return $this->texts->t(
                'changes.differ',
                '{count, plural, one {# record differs} other {# records differ}} in: {columns}.',
                ['count' => count($this->updatedRecords($area)), 'columns' => $this->columns($area)],
            );
        }

        $diff = $area->diff;
        $added = ($diff?->count(AreaDiffGroup::Create) ?? 0) + ($area->standard?->missingRows() ?? 0);
        $parts = [];
        if ($added > 0) {
            $parts[] = $this->texts->t('changes.add', '{count, number} to add', ['count' => $added]);
        }
        foreach ([
            [AreaDiffGroup::Update, fn (int $count): string => $this->texts->t('changes.update', '{count, number} to change', ['count' => $count])],
            [AreaDiffGroup::Archive, fn (int $count): string => $this->texts->t('changes.archive', '{count, number} to archive', ['count' => $count])],
            [AreaDiffGroup::Restore, fn (int $count): string => $this->texts->t('changes.restore', '{count, number} to restore', ['count' => $count])],
        ] as [$group, $text]) {
            $count = $diff?->count($group) ?? 0;
            if ($count > 0) {
                $parts[] = $text($count);
            }
        }
        $children = ($diff?->count(AreaDiffGroup::ChildCreate) ?? 0) + ($diff?->count(AreaDiffGroup::ChildUpdate) ?? 0);
        if ($children > 0) {
            $parts[] = $this->texts->t('changes.children', '{count, number} dependent records to write', ['count' => $children]);
        }
        $parameters = count($area->standard?->parametersToSet() ?? []);
        if ($parameters > 0) {
            $parts[] = $this->texts->t('changes.parameters', '{count, number} parameters to set', ['count' => $parameters]);
        }
        return $parts === [] ? null : mb_ucfirst(implode(', ', $parts)) . '.';
    }

    /** Jen změny existujících záznamů a jejich závislých řádků — nic nepřibývá ani neubývá. */
    private function onlyUpdates(AreaStatus $area): bool
    {
        $diff = $area->diff;
        if ($diff === null || ($area->standard?->operations() ?? 0) > 0) {
            return false;
        }
        $updates = $diff->count(AreaDiffGroup::Update) + $diff->count(AreaDiffGroup::ChildUpdate);
        return $updates > 0 && $updates === $diff->operations();
    }

    /**
     * Záznamy, kterých se změny týkají — závislý řádek se počítá ke svému
     * nadřazenému záznamu.
     *
     * @return array<string, true> klíč položky ve zdroji → true
     */
    private function updatedRecords(AreaStatus $area): array
    {
        $records = [];
        foreach ($this->updates($area) as $item) {
            $records[$item->sourceKey] = true;
        }
        return $records;
    }

    /** Názvy sloupců, ve kterých se záznamy liší — nejvýš {@see COLUMNS_SHOWN}, zbytek počtem. */
    private function columns(AreaStatus $area): string
    {
        $names = [];
        foreach ($this->updates($area) as $item) {
            $table = (string) ($item->childTable ?? $area->area->table);
            foreach (array_keys($item->values) as $column) {
                $names[ConvertTelling::columnName($this->tables, $table, (string) $column)] = true;
            }
        }
        $names = array_keys($names);
        $shown = array_slice($names, 0, self::COLUMNS_SHOWN);
        $rest = count($names) - count($shown);
        return $rest > 0
            ? $this->texts->t('changes.moreColumns', '{columns} and {count, number} more', ['columns' => implode(', ', $shown), 'count' => $rest])
            : implode(', ', $shown);
    }

    /** @return list<AreaDiffItem> */
    private function updates(AreaStatus $area): array
    {
        return [
            ...($area->diff?->items(AreaDiffGroup::Update) ?? []),
            ...($area->diff?->items(AreaDiffGroup::ChildUpdate) ?? []),
        ];
    }
}
