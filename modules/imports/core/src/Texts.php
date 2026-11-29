<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;

/**
 * Texty doplňku mimo viewer a formulář (akce záznamu, služby rozhodnutí,
 * kontrola před vypnutím) — katalog `imports.core.texts`. Anglický fallback
 * v PHP se musí znak po znaku shodovat s holým `name` katalogu (hlídá
 * `ImportsCoreModuleTest`).
 */
final class Texts
{
    public const CFG_ITEM = 'imports.core.texts';

    /** @param array<string, scalar> $params */
    public static function t(?ConfigRuntime $config, string $key, string $fallback, array $params = []): string
    {
        return CatalogText::resolve($config?->cfgItem(self::CFG_ITEM), $key, $fallback, $params);
    }
}
