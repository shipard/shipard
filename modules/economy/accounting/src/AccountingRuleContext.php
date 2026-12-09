<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

/**
 * Hodnoty, proti kterým se vyhodnocují podmínky pravidel účtování pro
 * jeden řádek deníku (#197 U10, U12, U13) — zdroj podmínky říká, odkud:
 *
 * - `row.<sloupec>` — řádek dokladu; řádek deníku z hlavičky ho nemá
 *   a podmínka řádku u něj nikdy neplatí (U12),
 * - `item.<sloupec>` — položka řádku dokladu; bez řádku jako `row.`,
 *   řádek bez položky má hodnotu prázdnou,
 * - `head.<sloupec>` — hlavička dokladu,
 * - `line.partner` — osoba řádku deníku (identita řádku, U13).
 */
final class AccountingRuleContext
{
    /**
     * @param array<string, mixed>|null $row  řádek dokladu, null = řádek deníku z hlavičky
     * @param array<string, mixed>      $head hlavička dokladu
     * @param array<string, mixed>|null $item položka řádku (sloupce pro zdroje `item.`)
     */
    public function __construct(
        public readonly ?array $row,
        public readonly array $head,
        public readonly ?array $item,
        public readonly ?int $partner,
    ) {}

    /** Řádek deníku vzniká z řádku dokladu (ne z hlavičky). */
    public function isRowLine(): bool
    {
        return $this->row !== null;
    }

    /**
     * Hodnota zdroje podmínky. `applicable: false` = podmínku s tímto
     * zdrojem řádek deníku splnit nemůže (podmínka řádku u hlavičky).
     *
     * @return array{applicable: bool, value: mixed}
     */
    public function value(string $source): array
    {
        if ($source === 'line.partner') {
            return ['applicable' => true, 'value' => $this->partner];
        }
        [$scope, $column] = explode('.', $source, 2) + [1 => ''];
        return match ($scope) {
            'head'  => ['applicable' => true, 'value' => $this->head[$column] ?? null],
            'row'   => $this->row === null
                ? ['applicable' => false, 'value' => null]
                : ['applicable' => true, 'value' => $this->row[$column] ?? null],
            'item'  => $this->row === null
                ? ['applicable' => false, 'value' => null]
                : ['applicable' => true, 'value' => $this->item[$column] ?? null],
            default => throw new \LogicException("Pravidla účtování: neznámý zdroj podmínky '{$source}'"),
        };
    }
}
