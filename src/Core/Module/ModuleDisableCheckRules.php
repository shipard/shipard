<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Pravidla pro kontroly před vypnutím deklarované v `module.jsonc`
 * (`disableChecks`, #178 D10, U4) jako čistá funkce nad definicemi — test je
 * pouští nad skutečným stromem `modules/` i nad syntetickými moduly. Tvar
 * deklarace hlídá už `ModuleDefinition::fromArray`; tady je to, co potřebuje
 * načíst třídy ({@see ModuleClassRules}): třída v namespace svého modulu,
 * s rozhraním {@see ModuleDisableCheck}, bez argumentů konstruktoru.
 */
final class ModuleDisableCheckRules
{
    private function __construct()
    {
    }

    /**
     * @param list<ModuleDefinition> $definitions
     * @return list<string> porušení pravidel, anglicky; prázdné = v pořádku
     */
    public static function violations(array $definitions): array
    {
        $byId = [];
        foreach ($definitions as $definition) {
            $byId[$definition->id] = $definition;
        }
        ksort($byId, SORT_STRING);

        $violations = [];
        foreach ($byId as $id => $definition) {
            foreach ($definition->disableChecks as $check) {
                $problem = ModuleClassRules::problemOf($id, $check['class'], ModuleDisableCheck::class);
                if ($problem !== null) {
                    $violations[] = "Module '{$id}': disableChecks class '{$check['class']}' {$problem}";
                }
            }
        }
        return $violations;
    }
}
