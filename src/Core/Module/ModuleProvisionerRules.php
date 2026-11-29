<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Pravidla pro provisionery deklarované v `module.jsonc` (`provisioners`,
 * #174 D28) jako čistá funkce nad definicemi — test je pouští nad skutečným
 * stromem `modules/` i nad syntetickými moduly. Tvar deklarace hlídá už
 * `ModuleDefinition::fromArray`; tady je to, co potřebuje načíst třídy:
 *
 *  1. Třída leží v namespace svého modulu
 *     (`Shipard\Module\<Skupina>\<Modul>\`) — modul zakládá jen svá data.
 *  2. Třída existuje, implementuje {@see ModuleProvisioner} a jde vytvořit
 *     bez argumentů konstruktoru.
 *
 * Obojí počítá {@see ModuleClassRules}, sdílené s `disableChecks`.
 */
final class ModuleProvisionerRules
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
            foreach ($definition->provisioners as $provisioner) {
                $problem = ModuleClassRules::problemOf($id, $provisioner['class'], ModuleProvisioner::class);
                if ($problem !== null) {
                    $violations[] = "Module '{$id}': provisioners class '{$provisioner['class']}' {$problem}";
                }
            }
        }
        return $violations;
    }

    /**
     * Namespace tříd modulu (s koncovým zpětným lomítkem):
     * `economy.workOrders` → `Shipard\Module\Economy\WorkOrders\`.
     */
    public static function moduleNamespace(string $moduleId): string
    {
        return ModuleClassRules::moduleNamespace($moduleId);
    }
}
