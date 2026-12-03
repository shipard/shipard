<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Preview;

use Shipard\Module\Imports\Core\Areas\AreaStatus;

/**
 * Druh náhledu oblasti převodu (#185 D99) — co oblast v cíli má, čitelně
 * pro člověka. Náhled cíl **jen čte**, a to hromadně: počty agregací,
 * žádný dotaz na řádek. Chybu databáze nechytá — izoluje ji stránka.
 */
interface AreaPreview
{
    public function read(PreviewContext $context, AreaStatus $status): PreviewResult;
}
