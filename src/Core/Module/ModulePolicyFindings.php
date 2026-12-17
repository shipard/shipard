<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

use Shipard\Core\Config\DataSourceConfig;

/**
 * Nesoulad politiky modulů serveru se skutečností (#201 D6) — jeden výpočet
 * pro `shpd-server doctor` i `module-policy list`.
 *
 *  - `problems` — sekce je neplatná, nic není povoleno (chyba). Další nálezy
 *    se pak nepočítají: vycházely by z prázdné politiky, ne ze záměru správce;
 *  - `unknownModules` — povolení pro modul, který v žádném kořeni není;
 *  - `enabledWithoutPermission` — přímý modul zdroje dat, který politice
 *    podléhá a povolení nemá (D5: závislosti se neposuzují).
 */
final readonly class ModulePolicyFindings
{
    /**
     * @param list<string> $problems
     * @param list<string> $unknownModules
     * @param list<array{dataSource: string, module: string}> $enabledWithoutPermission
     */
    private function __construct(
        public array $problems,
        public array $unknownModules,
        public array $enabledWithoutPermission,
    ) {
    }

    /**
     * Čistý výpočet.
     *
     * @param iterable<ModuleDefinition> $definitions definice všech kořenů
     * @param array<string, list<string>> $directModules ID zdroje dat → přímé moduly
     */
    public static function compute(
        ModulePolicy $policy,
        iterable $definitions,
        ModulePathResolver $resolver,
        array $directModules,
    ): self {
        if ($policy->problems() !== []) {
            return new self($policy->problems(), [], []);
        }

        $byId = [];
        foreach ($definitions as $definition) {
            $byId[$definition->id] = $definition;
        }

        $enabled = [];
        foreach ($directModules as $dsId => $moduleIds) {
            foreach (array_unique($moduleIds) as $moduleId) {
                // Neznámý modul zdroje dat hlásí `ds-upgrade`, ne politika.
                $module = $byId[$moduleId] ?? null;
                if ($module !== null && !$policy->permits($module, $resolver->isInMainRoot($moduleId), (string) $dsId)) {
                    $enabled[] = ['dataSource' => (string) $dsId, 'module' => $moduleId];
                }
            }
        }

        return new self(
            [],
            array_values(array_filter(
                array_keys($policy->allowed()),
                static fn (string $moduleId): bool => !isset($byId[$moduleId]),
            )),
            $enabled,
        );
    }

    /**
     * Přímé moduly zdrojů dat z `main.json`. Zdroj dat s nepoužitelnou
     * konfigurací se vynechá — hlásí ho jiné kontroly.
     *
     * @param iterable<string> $dsDirs
     * @return array<string, list<string>>
     */
    public static function directModules(iterable $dsDirs): array
    {
        $direct = [];
        foreach ($dsDirs as $dsDir) {
            try {
                $config = new DataSourceConfig($dsDir);
                $direct[$config->getId()] = array_values(array_filter($config->getModules(), is_string(...)));
            } catch (\Throwable) {
                continue;
            }
        }
        return $direct;
    }
}
