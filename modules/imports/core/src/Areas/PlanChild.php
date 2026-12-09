<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Závislá tabulka oblasti plánu převodu (#185 D67, etapa 3b, task U1):
 * řádky, které patří nadřazenému záznamu oblasti a zakládají se s ním —
 * měsíce fiskálního roku. Konektor je dodává ke každé hodnotě mapy
 * (`SourceValue::$createChildren`), Převést je páruje podle původu záznamu.
 *
 * Závislá tabulka smí jmenovat moduly, bez kterých se nepoužije (D157 —
 * pravidla účtování jen s účetnictvím). Plán zdroje dat, kterému modul
 * chybí, ji z oblasti vypustí a oblast zůstává
 * ({@see ConversionPlan::visibleFor()}).
 */
final readonly class PlanChild
{
    /**
     * @param string $table závislá tabulka — má Document třídu a původ záznamu
     * @param string $foreignKey sloupec závislé tabulky s referencí na tabulku oblasti
     * @param list<string> $requiresModules bez těchto modulů se tabulka nepoužije
     */
    public function __construct(
        public string $table,
        public string $foreignKey,
        public array $requiresModules = [],
    ) {
    }
}
