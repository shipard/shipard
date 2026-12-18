<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer;

/**
 * Kontrakt definice filtru vieweru (`TableViewer::getFilters()`, #213 U1) —
 * jména hodnot, která sdílí viewery, testy a dokumentace
 * (`docs/frontend.md` § Filtry vieweru).
 *
 * Definice: `id`, `label`, `type`, `placement`, podle typu `options`
 * (`select`), `lookup` (`lookup`), `fiscalYears` + `granularities`
 * (`period`), volitelně `default` a `parentFilter`.
 */
final class ViewerFilter
{
    /** Vlastní tlačítko v liště. */
    public const PLACEMENT_BAR = 'bar';
    /** Pod „+ Filtr“ — výchozí, když definice umístění neuvádí. */
    public const PLACEMENT_MORE = 'more';
    /** Jen z prokliku; aktivní se ukáže jako tlačítko s hodnotou. */
    public const PLACEMENT_HIDDEN = 'hidden';

    public const PLACEMENTS = [self::PLACEMENT_BAR, self::PLACEMENT_MORE, self::PLACEMENT_HIDDEN];

    public const TYPES = ['select', 'text', 'checkbox', 'lookup', PeriodFilter::TYPE];

    /** Nejvýš tolik filtrů smí mít vlastní tlačítko (D191). */
    public const MAX_BAR = 3;

    /** Id filtrů, která nejsou filtry vieweru, ale stav seznamu. */
    public const RESERVED_IDS = ['viewGroup', 'bottomTab'];

    /** Umístění filtru podle definice (chybějící = pod „+ Filtr“). */
    public static function placementOf(array $filter): string
    {
        $placement = $filter['placement'] ?? self::PLACEMENT_MORE;
        return in_array($placement, self::PLACEMENTS, true) ? $placement : self::PLACEMENT_MORE;
    }
}
