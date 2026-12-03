<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Preview;

/**
 * Sloupec náhledu oblasti druhu `table` (#185 D99) — čistá data z deklarace
 * `preview.columns` v plánu převodu. Čtyři druhy:
 *
 * - `column` — sloupec cílové tabulky; hodnota se vypíše podle jeho definice
 *   (datum, číselník, odkaz na záznam). `fallback` = sloupec, který se
 *   vypíše, když je první prázdný; `optional` = sloupec z rozšíření modulu,
 *   který ve zdroji dat být nemusí — bez něj se sloupec náhledu vynechá,
 * - `count` — počet řádků závislé tabulky (`table`, `foreignKey`),
 * - `list` — hodnoty sloupce závislé tabulky (`table`, `foreignKey`, `column`),
 * - `origin` — odkud řádek je: „ze zdroje“ u řádku s původem převodu.
 */
final readonly class PreviewColumn
{
    public const KIND_COLUMN = 'column';
    public const KIND_COUNT = 'count';
    public const KIND_LIST = 'list';
    public const KIND_ORIGIN = 'origin';

    /**
     * @param string|null $column sloupec cílové tabulky (`column`), u druhu
     *        `list` sloupec závislé tabulky
     * @param string|null $label popisek v jazyce konfigurace; `null` = název
     *        sloupce z definice tabulky
     * @param string|null $table závislá tabulka (`count`, `list`)
     */
    public function __construct(
        public string $kind,
        public ?string $column = null,
        public ?string $fallback = null,
        public bool $optional = false,
        public ?string $label = null,
        public ?string $table = null,
        public ?string $foreignKey = null,
    ) {
    }

    /** Id sloupce v bloku tabulky — v jednom náhledu jedinečné. */
    public function id(): string
    {
        return match ($this->kind) {
            self::KIND_COLUMN => (string) $this->column,
            self::KIND_ORIGIN => '_origin',
            default => '_' . $this->kind . '_' . $this->table,
        };
    }

    /**
     * @throws \InvalidArgumentException sloupec není objekt nebo mu chybí, co jeho druh potřebuje
     */
    public static function fromArray(mixed $value, string $areaId): self
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException("Conversion plan: a preview column of the area '{$areaId}' must be an object");
        }
        $text = static fn (string $key): ?string => is_string($value[$key] ?? null) && $value[$key] !== '' ? $value[$key] : null;
        $label = $text('label');

        if (($value['origin'] ?? false) === true) {
            return new self(self::KIND_ORIGIN, label: $label);
        }
        foreach ([self::KIND_COUNT, self::KIND_LIST] as $kind) {
            if (!array_key_exists($kind, $value)) {
                continue;
            }
            $table = $text($kind);
            $foreignKey = $text('foreignKey');
            $column = $kind === self::KIND_LIST ? $text('column') : null;
            if ($table === null || $foreignKey === null || ($kind === self::KIND_LIST && $column === null)) {
                throw new \InvalidArgumentException("Conversion plan: a '{$kind}' preview column of the area '{$areaId}' needs a table, a foreignKey"
                    . ($kind === self::KIND_LIST ? ' and a column' : ''));
            }
            return new self($kind, column: $column, label: $label, table: $table, foreignKey: $foreignKey);
        }
        $column = $text('column');
        if ($column === null) {
            throw new \InvalidArgumentException("Conversion plan: a preview column of the area '{$areaId}' needs one of column, count, list or origin");
        }
        return new self(
            self::KIND_COLUMN,
            column: $column,
            fallback: $text('fallback'),
            optional: ($value['optional'] ?? false) === true,
            label: $label,
        );
    }
}
