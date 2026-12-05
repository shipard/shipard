<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Module\Imports\Core\Connector\ValueReference;

/**
 * Odkaz v hodnotě konektoru, který se při čtení plánu převodu nepodařilo
 * vyřešit na záznam cíle (#185 D103) — sloupec, odkaz a důvod. Je to nález:
 * řádek se nezapíše a oblast není vyrovnaná. Slovy ho říká
 * {@see ConvertTelling::unresolvedReason()}.
 */
final readonly class UnresolvedReference
{
    /** Položka v odkazované mapě není. */
    public const MISSING = 'missing';
    /** Položka odkazované mapy už ve snímku není. */
    public const NOT_IN_SNAPSHOT = 'notInSnapshot';
    /** Položka odkazované mapy nemá schválené rozhodnutí. */
    public const UNDECIDED = 'undecided';
    /** Položka odkazované mapy se nepřevádí (schválené „Nepřevádět“, mapa oblasti, která se nepřevádí). */
    public const NOT_CONVERTED = 'notConverted';
    /** Schválené „založit“ odkazované položky ještě nemá živý řádek v cíli. */
    public const NOT_CREATED = 'notCreated';
    /** Cíl schváleného „zmapovat“ odkazované položky v datech není (nebo není jednoznačný). */
    public const TARGET_MISSING = 'targetMissing';
    /** Odkaz přirozeným klíčem nenašel záznam. */
    public const NOT_FOUND = 'notFound';
    /** Odkaz přirozeným klíčem odpovídá víc záznamům. */
    public const AMBIGUOUS = 'ambiguous';
    /** Oblast se stromem: nadřazená položka vlastní mapy v tomto převodu nevznikne (D123). */
    public const PARENT_NOT_CREATED = 'parentNotCreated';
    /** Oblast se stromem: řetěz nadřazených položek se vrací do sebe (D123). */
    public const CYCLE = 'cycle';

    /**
     * @param string $column sloupec, který odkaz nese
     * @param string $reason důvod (konstanty třídy)
     * @param string $table tabulka, na kterou sloupec odkazuje
     * @param string|null $target cíl schváleného „zmapovat“ odkazované položky (`TARGET_MISSING`)
     * @param string|null $area id oblasti odkazované mapy (tvar `map`)
     * @param string|null $detail text resolveru u chyby reference, kterou důvody nepojmenují
     * @param string|null $label popisek odkazované položky — důvody stromu
     *        (`PARENT_NOT_CREATED`, `CYCLE`) jí jmenují nadřazenou hodnotu
     */
    public function __construct(
        public string $column,
        public ValueReference $reference,
        public string $reason,
        public string $table = '',
        public ?string $target = null,
        public ?string $area = null,
        public ?string $detail = null,
        public ?string $label = null,
    ) {
    }
}
