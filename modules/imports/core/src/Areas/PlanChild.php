<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Závislá tabulka oblasti plánu převodu (#185 D67, etapa 3b, task U1):
 * řádky, které patří nadřazenému záznamu oblasti a zakládají se s ním —
 * měsíce fiskálního roku. Konektor je dodává ke každé hodnotě mapy
 * (`SourceValue::$createChildren`), Převést je páruje podle původu záznamu.
 */
final readonly class PlanChild
{
    /**
     * @param string $table závislá tabulka — má Document třídu a původ záznamu
     * @param string $foreignKey sloupec závislé tabulky s referencí na tabulku oblasti
     */
    public function __construct(
        public string $table,
        public string $foreignKey,
    ) {
    }
}
