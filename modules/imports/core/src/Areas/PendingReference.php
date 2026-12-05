<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Module\Imports\Core\Connector\ValueReference;

/**
 * Čekající odkaz (#185 D123) — hodnota sloupce stromu, která míří na
 * položku **vlastní mapy** se schváleným „založit“, jejíž živý řádek v cíli
 * ještě není. Není to nevyřešený odkaz: nadřazený záznam může vzniknout
 * v tomtéž běhu Převést. Id proto nenese — jen klíč nadřazené položky.
 *
 * Co s ním bude, rozhodne plán převodu podle skupiny nadřazené položky
 * ({@see AreaDiff}): zakládá se → odkaz čeká dál a id dosadí až zápis
 * ({@see AreaConverter}); obnovuje se → id obnovovaného řádku; nevznikne
 * → nález `parentNotCreated`; řetěz se vrací do sebe → nález `cycle`.
 */
final readonly class PendingReference
{
    /**
     * @param ValueReference $reference odkaz, jak ho dal konektor
     * @param string $key klíč nadřazené položky ve zdroji
     * @param string $label popisek nadřazené položky
     * @param string $table tabulka oblasti (sloupec stromu odkazuje na ni)
     * @param string|null $area id oblasti
     */
    public function __construct(
        public ValueReference $reference,
        public string $key,
        public string $label,
        public string $table,
        public ?string $area = null,
    ) {
    }
}
