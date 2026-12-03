<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\RecordPattern;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Ui\AreaTelling;

/**
 * Co náhled oblasti dostane k dispozici (#185 D99): připojení, definice
 * tabulek zdroje dat, texty stránky a pomocníky, kteří čtou cíl stejně pro
 * všechny druhy — které řádky jsou živé, který řádek má původ převodu, jak
 * se hodnota sloupce vypíše podle jeho definice.
 */
final class PreviewContext
{
    /** Nejvýš tolik řádků tabulky náhled ukáže (jako plán převodu oblasti). */
    public const ROWS_SHOWN = 20;

    /**
     * @param array<string, TableDefinition> $tables definice tabulek zdroje dat
     * @param string $sourceKind druh zdroje převodu (id konektoru)
     */
    public function __construct(
        public readonly DataSourceConnection $db,
        public readonly array $tables,
        public readonly ?ConfigRuntime $config,
        public readonly string $language,
        public readonly FeedTexts $texts,
        public readonly AreaTelling $telling,
        public readonly string $sourceKind,
    ) {
    }

    public function column(string $table, string $column): ?ColumnDefinition
    {
        foreach (($this->tables[$table] ?? null)?->columns ?? [] as $definition) {
            if ($definition->id === $column) {
                return $definition;
            }
        }
        return null;
    }

    /** Popisek sloupce z lokalizované definice tabulky; bez definice jeho id. */
    public function label(string $table, string $column): string
    {
        $definition = $this->column($table, $column);
        return $definition === null ? $column : ($definition->formLabel ?? $definition->name);
    }

    /** Nese tabulka původ záznamu? */
    public function hasLineage(string $table): bool
    {
        $definition = $this->tables[$table] ?? null;
        return $definition !== null && RecordLineage::has($table, $definition);
    }

    /** Druh původu řádků, které založil převod z tohoto zdroje. */
    public function lineageKind(): string
    {
        return RecordLineage::importKind($this->sourceKind);
    }

    /**
     * Podmínka SQL „řádek je živý“ — mimo archiv a koš sady stavů tabulky.
     * Tabulka bez stavů má živé všechny řádky.
     *
     * @param string $alias alias tabulky v dotazu včetně tečky (`p.`)
     */
    public function live(string $table, string $alias = ''): string
    {
        $definition = $this->tables[$table] ?? null;
        $column = $definition?->docStates?->stateColumn;
        if ($definition === null || $column === null) {
            return '1 = 1';
        }
        $archived = (new AreaDiffReader($this->db, $this->tables, $this->config))->archivedStates($definition);
        return $archived === []
            ? '1 = 1'
            : $alias . '[' . $column . '] NOT IN (' . implode(', ', array_map(intval(...), $archived)) . ')';
    }

    /** Má řádek původ převodu z tohoto zdroje? */
    public function fromSource(array $row): bool
    {
        return (string) ($row[RecordLineage::KIND_COLUMN] ?? '') === $this->lineageKind();
    }

    /** Text sloupce původu: „ze zdroje“ u řádku s původem převodu, jinak prázdný. */
    public function origin(array $row): string
    {
        return $this->fromSource($row) ? $this->texts->t('preview.fromSource', 'from the source') : '';
    }

    /**
     * Hodnota sloupce slovy podle jeho definice: datum v jazyce požadavku,
     * číselník názvem (kód `enumString` zůstává kódem — měna, země),
     * ano / ne, odkaz na záznam popiskem z `$references`.
     *
     * @param array<int, string> $references id odkazovaného záznamu → popisek
     */
    public function value(?ColumnDefinition $column, mixed $value, array $references = []): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return match (true) {
            $column === null => (string) $value,
            $column->reference !== null => $references[(int) $value] ?? (string) $value,
            $column->type === 'date' => (string) DisplayDate::date($value, $this->language),
            $column->type === 'datetime' => (string) DisplayDate::dateTime($value, $this->language),
            $column->type === 'boolean' => $this->telling->yesNo((bool) $value),
            $column->type === 'enumInt' && $column->cfgItem !== null => $this->telling->enumLabel($column->cfgItem, (string) $value),
            default => (string) $value,
        };
    }

    /**
     * Popisky odkazovaných záznamů jedním dotazem — podle `displayPattern`
     * cílové tabulky. Tabulka, která ve zdroji dat není nebo vzor nemá,
     * popisky nedá a hodnota se vypíše číslem.
     *
     * @param list<int> $ids
     * @return array<int, string> id → popisek
     */
    public function references(string $table, array $ids): array
    {
        $pattern = ($this->tables[$table] ?? null)?->displayPattern;
        $ids = array_values(array_unique(array_filter($ids)));
        if ($pattern === null || $pattern === '' || $ids === []) {
            return [];
        }
        $pattern = new RecordPattern($pattern);
        $labels = [];
        foreach ($this->db->fetchAll('SELECT %n FROM %n WHERE [id] IN %in', ['id', ...$pattern->columns()], $table, $ids) as $row) {
            $label = $pattern->render($row, '', $this->language);
            if ($label !== null) {
                $labels[(int) $row['id']] = $label;
            }
        }
        return $labels;
    }

    /** Hláška „a dalších N“ pod zkrácenou tabulkou; `null`, když se vešla celá. */
    public function more(int $total): ?array
    {
        return $total > self::ROWS_SHOWN
            ? ['type' => 'hint', 'text' => $this->texts->t('preview.more', 'and {count, number} more', ['count' => $total - self::ROWS_SHOWN])]
            : null;
    }
}
