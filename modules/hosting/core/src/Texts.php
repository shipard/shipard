<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;

/**
 * Texty hostingu mimo viewery a formuláře (katalog `hosting.core.texts`,
 * sekce `texts`) — dnes nálezy upozornění na stav mail-routeru (#208 U21).
 * Bez zkompilované konfigurace anglický fallback; holé `name` katalogu je
 * týž anglický text (hlídá `HostingTextsTest`).
 */
final class Texts
{
    public const string CFG_ITEM = 'hosting.core.texts';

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
