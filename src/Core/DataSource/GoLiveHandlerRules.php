<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

use Shipard\Core\Module\ModuleClassRules;
use Shipard\Core\Module\ModuleDefinition;

/**
 * Pravidla pro handlery přechodu do ostrého provozu deklarované
 * v `module.jsonc` (`goLiveHandlers`, #56 D13, U12) jako čistá funkce nad
 * definicemi — test je pouští nad skutečným stromem `modules/` i nad
 * syntetickými moduly. Tvar deklarace hlídá už `ModuleDefinition::fromArray`;
 * tady je to, co potřebuje načíst třídy ({@see ModuleClassRules}): třída
 * v namespace svého modulu, s rozhraním {@see GoLiveHandler}, bez argumentů
 * konstruktoru.
 */
final class GoLiveHandlerRules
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
            foreach ($definition->goLiveHandlers as $handler) {
                $problem = ModuleClassRules::problemOf($id, $handler['class'], GoLiveHandler::class);
                if ($problem !== null) {
                    $violations[] = "Module '{$id}': goLiveHandlers class '{$handler['class']}' {$problem}";
                }
            }
        }
        return $violations;
    }
}
