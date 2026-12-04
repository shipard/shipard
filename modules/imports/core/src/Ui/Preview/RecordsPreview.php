<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Module\Imports\Core\Areas\AreaStatus;

/**
 * Náhled oblasti záznamů (#185 D118, task import-records U9): skupiny
 * záznamů zdroje s počty a výsledky převodu.
 */
final class RecordsPreview implements AreaPreview
{
    public function read(PreviewContext $context, AreaStatus $status): PreviewResult
    {
        return new PreviewResult();
    }
}
