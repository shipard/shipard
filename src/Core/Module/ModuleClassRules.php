<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Společný základ pravidel pro třídy, které modul deklaruje seznamem
 * `{class, order?}` — `provisioners` ({@see ModuleProvisionerRules})
 * a `disableChecks` ({@see ModuleDisableCheckRules}):
 *
 *  1. Třída leží v namespace svého modulu
 *     (`Shipard\Module\<Skupina>\<Modul>\`).
 *  2. Třída existuje, implementuje dané rozhraní a jde vytvořit bez
 *     argumentů konstruktoru.
 */
final class ModuleClassRules
{
    private function __construct()
    {
    }

    /**
     * Namespace tříd modulu (s koncovým zpětným lomítkem):
     * `economy.workOrders` → `Shipard\Module\Economy\WorkOrders\`.
     */
    public static function moduleNamespace(string $moduleId): string
    {
        [$group, $module] = explode('.', $moduleId, 2);
        return 'Shipard\\Module\\' . ucfirst($group) . '\\' . ucfirst($module) . '\\';
    }

    /**
     * @param class-string $interface
     * @return string|null co je s třídou špatně (anglicky, pokračování věty), nebo `null`
     */
    public static function problemOf(string $moduleId, string $class, string $interface): ?string
    {
        $namespace = self::moduleNamespace($moduleId);
        if (!str_starts_with($class, $namespace)) {
            return "is outside the module namespace {$namespace}";
        }
        if (!class_exists($class)) {
            return 'does not exist';
        }
        if (!is_subclass_of($class, $interface)) {
            return 'does not implement ' . $interface;
        }

        $reflection = new \ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            return 'cannot be instantiated';
        }
        if (($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            return 'has a constructor with required arguments';
        }
        return null;
    }
}
