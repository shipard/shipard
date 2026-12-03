<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;

/**
 * Názvy způsobů plnění oblasti (#185 D67) — jediné čtení cfgItemu
 * `imports.core.areaModes`. Bez zkompilované konfigurace anglicky.
 */
final class AreaModeNames
{
    public const CFG_ITEM = 'imports.core.areaModes';

    public static function of(?ConfigRuntime $config, AreaMode $mode): string
    {
        $name = $config?->cfgItem(self::CFG_ITEM)[$mode->value]['name'] ?? null;
        return is_string($name) && $name !== '' ? $name : match ($mode) {
            AreaMode::Undecided => 'Undecided',
            AreaMode::Skip => 'Not converted',
            AreaMode::Source => 'From the source',
            AreaMode::Manual => 'Manually',
            AreaMode::Standard => 'Shipard defaults',
        };
    }
}
