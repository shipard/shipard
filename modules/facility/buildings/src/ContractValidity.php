<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\I18n\DisplayDate;

/**
 * Platnost smlouvy jedním textem pro obrazovku — „od 01.01.2027“,
 * „01.01.2027 – 31.12.2028“, „do 31.12.2028“. Jedno místo pro řádek seznamu
 * smluv ({@see ContractsViewer}) i záložku Smlouvy v detailu místa
 * ({@see PlaceContractsDetailExtension}), která vieweru nepatří a jeho
 * pomocníky nemá. Datum v jazyce požadavku tvoří {@see DisplayDate},
 * „od“ / „do“ jsou sdílené texty viewerů (`core.system.viewerDetailLabels`).
 */
final class ContractValidity
{
    private const SHARED_CATALOG = 'core.system.viewerDetailLabels';

    private function __construct()
    {
    }

    /** Null = smlouva nemá zahájení ani ukončení. */
    public static function text(mixed $start, mixed $end, string $language, ?ConfigRuntime $config): ?string
    {
        $from = DisplayDate::date($start, $language);
        $to = DisplayDate::date($end, $language);
        if ($from === null && $to === null) {
            return null;
        }
        if ($from !== null && $to !== null) {
            return $from . ' – ' . $to;
        }

        $catalog = $config?->cfgItem(self::SHARED_CATALOG);
        $texts = is_array($catalog) ? ($catalog['texts'] ?? null) : null;
        return $from !== null
            ? CatalogText::resolve($texts, 'fromDate', 'from {date}', ['date' => $from])
            : CatalogText::resolve($texts, 'toDate', 'to {date}', ['date' => $to]);
    }
}
