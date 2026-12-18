<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Conversion;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;

/**
 * Texty převodu mimo viewer (#191 D35): akce Zahájit převod čte tentýž
 * katalog `hosting.legacy.viewerDetailLabels` (sekce `texts`) jako viewer.
 * Fallback je anglický text shodný s holým `name` katalogu.
 */
final class ConversionTexts
{
    public const string CFG_ITEM = 'hosting.legacy.viewerDetailLabels';

    /** @param array<string, scalar> $params */
    public static function text(?ConfigRuntime $config, string $key, string $englishFallback, array $params = []): string
    {
        $catalog = $config?->cfgItem(self::CFG_ITEM);
        return CatalogText::resolve(is_array($catalog) ? ($catalog['texts'] ?? null) : null, $key, $englishFallback, $params);
    }
}
