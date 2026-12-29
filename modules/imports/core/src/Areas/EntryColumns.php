<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Vlastnost oblasti plánu **názvy sloupců položek mapy** (`entryColumns`,
 * #225 D10): jak seznam Položky map s mapou oblasti zvolenou filtrem
 * pojmenuje sloupec hodnoty zdroje a sloupec cíle („Starý účet“, „Účet
 * v Shipardu“). Bez vlastnosti a bez zvolené mapy má seznam obecné názvy.
 *
 * Zapisuje se objektem `{source, target}` — oba názvy povinné.
 */
final readonly class EntryColumns
{
    public function __construct(public string $source, public string $target)
    {
    }

    /**
     * @throws \InvalidArgumentException vlastnost nemá platný tvar
     */
    public static function fromArray(mixed $value, string $areaId): ?self
    {
        if ($value === null) {
            return null;
        }
        $where = "Conversion plan: area '{$areaId}': 'entryColumns'";
        if (!is_array($value) || array_is_list($value)) {
            throw new \InvalidArgumentException("{$where} must be an object with 'source' and 'target'");
        }
        $unknown = array_diff(array_keys($value), ['source', 'target']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("{$where} has unknown keys: " . implode(', ', $unknown));
        }
        foreach (['source', 'target'] as $key) {
            if (!is_string($value[$key] ?? null) || trim($value[$key]) === '') {
                throw new \InvalidArgumentException("{$where} needs a non-empty '{$key}'");
            }
        }
        return new self(trim($value['source']), trim($value['target']));
    }
}
