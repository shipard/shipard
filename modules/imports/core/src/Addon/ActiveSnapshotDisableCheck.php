<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Addon;

use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableFinding;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Kontrola před vypnutím doplňku (`disableChecks`, #178 D10, #185 task U11):
 * dokud existuje aktivní snímek, vypnutí je **zablokované**. Bez doplňku by
 * surové databáze a `raw/` zůstaly bez příkazů, které je umí smazat —
 * nejdřív `shpd-ds raw-drop <kód>`.
 */
final class ActiveSnapshotDisableCheck implements ModuleDisableCheck
{
    public const TEXTS_CFG_ITEM = 'imports.core.texts';

    public function check(ModuleDisableCheckContext $context): array
    {
        $count = (new RawRegistry($context->db))->countActiveSnapshots();
        if ($count === 0) {
            return [];
        }

        return [ModuleDisableFinding::block(
            CatalogText::resolve(
                $context->config?->cfgItem(self::TEXTS_CFG_ITEM),
                'disableCheck.activeSnapshots',
                'Active raw snapshots: {count}. Their databases and attachments would stay without the commands that can remove them — drop them first with shpd-ds raw-drop <code>.',
                ['count' => $count],
            ),
            $count,
        )];
    }
}
