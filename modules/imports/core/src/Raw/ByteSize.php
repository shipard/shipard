<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/**
 * Velikost v bajtech pro člověka (`1.5 GB`) — výpisy příkazů `raw-*`
 * i přehled převodu v detailu zdroje.
 */
final class ByteSize
{
    private const UNITS = ['B', 'kB', 'MB', 'GB', 'TB'];

    public static function format(int $bytes): string
    {
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count(self::UNITS) - 1) {
            $value /= 1024;
            $unit++;
        }
        return $unit === 0 ? $bytes . ' B' : number_format($value, 1, '.', '') . ' ' . self::UNITS[$unit];
    }
}
