<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Status;

use Shipard\Tests\Unit\Core\Feed\TextsCatalogTestBase;

/**
 * Úplnost katalogů textů stavového řádku (#128 U1) — cfgItemy
 * `*.statusTexts` modulů, které dodávají položky; pravidla
 * v {@see TextsCatalogTestBase}.
 */
final class StatusTextsCatalogTest extends TextsCatalogTestBase
{
    protected static function suffix(): string
    {
        return '.statusTexts';
    }

    protected static function expected(): array
    {
        return ['core.system.statusTexts'];
    }

    protected static function sources(): array
    {
        return [
            'core.system.statusTexts' => ['modules/core/system/src/Status/DataSourceStatusProvider.php'],
        ];
    }
}
