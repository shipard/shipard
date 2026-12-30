<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Vlastnost oblasti plánu **věta záložky K výběru** (`chooseHint`, #225
 * D21): co seznam Položky map řekne nad položkami bez návrhu, když je
 * mapa oblasti zvolená. Dvě věty — `optional`, když na žádnou z položek
 * převod nečeká („Vyber účet, nebo nech na později…“), a `required`,
 * když na některou čeká („Vyber účet. Doklady na něj čekají.“). Co
 * znamená „čeká“, říká potřeba položky
 * ({@see \Shipard\Module\Imports\Core\Maps\NeededEntries}).
 *
 * Oblast bez vlastnosti má obecnou větu seznamu.
 */
final readonly class ChooseHint
{
    public function __construct(public string $optional, public string $required)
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
        $where = "Conversion plan: area '{$areaId}': 'chooseHint'";
        if (!is_array($value) || array_is_list($value)) {
            throw new \InvalidArgumentException("{$where} must be an object with 'optional' and 'required'");
        }
        $unknown = array_diff(array_keys($value), ['optional', 'required']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("{$where} has unknown keys: " . implode(', ', $unknown));
        }
        foreach (['optional', 'required'] as $key) {
            if (!is_string($value[$key] ?? null) || trim($value[$key]) === '') {
                throw new \InvalidArgumentException("{$where} needs a non-empty '{$key}'");
            }
        }
        return new self(trim($value['optional']), trim($value['required']));
    }

    /** @param bool $waits na některou z položek bez návrhu převod čeká */
    public function sentence(bool $waits): string
    {
        return $waits ? $this->required : $this->optional;
    }
}
