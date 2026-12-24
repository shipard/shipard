<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;

/**
 * Texty doplňku, které nepatří jen vieweru nebo jen formuláři — důvody,
 * proč tlačítko nejde prodat (seznam tlačítek, uložení tlačítka, později
 * prodejní obrazovka). Katalog `economy.pos.texts` (sekce `texts`) je
 * lokalizovaný kompilací konfigurace; bez něj platí anglický fallback,
 * který se s holým `name` katalogu shoduje znak po znaku.
 */
final class Texts
{
    public const string CFG_ITEM = 'economy.pos.texts';

    private function __construct(private readonly mixed $defs)
    {
    }

    public static function of(?ConfigRuntime $config): self
    {
        $catalog = $config?->cfgItem(self::CFG_ITEM);
        return new self(is_array($catalog) ? ($catalog['texts'] ?? null) : null);
    }

    /** @param array<string, scalar> $params */
    public function t(string $key, string $englishFallback, array $params = []): string
    {
        return CatalogText::resolve($this->defs, $key, $englishFallback, $params);
    }
}
