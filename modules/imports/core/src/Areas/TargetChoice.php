<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Vlastnost oblasti plánu **výběr cíle v řádku** (`targetChoice`, #225 D9):
 * cílová tabulka oblasti má lookup, takže cíl položky mapy jde vybrat
 * přímo v seznamu Položky map — bez otevření položky.
 *
 * Zapisuje se `true`, nebo objektem `{label}`: s popiskem má oblast
 * na stránce Převod dat odkaz do seznamu položek, které návrh nemají
 * („Rozhodnout účty“).
 */
final readonly class TargetChoice
{
    /** @param string|null $label popisek odkazu do seznamu položek k výběru; `null` = bez odkazu */
    public function __construct(public ?string $label = null)
    {
    }

    /**
     * @throws \InvalidArgumentException vlastnost nemá platný tvar
     */
    public static function fromArray(mixed $value, string $areaId): ?self
    {
        if ($value === null || $value === false) {
            return null;
        }
        if ($value === true) {
            return new self();
        }
        $where = "Conversion plan: area '{$areaId}': 'targetChoice'";
        if (!is_array($value) || array_is_list($value)) {
            throw new \InvalidArgumentException("{$where} must be true or an object with 'label'");
        }
        $unknown = array_diff(array_keys($value), ['label']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("{$where} has unknown keys: " . implode(', ', $unknown));
        }
        $label = $value['label'] ?? null;
        if (!is_string($label) || trim($label) === '') {
            throw new \InvalidArgumentException("{$where} needs a non-empty 'label'");
        }
        return new self(trim($label));
    }
}
