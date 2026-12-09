<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Preview;

/**
 * Náhled oblasti převodu (#185 D99) — deklarace `preview` oblasti v plánu
 * převodu: druh z registru ({@see PreviewKinds}), u druhu `table` sloupce.
 * Čistá data; pravidla hlídá
 * {@see \Shipard\Module\Imports\Core\Areas\ConversionPlanRules}.
 */
final readonly class PlanPreview
{
    /**
     * @param list<PreviewColumn> $columns sloupce druhu `table`
     * @param string|null $viewer viewer cílové tabulky — řádek s původem
     *        převodu je pak odkaz na detail záznamu, souhrn odkaz do agendy
     */
    public function __construct(
        public string $kind,
        public array $columns = [],
        public ?string $viewer = null,
    ) {
    }

    /**
     * Týž náhled bez sloupců nad vyjmenovanými tabulkami (`count`, `list`)
     * — závislá tabulka, kterou plán zdroje dat vypustil (D157).
     *
     * @param list<string> $tables
     */
    public function withoutTables(array $tables): self
    {
        $columns = array_values(array_filter(
            $this->columns,
            static fn (PreviewColumn $column): bool => $column->table === null || !in_array($column->table, $tables, true),
        ));
        return count($columns) === count($this->columns) ? $this : new self($this->kind, $columns, $this->viewer);
    }

    /**
     * @return self|null `null` = oblast náhled nedeklaruje
     * @throws \InvalidArgumentException `preview` není objekt s druhem
     */
    public static function fromArray(mixed $value, string $areaId): ?self
    {
        if ($value === null) {
            return null;
        }
        $kind = is_array($value) ? ($value['kind'] ?? null) : null;
        if (!is_string($kind) || $kind === '') {
            throw new \InvalidArgumentException("Conversion plan: preview of the area '{$areaId}' must be an object with a kind");
        }
        $columns = $value['columns'] ?? [];
        if (!is_array($columns) || ($columns !== [] && !array_is_list($columns))) {
            throw new \InvalidArgumentException("Conversion plan: preview columns of the area '{$areaId}' must be a list");
        }
        $viewer = $value['viewer'] ?? null;
        if ($viewer !== null && (!is_string($viewer) || $viewer === '')) {
            throw new \InvalidArgumentException("Conversion plan: preview viewer of the area '{$areaId}' must be a non-empty string");
        }
        return new self(
            $kind,
            array_map(static fn (mixed $column): PreviewColumn => PreviewColumn::fromArray($column, $areaId), $columns),
            $viewer,
        );
    }
}
