<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Pravidlo oblasti plánu **návrh podle předpony klíče** (`proposeByPrefix`,
 * #225 D5): položce bez cíle „stejný kód“ se navrhne jediný živý záznam
 * cílové tabulky, jehož klíč začíná prvními `length` znaky kandidáta
 * a který splňuje podmínku `where` (sloupec → hodnota). U účtů: jediný
 * analytický účet pod syntetikou.
 */
final readonly class PrefixRule
{
    public const LENGTH_MAX = 20;

    /** @param array<string, int|string> $where sloupec cílové tabulky → hodnota */
    public function __construct(public int $length, public array $where = [])
    {
    }

    /**
     * @throws \InvalidArgumentException pravidlo nemá platný tvar
     */
    public static function fromArray(mixed $value, string $areaId): self
    {
        $where = "Conversion plan: area '{$areaId}': 'proposeByPrefix'";
        if (!is_array($value) || array_is_list($value)) {
            throw new \InvalidArgumentException("{$where} must be an object with 'length'");
        }
        $unknown = array_diff(array_keys($value), ['length', 'where']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("{$where} has unknown keys: " . implode(', ', $unknown));
        }
        $length = $value['length'] ?? null;
        if (!is_int($length) || $length < 1 || $length > self::LENGTH_MAX) {
            throw new \InvalidArgumentException("{$where} needs 'length' between 1 and " . self::LENGTH_MAX);
        }
        $conditions = $value['where'] ?? [];
        if (!is_array($conditions) || ($conditions !== [] && array_is_list($conditions))) {
            throw new \InvalidArgumentException("{$where}: 'where' must be an object column → value");
        }
        foreach ($conditions as $column => $expected) {
            if (!is_string($column) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column) !== 1 || (!is_int($expected) && !is_string($expected))) {
                throw new \InvalidArgumentException("{$where}: 'where' must map column names to integers or strings");
            }
        }
        return new self($length, $conditions);
    }
}
