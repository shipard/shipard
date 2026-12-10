<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\I18n\CatalogText;

/**
 * Texty Úkolů mimo viewer (#199): akce záznamu, časová osa a služba
 * komentářů čtou tentýž katalog `tasks.core.viewerDetailLabels` (sekce
 * `texts`) jako `TasksViewer`. Fallback je anglický text shodný s holým
 * `name` katalogu.
 */
final class TaskTexts
{
    public const CFG_ITEM = 'tasks.core.viewerDetailLabels';

    /** @param array<string, scalar> $params */
    public static function text(?ConfigRuntime $config, string $key, string $englishFallback, array $params = []): string
    {
        $catalog = $config?->cfgItem(self::CFG_ITEM);
        return CatalogText::resolve(is_array($catalog) ? ($catalog['texts'] ?? null) : null, $key, $englishFallback, $params);
    }

    /**
     * Klíč a anglický fallback počtu komentářů. Katalogy nemají ICU, proto
     * tři tvary: jeden / dva až čtyři / ostatní (česky komentář, komentáře,
     * komentářů; anglicky se druhé dva shodují).
     *
     * @return array{0: string, 1: string}
     */
    public static function commentsForm(int $count): array
    {
        return match (true) {
            $count === 1 => ['commentsOne', '{count} comment'],
            $count >= 2 && $count <= 4 => ['commentsFew', '{count} comments'],
            default => ['commentsMany', '{count} comments'],
        };
    }

    /** „4 komentáře“ v jazyce konfigurace. */
    public static function comments(?ConfigRuntime $config, int $count): string
    {
        [$key, $fallback] = self::commentsForm($count);
        return self::text($config, $key, $fallback, ['count' => $count]);
    }
}
