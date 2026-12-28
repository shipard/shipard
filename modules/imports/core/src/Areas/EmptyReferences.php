<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Pravidlo oblasti plánu **odkaz, který smí zůstat prázdný**
 * (`emptyReferences`, #225 D7): dokud se nepřevádí oblast `unless`
 * (Doklady), není odkaz do oblastí `to` (Účty) bez rozhodnutí nálezem —
 * záznam vznikne bez něj. Kdy pravidlo platí, říká jen
 * {@see PlanArea::softReferences()}.
 */
final readonly class EmptyReferences
{
    /**
     * @param list<string> $to oblasti, do kterých smí odkaz zůstat prázdný
     * @param string|null $unless oblast, se kterou je odkaz povinný;
     *        `null` = plán zdroje dat ji nemá, pravidlo platí vždy
     */
    public function __construct(public array $to, public ?string $unless)
    {
    }

    /**
     * @throws \InvalidArgumentException pravidlo nemá platný tvar
     */
    public static function fromArray(mixed $value, string $areaId): self
    {
        $where = "Conversion plan: area '{$areaId}': 'emptyReferences'";
        if (!is_array($value) || array_is_list($value)) {
            throw new \InvalidArgumentException("{$where} must be an object with 'to' and 'unless'");
        }
        $unknown = array_diff(array_keys($value), ['to', 'unless']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("{$where} has unknown keys: " . implode(', ', $unknown));
        }
        $to = $value['to'] ?? null;
        if (!is_array($to) || $to === [] || !array_is_list($to)
            || array_filter($to, static fn (mixed $id): bool => !is_string($id) || $id === '') !== []
            || count(array_unique($to)) !== count($to)) {
            throw new \InvalidArgumentException("{$where} needs 'to' — a list of distinct area ids");
        }
        $unless = $value['unless'] ?? null;
        if (!is_string($unless) || $unless === '') {
            throw new \InvalidArgumentException("{$where} needs 'unless' — the id of an area");
        }
        return new self(array_values($to), $unless);
    }
}
